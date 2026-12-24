<?php

namespace App\Modules\Content\Actions;

use App\Modules\Content\Models\Category;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Content\Models\Tag;
use App\Modules\Content\Support\ContentBundle;
use App\Modules\Content\Support\ContentBundleException;
use App\Modules\Core\Support\ReferenceCache;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCastMember;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Models\LessonScene;
use App\Modules\Lessons\Support\MediaStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;
use ZipArchive;

/**
 * Imports a content bundle written by ExportContentBundle (docs/DEPLOY.md "Shipping content from
 * dev"):
 *
 * 1. Checks the manifest (format and version), the sha256 of every file, that no file is
 *    unlisted, and every row: required keys, statuses, references (slugs, media files) that the
 *    bundle or the target must hold. Any problem refuses the whole import before anything is
 *    written.
 * 2. Uploads the media files the target `media` disk does not have yet, under the same
 *    content-hashed paths (so rows never point at missing files).
 * 3. Upserts the rows in one transaction by stable keys: content categories by slug (created when
 *    missing, never changed), lesson categories by slug (the target's `is_active` is kept, like
 *    LessonCategorySeeder), cast members by persona, lessons by slug (a new lesson keeps its uuid,
 *    an existing one keeps the target's), scenes by lesson + position, questions and admin items by
 *    `source_ref` (tags added, never removed). Lessons keep the exported status.
 *
 * Never deletes: rows and files only on the target stay (reported as warnings when they belong
 * to an imported lesson). A second run changes nothing. With `$dryRun` the media is only checked
 * and the row changes are made inside a transaction that is rolled back, so the report is exact.
 */
class ImportContentBundle
{
    /** Report keys, in apply order. */
    public const array ENTITIES = ['categories', 'lesson_categories', 'cast_members', 'lessons', 'lesson_scenes', 'lesson_questions', 'content_items'];

