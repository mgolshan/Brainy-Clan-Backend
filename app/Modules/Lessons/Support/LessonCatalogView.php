<?php

namespace App\Modules\Lessons\Support;

use App\Modules\Family\Models\FamilyMember;

/**
 * The result of LessonCatalog::for(): listed categories (sort order) and visible lessons.
 */
final readonly class LessonCatalogView
{
    /**
     * @param  array<int, LessonCategoryEntry>  $categories  by id, in sort order
     * @param  array<int, LessonEntry>  $lessons  by id, in category then lesson order
     */
    public function __construct(
        public FamilyMember $member,
        public string $locale,
        public array $categories,
        public array $lessons,
    ) {}

    public function category(int $id): ?LessonCategoryEntry
    {
        return $this->categories[$id] ?? null;
    }

    public function lesson(int $id): ?LessonEntry
    {
        return $this->lessons[$id] ?? null;
    }

    /**
     * @return list<LessonEntry>
     */
    public function lessonsIn(LessonCategoryEntry $category): array
    {
        return array_values(array_map(fn (int $id): LessonEntry => $this->lessons[$id], $category->lessonIds));
    }

    /**
     * @return list<LessonEntry>
     */
    public function unlocked(): array
    {
        return array_values(array_filter($this->lessons, fn (LessonEntry $entry): bool => ! $entry->isLocked));
    }
}
