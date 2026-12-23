<?php

namespace App\Modules\Lessons\Support;

use App\Modules\Content\Models\ContentItem;
use App\Modules\Lessons\Models\Lesson;
use Illuminate\Support\Collection;

/**
 * A lesson's questions for one locale (docs/API.md "Lessons"): per `lesson_position`, the published
 * multiple-choice item in that locale, else the English one; in question order. One query.
 */
class LessonQuestions
{
    public const string TYPE = 'multiple_choice';

    /**
     * @return Collection<int, ContentItem>
     */
    public function for(Lesson $lesson, string $locale): Collection
    {
        $locales = array_values(array_unique([$locale, 'en']));

        return ContentItem::query()
            ->where('lesson_id', $lesson->id)
            ->where('status', ContentItem::STATUS_PUBLISHED)
            ->where('type_key', self::TYPE)
            ->whereIn('locale', $locales)
            ->orderBy('lesson_position')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (ContentItem $item): int => (int) $item->lesson_position)
            ->map(fn (Collection $rows): ContentItem => $rows->firstWhere('locale', $locale) ?? $rows->first())
            ->values();
    }
}
