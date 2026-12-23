<?php

namespace App\Modules\Lessons\Http\Resources;

use App\Modules\Lessons\Support\LessonEntry;
use App\Modules\Lessons\Support\MediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lesson list item (docs/API.md "Lessons" → "Objects"). `thumbnail_url` is a CDN URL.
 *
 * @property LessonEntry $resource
 */
class LessonResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, category_id: int, title: string, summary: string|null, duration_seconds: int, thumbnail_url: string|null, question_count: int, is_locked: bool, completed: bool, best_score: int|null}
     */
    public function toArray(Request $request): array
    {
        return self::present($this->resource);
    }

    /**
     * @return array{id: int, slug: string, category_id: int, title: string, summary: string|null, duration_seconds: int, thumbnail_url: string|null, question_count: int, is_locked: bool, completed: bool, best_score: int|null}
     */
    public static function present(LessonEntry $entry): array
    {
        $lesson = $entry->lesson;

        return [
            'id' => $lesson->id,
            'slug' => $lesson->slug,
            'category_id' => $lesson->lesson_category_id,
            'title' => $lesson->localizedTitle($entry->locale),
            'summary' => $lesson->localizedSummary($entry->locale),
            'duration_seconds' => $entry->durationSeconds(),
            'thumbnail_url' => MediaUrl::for($entry->thumbnailPath()),
            'question_count' => $entry->questionCount,
            'is_locked' => $entry->isLocked,
            'completed' => $entry->completed(),
            'best_score' => $entry->bestScore,
        ];
    }
}
