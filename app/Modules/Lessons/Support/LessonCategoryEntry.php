<?php

namespace App\Modules\Lessons\Support;

use App\Modules\Lessons\Models\LessonCategory;

/**
 * One listed lesson category as a member sees it (LessonCatalog).
 */
final readonly class LessonCategoryEntry
{
    /**
     * @param  list<int>  $lessonIds  visible lessons, in order
     */
    public function __construct(
        public LessonCategory $category,
        public string $locale,
        public bool $isLocked,
        public array $lessonIds,
        public int $completedCount,
    ) {}
}
