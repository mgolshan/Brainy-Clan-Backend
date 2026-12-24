<?php

namespace App\Modules\Content\Actions;

use App\Modules\Content\Models\Category;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Content\Support\ContentBundle;
use App\Modules\Content\Support\ContentBundleException;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCastMember;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Support\MediaStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use ZipArchive;

/**
 * Writes a content bundle (ContentBundle) of the content that lives only in this database and on
 * the `media` disk, to ship it to another environment with ImportContentBundle:
 *
 * - lessons (`$lessons`): lessons in `$statuses` with all their scenes and questions (every
 *   status and locale), all lesson categories, the lesson cast and every media file they point at;
 * - admin content items (`$questions`): items outside lessons, in `$statuses`, whose `source_ref`
 *   does not start with `seed:`. Seed items (ContentSeeder) ship with the code; an admin edit of a
 *   seed item is not exported (the next `db:seed` would overwrite it on the target anyway) but
 *   listed as a warning, so it can be moved into the seed files.
 *
 * Every exported item needs a stable key: one without a `source_ref` (admin form, lesson question
 * added by hand, CSV row without ref) gets `admin:{uuid}` here, saved on this database, so later
 * exports reuse it. Content categories referenced by the rows (with their parents) are included.
 */
class ExportContentBundle
{
    public function __construct(private readonly MediaStorage $media) {}

