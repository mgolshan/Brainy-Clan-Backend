<?php

namespace App\Modules\Content\Support;

use App\Modules\Content\Models\Category;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCastMember;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Models\LessonScene;
use Carbon\CarbonInterface;

/**
 * The content bundle format shipped from dev to production (`content:export` / `content:import`,
 * docs/DEPLOY.md "Shipping content from dev"). A bundle is a directory (or a .zip of it):
 *
 *     manifest.json              format, version, created_at, app version, options, counts, sha256 of every file
 *     data/categories.json       content categories the rows reference (and their parents), by slug
 *     data/lesson_categories.json
 *     data/cast_members.json     lesson cast reference sheets, by persona
 *     data/lessons.json          by slug (category by slug)
 *     data/lesson_scenes.json    by lesson slug + position
 *     data/lesson_questions.json content items with a lesson, by source_ref (lesson by slug)
 *     data/content_items.json    admin-made content items (not in the seed files), by source_ref
 *     media/{path}               every referenced file of the `media` disk, under its own path
 *
 * Rows never carry auto-increment ids: every foreign key is a stable key (slug, persona,
 * source_ref) mapped back to the target's ids on import. The row builders below are used both to
 * export and, on import, to tell whether a target row already matches (same builder, same shape).
 */
final class ContentBundle
{
    public const string FORMAT = 'brainy-clan-content-bundle';

    public const int FORMAT_VERSION = 1;

    public const string MANIFEST = 'manifest.json';

    public const string MEDIA_DIRECTORY = 'media';

    /** Data set => file inside the bundle (always all present, possibly empty lists). */
    public const array DATA_FILES = [
        'categories' => 'data/categories.json',
        'lesson_categories' => 'data/lesson_categories.json',
        'cast_members' => 'data/cast_members.json',
        'lessons' => 'data/lessons.json',
        'lesson_scenes' => 'data/lesson_scenes.json',
        'lesson_questions' => 'data/lesson_questions.json',
        'content_items' => 'data/content_items.json',
    ];

    /** Seed items (ContentSeeder) carry `seed:` refs; they ship with the code, never in a bundle. */
    public const string SEED_REF_PREFIX = 'seed:';

    /** Ref given at export to an exported item that had none (admin form, CSV row without ref). */
    public const string ADMIN_REF_PREFIX = 'admin:';

    /** Lesson statuses exported by default. */
    public const array DEFAULT_STATUSES = [Lesson::STATUS_PUBLISHED, Lesson::STATUS_REVIEW];

    /**
     * @return array<string, mixed>
     */
    public static function categoryRow(Category $category, ?string $parentSlug): array
    {
        return [
            'slug' => $category->slug,
            'parent_slug' => $parentSlug,
            'name' => $category->name,
            'icon' => $category->icon,
            'sort' => (int) $category->sort,
            'min_age' => $category->min_age,
            'max_age' => $category->max_age,
            'is_active' => (bool) $category->is_active,
            'generators' => $category->generators,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function lessonCategoryRow(LessonCategory $category, ?string $contentCategorySlug): array
    {
        return [
            'slug' => $category->slug,
            'name' => $category->name,
            'icon' => $category->icon,
            'sort' => (int) $category->sort,
            'min_age' => $category->min_age,
            'max_age' => $category->max_age,
            'is_active' => (bool) $category->is_active,
            'content_category_slug' => $contentCategorySlug,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function castRow(LessonCastMember $member): array
    {
        return [
            'persona' => $member->persona,
            'sheet_path' => $member->sheet_path,
            'sheet_meta' => $member->sheet_meta,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function lessonRow(Lesson $lesson, string $categorySlug): array
    {
        return [
            'slug' => $lesson->slug,
            'uuid' => $lesson->uuid,
            'category_slug' => $categorySlug,
            'sort' => (int) $lesson->sort,
            'title' => $lesson->title,
            'summary' => $lesson->summary,
            'min_age' => $lesson->min_age,
            'max_age' => $lesson->max_age,
            'status' => $lesson->status,
            'thumbnail_path' => $lesson->thumbnail_path,
            'source' => $lesson->source,
            'generation_meta' => $lesson->generation_meta,
            'published_at' => self::date($lesson->published_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function sceneRow(LessonScene $scene, string $lessonSlug): array
    {
        return [
            'lesson_slug' => $lessonSlug,
            'position' => (int) $scene->position,
            'image_path' => $scene->image_path,
            'image_prompt' => $scene->image_prompt,
            'characters' => $scene->characters,
            'image_alt' => $scene->image_alt,
            'caption' => $scene->caption,
            'audio_paths' => $scene->audio_paths,
            'audio_durations_ms' => $scene->audio_durations_ms,
            'motion' => $scene->motion,
        ];
    }

    /**
     * A content item (lesson question or admin item). `tags`: sorted tag names (needs `tags` loaded).
     * Batch and reviewer ids are local to the source environment and are not shipped.
     *
     * @return array<string, mixed>
     */
    public static function itemRow(ContentItem $item, string $categorySlug, ?string $lessonSlug): array
    {
        $tags = $item->tags->pluck('name')->map(fn ($name): string => (string) $name)->sort()->values()->all();

        return [
            'source_ref' => (string) $item->source_ref,
            'lesson_slug' => $lessonSlug,
            'lesson_position' => $item->lesson_position,
            'category_slug' => $categorySlug,
            'type_key' => $item->type_key,
            'locale' => $item->locale,
            'translation_group' => $item->translation_group,
            'cross_locale' => (bool) $item->cross_locale,
            'difficulty' => (int) $item->difficulty,
            'min_age' => $item->min_age,
            'max_age' => $item->max_age,
            'payload' => $item->payload,
            'answer' => $item->answer,
            'status' => $item->status,
            'source' => $item->source,
            'published_at' => self::date($item->published_at),
            'tags' => $tags,
        ];
    }

    /**
     * Media-disk paths a lesson, scene or cast row points at (absolute URLs are already public).
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    public static function mediaPathsOf(array $row): array
    {
        $paths = [];

        foreach (['thumbnail_path', 'image_path', 'sheet_path'] as $key) {
            $paths[] = $row[$key] ?? null;
        }

        foreach ((array) ($row['audio_paths'] ?? []) as $path) {
            $paths[] = $path;
        }

        return array_values(array_filter(
            array_map(fn ($path): ?string => is_string($path) && trim($path) !== '' ? $path : null, $paths),
            fn (?string $path): bool => $path !== null && preg_match('#^https?://#i', $path) !== 1,
        ));
    }

    /**
     * True when two rows hold the same values, whatever the key order of their JSON objects.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function same(array $a, array $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    /**
     * Objects sorted by key (lists keep their order), recursively.
     */
    public static function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::normalize(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * A relative path without `..`, backslashes, empty segments or control characters.
     */
    public static function isSafePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || preg_match('/[\x00-\x1f]/', $path) === 1) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    public static function mediaFile(string $mediaPath): string
    {
        return self::MEDIA_DIRECTORY.'/'.$mediaPath;
    }

    public static function date(?CarbonInterface $date): ?string
    {
        return $date?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
