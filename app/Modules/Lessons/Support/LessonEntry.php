<?php

namespace App\Modules\Lessons\Support;

use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonScene;
use Carbon\CarbonImmutable;

/**
 * One visible lesson as a member sees it (LessonCatalog): lock, question count and completion.
 * The lesson has its `scenes` and `category` loaded.
 */
final readonly class LessonEntry
{
    public function __construct(
        public Lesson $lesson,
        public string $locale,
        public bool $isLocked,
        public int $questionCount,
        public ?CarbonImmutable $completedAt,
        public ?int $bestScore,
    ) {}

    public function completed(): bool
    {
        return $this->completedAt !== null;
    }

    /**
     * Sum of the scenes' durations in this locale, in seconds (rounded).
     */
    public function durationSeconds(): int
    {
        return (int) round($this->lesson->scenes->sum(fn (LessonScene $scene): int => $scene->durationMsFor($this->locale)) / 1000);
    }

    /**
     * The thumbnail, else the first scene's picture (a stored path, see MediaUrl).
     */
    public function thumbnailPath(): ?string
    {
        if (filled($this->lesson->thumbnail_path)) {
            return $this->lesson->thumbnail_path;
        }

        $first = $this->lesson->scenes->first(fn (LessonScene $scene): bool => filled($scene->image_path));

        return $first?->image_path;
    }
}