    /**
     * @param  string  $target  a directory (must not exist or be empty) or a path ending in `.zip`
     * @param  list<string>  $statuses  lesson and admin item statuses to export
     * @return array{path: string, counts: array<string, int>, bytes: int, files: int, refs_assigned: int, warnings: list<string>}
     */
    public function handle(string $target, bool $lessons = true, bool $questions = true, array $statuses = ContentBundle::DEFAULT_STATUSES): array
    {
        $invalid = array_diff($statuses, Lesson::STATUSES);

        if ($statuses === [] || $invalid !== []) {
            throw new ContentBundleException('Unknown status: '.implode(', ', $invalid ?: ['(none)']).'. Use: '.implode(', ', Lesson::STATUSES).'.');
        }

        $zip = str_ends_with(strtolower($target), '.zip');
        $directory = $zip ? dirname($target).'/.'.basename($target, '.zip').'-'.Str::random(8) : rtrim($target, '/');

        if ($zip && File::exists($target)) {
            throw new ContentBundleException("{$target} already exists.");
        }

        if (! $zip && File::isDirectory($directory) && File::files($directory, true) !== []) {
            throw new ContentBundleException("{$directory} is not empty.");
        }

        $refsAssigned = $this->assignMissingRefs($lessons, $questions, $statuses);
        $categorySlugs = Category::query()->pluck('slug', 'id')->all();
        $categoryParents = Category::query()->pluck('parent_id', 'id')->all();
        $data = array_fill_keys(array_keys(ContentBundle::DATA_FILES), []);
        $usedCategoryIds = [];

        if ($lessons) {
            $lessonCategories = LessonCategory::query()->ordered()->get();
            $lessonCategorySlugs = $lessonCategories->pluck('slug', 'id')->all();

            foreach ($lessonCategories as $category) {
                $data['lesson_categories'][] = ContentBundle::lessonCategoryRow($category, $categorySlugs[$category->content_category_id] ?? null);
                $usedCategoryIds[] = $category->content_category_id;
            }

            foreach (LessonCastMember::query()->orderBy('persona')->get() as $member) {
                $data['cast_members'][] = ContentBundle::castRow($member);
            }

            $exported = Lesson::query()->with(['scenes', 'questions.tags'])->whereIn('status', $statuses)->orderBy('id')->get();

            foreach ($exported as $lesson) {
                $data['lessons'][] = ContentBundle::lessonRow($lesson, (string) $lessonCategorySlugs[$lesson->lesson_category_id]);

                foreach ($lesson->scenes as $scene) {
                    $data['lesson_scenes'][] = ContentBundle::sceneRow($scene, $lesson->slug);
                }

                foreach ($lesson->questions as $item) {
                    $data['lesson_questions'][] = ContentBundle::itemRow($item, (string) $categorySlugs[$item->category_id], $lesson->slug);
                    $usedCategoryIds[] = $item->category_id;
                }
            }
        }

        if ($questions) {
            $this->adminItems($statuses)->with('tags')->orderBy('id')
                ->chunk(500, function ($items) use (&$data, &$usedCategoryIds, $categorySlugs): void {
                    foreach ($items as $item) {
                        $data['content_items'][] = ContentBundle::itemRow($item, (string) $categorySlugs[$item->category_id], null);
                        $usedCategoryIds[] = $item->category_id;
                    }
                });
        }

        $data['categories'] = $this->categoryRows($usedCategoryIds, $categoryParents);

        $hashes = [];
        $bytes = 0;

        try {
            File::ensureDirectoryExists($directory);
            $hashes += $this->copyMedia($data, $directory, $bytes);

            foreach (ContentBundle::DATA_FILES as $set => $file) {
                $json = (string) json_encode($data[$set], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                File::ensureDirectoryExists(dirname("{$directory}/{$file}"));
                File::put("{$directory}/{$file}", $json);
                $hashes[$file] = hash('sha256', $json);
                $bytes += strlen($json);
            }

            ksort($hashes);
            $counts = array_map('count', $data) + ['media' => count($hashes) - count(ContentBundle::DATA_FILES)];
            $warnings = $this->editedSeedWarnings();

            File::put($directory.'/'.ContentBundle::MANIFEST, (string) json_encode([
                'format' => ContentBundle::FORMAT,
                'format_version' => ContentBundle::FORMAT_VERSION,
                'created_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'app_version' => (string) config('app.version'),
                'app_env' => (string) app()->environment(),
                'options' => ['lessons' => $lessons, 'questions' => $questions, 'statuses' => array_values($statuses)],
                'counts' => $counts,
                'bytes' => $bytes,
                'warnings' => $warnings,
                'files' => $hashes,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            if ($zip) {
                $this->zip($directory, $target);
            }
        } finally {
            if ($zip) {
                File::deleteDirectory($directory);
            }
        }

        return [
            'path' => $zip ? $target : $directory,
            'counts' => $counts,
            'bytes' => $bytes,
            'files' => count($hashes) + 1,
            'refs_assigned' => $refsAssigned,
            'warnings' => $warnings,
        ];
    }

    /**
     * Items outside lessons that are not seed data (see the class comment).
     *
     * @param  list<string>  $statuses
     * @return Builder<ContentItem>
     */
    private function adminItems(array $statuses): Builder
    {
        return ContentItem::query()
            ->whereNull('lesson_id')
            ->whereIn('status', $statuses)
            ->where(fn (Builder $q) => $q->whereNull('source_ref')->orWhere('source_ref', 'not like', ContentBundle::SEED_REF_PREFIX.'%'));
    }

    /**
     * Gives every item about to be exported a permanent `admin:{uuid}` ref when it has none.
     *
     * @param  list<string>  $statuses
     */
    private function assignMissingRefs(bool $lessons, bool $questions, array $statuses): int
    {
        $ids = [];

        if ($lessons) {
            $lessonIds = Lesson::query()->whereIn('status', $statuses)->pluck('id')->all();
            $ids = ContentItem::query()->whereIn('lesson_id', $lessonIds)->whereNull('source_ref')->pluck('id')->all();
        }

        if ($questions) {
            $ids = [...$ids, ...$this->adminItems($statuses)->whereNull('source_ref')->pluck('id')->all()];
        }

        foreach ($ids as $id) {
            ContentItem::query()->whereKey($id)->whereNull('source_ref')
                ->update(['source_ref' => ContentBundle::ADMIN_REF_PREFIX.Str::uuid()]);
        }

        return count($ids);
    }

    /**
     * The used content categories and all their ancestors, parents first.
     *
     * @param  list<int|null>  $ids
     * @param  array<int, int|null>  $parents
     * @return list<array<string, mixed>>
     */
    private function categoryRows(array $ids, array $parents): array
    {
        $wanted = [];
        $queue = array_values(array_filter(array_unique($ids)));

        while ($queue !== []) {
            $id = (int) array_pop($queue);

            if (isset($wanted[$id]) || ! array_key_exists($id, $parents)) {
                continue;
            }

            $wanted[$id] = true;

            if ($parents[$id] !== null) {
                $queue[] = (int) $parents[$id];
            }
        }

        $categories = Category::query()->whereKey(array_keys($wanted))->get()->keyBy('id');
        $rows = [];
        $done = [];

        while (count($done) < $categories->count()) {
            $before = count($done);

            foreach ($categories as $id => $category) {
                $parentId = $category->parent_id;

                if (isset($done[$id]) || ($parentId !== null && ! isset($done[$parentId]) && $categories->has($parentId))) {
                    continue;
                }

                $rows[] = ContentBundle::categoryRow($category, $parentId !== null ? $categories->get($parentId)?->slug : null);
                $done[$id] = true;
            }

            if (count($done) === $before) {
                throw new ContentBundleException('The category tree has a cycle.');
            }
        }

        return $rows;
    }

    /**
     * Copies every media file the rows point at into `media/`, failing when one is missing.
     *
     * @param  array<string, list<array<string, mixed>>>  $data
     * @return array<string, string> bundle file => sha256
     */
    private function copyMedia(array $data, string $directory, int &$bytes): array
    {
        $paths = [];

        foreach (['lessons', 'lesson_scenes', 'cast_members'] as $set) {
            foreach ($data[$set] as $row) {
                foreach (ContentBundle::mediaPathsOf($row) as $path) {
                    $paths[$path] = $row['slug'] ?? $row['lesson_slug'] ?? $row['persona'] ?? '?';
                }
            }
        }

        ksort($paths);
        $disk = $this->media->disk();
        $problems = [];

        foreach ($paths as $path => $owner) {
            if (! ContentBundle::isSafePath($path)) {
                $problems[] = "{$owner}: unsafe media path [{$path}]";
            } elseif (! $disk->exists($path)) {
                $problems[] = "{$owner}: [{$path}] is missing on the media disk";
            }
        }

        if ($problems !== []) {
            throw ContentBundleException::withProblems('Media files are missing; fix or regenerate them (or export without those lessons):', $problems);
        }

        $hashes = [];

        foreach (array_keys($paths) as $path) {
            $contents = (string) $disk->get($path);
            $file = ContentBundle::mediaFile($path);
            File::ensureDirectoryExists(dirname("{$directory}/{$file}"));
            File::put("{$directory}/{$file}", $contents);
            $hashes[$file] = hash('sha256', $contents);
            $bytes += strlen($contents);
        }

        return $hashes;
    }

    /**
     * Seed items an admin changed (activity log; seeders write without events): not exported.
     *
     * @return list<string>
     */
    private function editedSeedWarnings(): array
    {
        $editedIds = Activity::query()
            ->where('subject_type', (new ContentItem)->getMorphClass())
            ->where('event', 'updated')
            ->distinct()
            ->pluck('subject_id')
            ->all();

        if ($editedIds === []) {
            return [];
        }

        $refs = ContentItem::query()->whereKey($editedIds)->whereNull('lesson_id')
            ->where('source_ref', 'like', ContentBundle::SEED_REF_PREFIX.'%')
            ->orderBy('source_ref')->pluck('source_ref')->all();

        return array_map(fn ($ref): string => "Seed item {$ref} was edited in the admin and is not exported: move the change into database/seeders/data.", $refs);
    }

    private function zip(string $directory, string $target): void
    {
        File::ensureDirectoryExists(dirname($target));
        $archive = new ZipArchive;

        if ($archive->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new ContentBundleException("Cannot create {$target}.");
        }

        foreach (File::allFiles($directory, true) as $file) {
            $archive->addFile($file->getPathname(), str_replace('\\', '/', $file->getRelativePathname()));
        }

        $archive->close();
    }
}