    /** @var array<string, array{created: int, updated: int, unchanged: int}> */
    private array $counts = [];

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        private readonly MediaStorage $media,
        private readonly SaveContentItem $save,
    ) {}

    /**
     * @param  string  $path  a bundle directory or .zip
     * @return array{dry_run: bool, manifest: array<string, mixed>, counts: array<string, array{created: int, updated: int, unchanged: int}>, media: array{uploaded: int, present: int}, changes: int, warnings: list<string>}
     */
    public function handle(string $path, bool $dryRun = false): array
    {
        $this->counts = array_fill_keys(self::ENTITIES, ['created' => 0, 'updated' => 0, 'unchanged' => 0]);
        $this->warnings = [];
        $extracted = null;

        try {
            if (is_file($path)) {
                $extracted = $this->extract($path);
                $directory = $extracted;
            } elseif (is_dir($path)) {
                $directory = rtrim($path, '/');
            } else {
                throw new ContentBundleException("No bundle at {$path}.");
            }

            $manifest = $this->readManifest($directory);
            $this->verifyFiles($directory, $manifest);
            $data = $this->readData($directory);
            $this->validate($data, $manifest);

            $media = $this->uploadMedia($directory, $manifest, $dryRun);

            DB::beginTransaction();

            try {
                Model::withoutEvents(fn () => $this->apply($data));
                $dryRun ? DB::rollBack() : DB::commit();
            } catch (Throwable $e) {
                DB::rollBack();

                throw $e;
            }

            if (! $dryRun) {
                ReferenceCache::flush(...ReferenceCache::ALL);
            }
        } finally {
            if ($extracted !== null) {
                File::deleteDirectory($extracted);
            }
        }

        $changes = $media['uploaded'];

        foreach ($this->counts as $count) {
            $changes += $count['created'] + $count['updated'];
        }

        return [
            'dry_run' => $dryRun,
            'manifest' => $manifest,
            'counts' => $this->counts,
            'media' => $media,
            'changes' => $changes,
            'warnings' => array_values(array_unique([...array_map('strval', (array) ($manifest['warnings'] ?? [])), ...$this->warnings])),
        ];
    }

    private function extract(string $zipPath): string
    {
        $archive = new ZipArchive;

        if ($archive->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new ContentBundleException("{$zipPath} is not a readable .zip bundle.");
        }

        $problems = [];

        for ($i = 0; $i < $archive->numFiles; $i++) {
            $name = (string) $archive->getNameIndex($i);

            if (! str_ends_with($name, '/') && ! ContentBundle::isSafePath($name)) {
                $problems[] = "unsafe entry [{$name}]";
            }
        }

        if ($problems !== []) {
            $archive->close();

            throw ContentBundleException::withProblems('The .zip bundle is refused:', $problems);
        }

        $directory = storage_path('app/content-import-'.Str::random(12));
        File::ensureDirectoryExists($directory);
        $archive->extractTo($directory);
        $archive->close();

        return $directory;
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $directory): array
    {
        $file = $directory.'/'.ContentBundle::MANIFEST;

        if (! is_file($file)) {
            throw new ContentBundleException('The bundle has no '.ContentBundle::MANIFEST.'.');
        }

        $manifest = json_decode((string) file_get_contents($file), true);

        if (! is_array($manifest) || ($manifest['format'] ?? null) !== ContentBundle::FORMAT) {
            throw new ContentBundleException(ContentBundle::MANIFEST.' is not a '.ContentBundle::FORMAT.' manifest.');
        }

        $version = $manifest['format_version'] ?? null;

        if (! is_int($version) || $version < 1 || $version > ContentBundle::FORMAT_VERSION) {
            throw new ContentBundleException('Unsupported bundle format version ['.json_encode($version).']; this app reads up to '.ContentBundle::FORMAT_VERSION.'. Deploy the newer code first.');
        }

        if (! is_array($manifest['files'] ?? null)) {
            throw new ContentBundleException(ContentBundle::MANIFEST.' lists no files.');
        }

        return $manifest;
    }

    /**
     * Every listed file exists with its sha256, every data file is listed, nothing is unlisted.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function verifyFiles(string $directory, array $manifest): void
    {
        /** @var array<string, mixed> $files */
        $files = $manifest['files'];
        $problems = [];

        foreach (ContentBundle::DATA_FILES as $file) {
            if (! array_key_exists($file, $files)) {
                $problems[] = "{$file} is not listed";
            }
        }

        foreach ($files as $file => $hash) {
            $file = (string) $file;

            if (! ContentBundle::isSafePath($file)) {
                $problems[] = "unsafe path [{$file}]";
            } elseif (! is_file("{$directory}/{$file}")) {
                $problems[] = "{$file} is missing";
            } elseif (! is_string($hash) || ! hash_equals(strtolower($hash), (string) hash_file('sha256', "{$directory}/{$file}"))) {
                $problems[] = "{$file}: sha256 mismatch";
            }
        }

        foreach (File::allFiles($directory, true) as $found) {
            $relative = str_replace('\\', '/', $found->getRelativePathname());

            if ($relative !== ContentBundle::MANIFEST && ! array_key_exists($relative, $files)) {
                $problems[] = "{$relative} is not listed in the manifest";
            }
        }

        if ($problems !== []) {
            throw ContentBundleException::withProblems('The bundle failed its integrity check (nothing was imported):', $problems);
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function readData(string $directory): array
    {
        $data = [];

        foreach (ContentBundle::DATA_FILES as $set => $file) {
            $rows = json_decode((string) file_get_contents("{$directory}/{$file}"), true);

            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new ContentBundleException("{$file} is not a JSON list.");
            }

            foreach ($rows as $index => $row) {
                if (! is_array($row)) {
                    throw new ContentBundleException("{$file} row {$index} is not an object.");
                }
            }

            /** @var list<array<string, mixed>> $rows */
            $data[$set] = $rows;
        }

        return $data;
    }

    /**
     * Row shapes and references, against the bundle and the target, before anything is written.
     *
     * @param  array<string, list<array<string, mixed>>>  $data
     * @param  array<string, mixed>  $manifest
     */
    private function validate(array $data, array $manifest): void
    {
        $problems = [];
        $string = fn (array $row, string $key): bool => is_string($row[$key] ?? null) && trim($row[$key]) !== '';

        $categorySlugs = array_flip(Category::query()->pluck('slug')->all());
        $lessonCategorySlugs = array_flip(LessonCategory::query()->pluck('slug')->all());

        foreach ($data['categories'] as $i => $row) {
            if (! $string($row, 'slug') || ! is_array($row['name'] ?? null)) {
                $problems[] = "categories[{$i}]: slug and name are required";

                continue;
            }

            if (($row['parent_slug'] ?? null) !== null && ! isset($categorySlugs[$row['parent_slug']])) {
                $problems[] = "category {$row['slug']}: unknown parent [{$row['parent_slug']}] (parents come first)";
            }

            $categorySlugs[$row['slug']] = true;
        }

        foreach ($data['lesson_categories'] as $i => $row) {
            if (! $string($row, 'slug') || ! is_array($row['name'] ?? null)) {
                $problems[] = "lesson_categories[{$i}]: slug and name are required";

                continue;
            }

            if (($row['content_category_slug'] ?? null) !== null && ! isset($categorySlugs[$row['content_category_slug']])) {
                $problems[] = "lesson category {$row['slug']}: unknown content category [{$row['content_category_slug']}]";
            }

            $lessonCategorySlugs[$row['slug']] = true;
        }

        foreach ($data['cast_members'] as $i => $row) {
            if (! $string($row, 'persona')) {
                $problems[] = "cast_members[{$i}]: persona is required";
            }
        }

        $bundleLessons = [];
        $uuidOwners = Lesson::query()->whereIn('uuid', array_filter(array_column($data['lessons'], 'uuid'), 'is_string'))->pluck('slug', 'uuid')->all();

        foreach ($data['lessons'] as $i => $row) {
            if (! $string($row, 'slug') || ! $string($row, 'uuid') || ! Str::isUuid((string) $row['uuid']) || ! is_array($row['title'] ?? null)) {
                $problems[] = "lessons[{$i}]: slug, uuid and title are required";

                continue;
            }

            if (! in_array($row['status'] ?? null, Lesson::STATUSES, true)) {
                $problems[] = "lesson {$row['slug']}: unknown status";
            }

            if (! isset($lessonCategorySlugs[$row['category_slug'] ?? ''])) {
                $problems[] = "lesson {$row['slug']}: unknown lesson category [".($row['category_slug'] ?? '').']';
            }

            $owner = $uuidOwners[$row['uuid']] ?? null;

            if ($owner !== null && $owner !== $row['slug']) {
                $problems[] = "lesson {$row['slug']}: its uuid belongs to target lesson [{$owner}] (slug renamed? rename it on the target first)";
            }

            if (isset($bundleLessons[$row['slug']])) {
                $problems[] = "lesson {$row['slug']}: listed twice";
            }

            $bundleLessons[$row['slug']] = true;
        }

        $positions = [];

        foreach ($data['lesson_scenes'] as $i => $row) {
            $key = ($row['lesson_slug'] ?? '').'#'.json_encode($row['position'] ?? null);

            if (! isset($bundleLessons[$row['lesson_slug'] ?? '']) || ! is_int($row['position'] ?? null) || $row['position'] < 1) {
                $problems[] = "lesson_scenes[{$i}]: needs a lesson of the bundle and a position ≥ 1";
            } elseif (isset($positions[$key])) {
                $problems[] = "lesson {$row['lesson_slug']}: scene {$row['position']} listed twice";
            } elseif (isset($row['motion']) && ! in_array($row['motion'], LessonScene::MOTIONS, true)) {
                $problems[] = "lesson {$row['lesson_slug']}: scene {$row['position']} has an unknown motion";
            }

            $positions[$key] = true;
        }

        $refs = [];

        foreach (['lesson_questions', 'content_items'] as $set) {
            foreach ($data[$set] as $i => $row) {
                $ref = $row['source_ref'] ?? null;

                if (! $string($row, 'source_ref') || ! $string($row, 'type_key') || ! $string($row, 'locale') || ! is_array($row['payload'] ?? null) || ! is_array($row['answer'] ?? null)) {
                    $problems[] = "{$set}[{$i}]: source_ref, type_key, locale, payload and answer are required";

                    continue;
                }

                if (isset($refs[$ref])) {
                    $problems[] = "item {$ref}: listed twice";
                }

                $refs[$ref] = true;

                if (! in_array($row['status'] ?? null, ContentItem::STATUSES, true)) {
                    $problems[] = "item {$ref}: unknown status";
                }

                if (! isset($categorySlugs[$row['category_slug'] ?? ''])) {
                    $problems[] = "item {$ref}: unknown category [".($row['category_slug'] ?? '').']';
                }

                if ($set === 'lesson_questions' && ! isset($bundleLessons[$row['lesson_slug'] ?? ''])) {
                    $problems[] = "item {$ref}: its lesson is not in the bundle";
                }

                if ($set === 'content_items' && (($row['lesson_slug'] ?? null) !== null || str_starts_with((string) $ref, ContentBundle::SEED_REF_PREFIX))) {
                    $problems[] = "item {$ref}: admin items have no lesson and no seed ref";
                }

                if (isset($row['tags']) && (! is_array($row['tags']) || array_filter($row['tags'], fn ($tag): bool => ! is_string($tag) || trim($tag) === '') !== [])) {
                    $problems[] = "item {$ref}: tags must be names";
                }
            }
        }

        /** @var array<string, mixed> $files */
        $files = $manifest['files'];

        foreach (['lessons', 'lesson_scenes', 'cast_members'] as $set) {
            foreach ($data[$set] as $row) {
                foreach (ContentBundle::mediaPathsOf($row) as $mediaPath) {
                    if (! ContentBundle::isSafePath($mediaPath) || ! array_key_exists(ContentBundle::mediaFile($mediaPath), $files)) {
                        $owner = $row['slug'] ?? $row['lesson_slug'] ?? $row['persona'] ?? '?';
                        $problems[] = "{$owner}: media [{$mediaPath}] is not in the bundle";
                    }
                }
            }
        }

        if ($problems !== []) {
            throw ContentBundleException::withProblems('The bundle is refused (nothing was imported):', $problems);
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array{uploaded: int, present: int}
     */
    private function uploadMedia(string $directory, array $manifest, bool $dryRun): array
    {
        $disk = $this->media->disk();
        $result = ['uploaded' => 0, 'present' => 0];
        $prefix = ContentBundle::MEDIA_DIRECTORY.'/';

        foreach (array_keys((array) $manifest['files']) as $file) {
            $file = (string) $file;

            if (! str_starts_with($file, $prefix)) {
                continue;
            }

            $mediaPath = substr($file, strlen($prefix));

            if ($disk->exists($mediaPath)) {
                $result['present']++;

                continue;
            }

            $result['uploaded']++;

            if ($dryRun) {
                continue;
            }

            try {
                $contentType = MediaStorage::contentType(pathinfo($mediaPath, PATHINFO_EXTENSION));
            } catch (InvalidArgumentException) {
                $contentType = 'application/octet-stream';
            }

            $disk->put($mediaPath, (string) file_get_contents("{$directory}/{$file}"), [
                'CacheControl' => (string) config('lessons.media.cache_control'),
                'ContentType' => $contentType,
            ]);
        }

        return $result;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $data
     */
    private function apply(array $data): void
    {
        $categories = Category::query()->get()->keyBy('slug');
        $categoryIds = $categories->map(fn (Category $c): int => $c->id)->all();

        foreach ($data['categories'] as $row) {
            if (isset($categoryIds[$row['slug']])) {
                $this->counts['categories']['unchanged']++;

                continue;
            }

            $category = Category::query()->create([
                'parent_id' => $row['parent_slug'] !== null ? $categoryIds[$row['parent_slug']] : null,
                'slug' => $row['slug'],
                'name' => $row['name'],
                'icon' => $row['icon'] ?? null,
                'sort' => (int) ($row['sort'] ?? 0),
                'min_age' => $row['min_age'] ?? null,
                'max_age' => $row['max_age'] ?? null,
                'is_active' => (bool) ($row['is_active'] ?? true),
                'generators' => $row['generators'] ?? null,
            ]);
            $categoryIds[$category->slug] = $category->id;
            $this->counts['categories']['created']++;
        }

        $categorySlugs = array_flip($categoryIds);
        $lessonCategoryIds = $this->applyLessonCategories($data['lesson_categories'], $categoryIds, $categorySlugs);
        $this->applyCast($data['cast_members']);
        $lessonIds = $this->applyLessons($data['lessons'], $lessonCategoryIds);
        $this->applyScenes($data['lesson_scenes'], $lessonIds);

        $lessonSlugs = Lesson::query()->pluck('slug', 'id')->all();
        $this->applyItems('lesson_questions', $data['lesson_questions'], $categoryIds, $categorySlugs, $lessonIds, $lessonSlugs);
        $this->applyItems('content_items', $data['content_items'], $categoryIds, $categorySlugs, $lessonIds, $lessonSlugs);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $categoryIds
     * @param  array<int, string>  $categorySlugs
     * @return array<string, int> slug => id
     */
    private function applyLessonCategories(array $rows, array $categoryIds, array $categorySlugs): array
    {
        $existing = LessonCategory::query()->get()->keyBy('slug');

        foreach ($rows as $row) {
            /** @var LessonCategory|null $category */
            $category = $existing->get($row['slug']);

            if ($category !== null) {
                $row['is_active'] = (bool) $category->is_active;

                if (ContentBundle::same(ContentBundle::lessonCategoryRow($category, $categorySlugs[$category->content_category_id] ?? null), $row)) {
                    $this->counts['lesson_categories']['unchanged']++;

                    continue;
                }
            }

            $category ??= new LessonCategory(['slug' => $row['slug'], 'is_active' => (bool) ($row['is_active'] ?? true)]);
            $this->counts['lesson_categories'][$category->exists ? 'updated' : 'created']++;
            $category->fill([
                'name' => $row['name'],
                'icon' => $row['icon'] ?? null,
                'sort' => (int) ($row['sort'] ?? 0),
                'min_age' => $row['min_age'] ?? null,
                'max_age' => $row['max_age'] ?? null,
                'content_category_id' => ($row['content_category_slug'] ?? null) !== null ? $categoryIds[$row['content_category_slug']] : null,
            ])->save();
            $existing->put($category->slug, $category);
        }

        return $existing->map(fn (LessonCategory $c): int => $c->id)->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function applyCast(array $rows): void
    {
        $existing = LessonCastMember::query()->get()->keyBy('persona');

        foreach ($rows as $row) {
            /** @var LessonCastMember|null $member */
            $member = $existing->get($row['persona']);

            if ($member !== null && ContentBundle::same(ContentBundle::castRow($member), $row)) {
                $this->counts['cast_members']['unchanged']++;

                continue;
            }

            $member ??= new LessonCastMember(['persona' => $row['persona']]);
            $this->counts['cast_members'][$member->exists ? 'updated' : 'created']++;
            $member->fill(['sheet_path' => $row['sheet_path'] ?? null, 'sheet_meta' => $row['sheet_meta'] ?? null])->save();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $lessonCategoryIds
     * @return array<string, int> slug => id of the imported lessons
     */
    private function applyLessons(array $rows, array $lessonCategoryIds): array
    {
        $existing = Lesson::query()->whereIn('slug', array_column($rows, 'slug'))->get()->keyBy('slug');
        $categorySlugs = array_flip($lessonCategoryIds);
        $ids = [];

        foreach ($rows as $row) {
            /** @var Lesson|null $lesson */
            $lesson = $existing->get($row['slug']);

            if ($lesson !== null) {
                $row['uuid'] = $lesson->uuid;

                if (ContentBundle::same(ContentBundle::lessonRow($lesson, $categorySlugs[$lesson->lesson_category_id] ?? ''), $row)) {
                    $this->counts['lessons']['unchanged']++;
                    $ids[$lesson->slug] = $lesson->id;

                    continue;
                }
            }

            $lesson ??= new Lesson(['slug' => $row['slug'], 'uuid' => $row['uuid']]);
            $this->counts['lessons'][$lesson->exists ? 'updated' : 'created']++;
            $lesson->fill([
                'lesson_category_id' => $lessonCategoryIds[$row['category_slug']],
                'sort' => (int) ($row['sort'] ?? 0),
                'title' => $row['title'],
                'summary' => $row['summary'] ?? null,
                'min_age' => $row['min_age'] ?? null,
                'max_age' => $row['max_age'] ?? null,
                'status' => $row['status'],
                'thumbnail_path' => $row['thumbnail_path'] ?? null,
                'source' => $row['source'] ?? Lesson::SOURCE_MANUAL,
                'generation_meta' => $row['generation_meta'] ?? null,
                'published_at' => self::date($row['published_at'] ?? null),
            ])->save();
            $ids[$lesson->slug] = $lesson->id;
        }

        return $ids;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $lessonIds
     */
    private function applyScenes(array $rows, array $lessonIds): void
    {
        $existing = LessonScene::query()->whereIn('lesson_id', array_values($lessonIds))->get()
            ->keyBy(fn (LessonScene $scene): string => $scene->lesson_id.'#'.$scene->position);
        $slugs = array_flip($lessonIds);
        $seen = [];

        foreach ($rows as $row) {
            $lessonId = $lessonIds[$row['lesson_slug']];
            $key = $lessonId.'#'.$row['position'];
            $seen[$key] = true;
            /** @var LessonScene|null $scene */
            $scene = $existing->get($key);

            if ($scene !== null && ContentBundle::same(ContentBundle::sceneRow($scene, $row['lesson_slug']), $row)) {
                $this->counts['lesson_scenes']['unchanged']++;

                continue;
            }

            $scene ??= new LessonScene(['lesson_id' => $lessonId, 'position' => $row['position']]);
            $this->counts['lesson_scenes'][$scene->exists ? 'updated' : 'created']++;
            $scene->fill([
                'image_path' => $row['image_path'] ?? null,
                'image_prompt' => $row['image_prompt'] ?? null,
                'characters' => $row['characters'] ?? null,
                'image_alt' => $row['image_alt'] ?? null,
                'caption' => $row['caption'] ?? null,
                'audio_paths' => $row['audio_paths'] ?? null,
                'audio_durations_ms' => $row['audio_durations_ms'] ?? null,
                'motion' => $row['motion'] ?? 'still',
            ])->save();
        }

        foreach ($existing as $key => $scene) {
            if (! isset($seen[$key])) {
                $this->warnings[] = "Lesson {$slugs[$scene->lesson_id]}: scene {$scene->position} exists only on the target and was kept.";
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $categoryIds
     * @param  array<int, string>  $categorySlugs
     * @param  array<string, int>  $lessonIds  imported lessons
     * @param  array<int, string>  $lessonSlugs  every target lesson
     */
    private function applyItems(string $set, array $rows, array $categoryIds, array $categorySlugs, array $lessonIds, array $lessonSlugs): void
    {
        $existing = collect();

        foreach (array_chunk(array_column($rows, 'source_ref'), 500) as $refs) {
            $existing = $existing->merge(ContentItem::query()->with('tags')->whereIn('source_ref', $refs)->get()->keyBy('source_ref'));
        }

        $tagNames = array_values(array_unique(array_merge([], ...array_map(fn (array $row): array => (array) ($row['tags'] ?? []), $rows))));
        $tags = Tag::query()->whereIn('name', $tagNames)->get()->keyBy('name');

        foreach ($rows as $row) {
            $row['tags'] = array_values((array) ($row['tags'] ?? []));
            /** @var ContentItem|null $item */
            $item = $existing->get($row['source_ref']);
            $missingTags = $row['tags'];

            if ($item !== null) {
                $current = ContentBundle::itemRow($item, $categorySlugs[$item->category_id] ?? '', $item->lesson_id !== null ? ($lessonSlugs[$item->lesson_id] ?? null) : null);
                $missingTags = array_values(array_diff($row['tags'], $current['tags']));
                $current['tags'] = $row['tags'];

                if (ContentBundle::same($current, $row) && $missingTags === []) {
                    $this->counts[$set]['unchanged']++;

                    continue;
                }
            }

            $item ??= new ContentItem(['source_ref' => $row['source_ref']]);
            $this->counts[$set][$item->exists ? 'updated' : 'created']++;
            $item->fill([
                'lesson_id' => ($row['lesson_slug'] ?? null) !== null ? $lessonIds[$row['lesson_slug']] : null,
                'lesson_position' => $row['lesson_position'] ?? null,
                'category_id' => $categoryIds[$row['category_slug']],
                'type_key' => $row['type_key'],
                'locale' => $row['locale'],
                'translation_group' => $row['translation_group'] ?? null,
                'cross_locale' => (bool) ($row['cross_locale'] ?? true),
                'difficulty' => (int) ($row['difficulty'] ?? 3),
                'min_age' => $row['min_age'] ?? null,
                'max_age' => $row['max_age'] ?? null,
                'payload' => $row['payload'],
                'answer' => $row['answer'],
                'status' => $row['status'],
                'source' => $row['source'] ?? 'manual',
                'published_at' => self::date($row['published_at'] ?? null),
            ]);

            try {
                $this->save->assertValid($item);
            } catch (ValidationException $e) {
                throw new ContentBundleException("Item {$row['source_ref']} is invalid: ".implode(' ', array_merge(...array_values($e->errors()))));
            }

            $item->save();

            foreach ($missingTags as $name) {
                $tag = $tags->get($name) ?? Tag::query()->create(['name' => $name]);
                $tags->put($name, $tag);
                $item->tags()->syncWithoutDetaching([$tag->id]);
            }
        }

        if ($set === 'lesson_questions' && $lessonIds !== []) {
            $kept = ContentItem::query()->whereIn('lesson_id', array_values($lessonIds))
                ->where(fn ($q) => $q->whereNull('source_ref')->orWhereNotIn('source_ref', array_column($rows, 'source_ref')))
                ->get(['id', 'lesson_id', 'source_ref', 'locale', 'lesson_position']);

            foreach ($kept as $item) {
                $this->warnings[] = 'Lesson '.($lessonSlugs[$item->lesson_id] ?? '?')." question #{$item->id} ({$item->locale}, position {$item->lesson_position}) exists only on the target and was kept.";
            }
        }
    }

    private static function date(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value)->setTimezone((string) config('app.timezone')) : null;
    }
}
