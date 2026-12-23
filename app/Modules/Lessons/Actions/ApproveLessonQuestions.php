<?php

namespace App\Modules\Lessons\Actions;

use App\Modules\Content\Actions\SaveContentItem;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Lessons\Models\Lesson;
use Illuminate\Validation\ValidationException;

/**
 * Publishes a lesson's draft questions (both languages) through SaveContentItem, recording the
 * reviewer. Players only see them once the lesson itself is published. Used by "Approve AI
 * questions" and by PublishLessonWithQuestions.
 */
class ApproveLessonQuestions
{
    public function __construct(private readonly SaveContentItem $save) {}

    /**
     * How many draft questions the lesson has (what handle() would publish).
     */
    public function draftCount(Lesson $lesson): int
    {
        return $lesson->questions()->where('status', ContentItem::STATUS_DRAFT)->count();
    }

    /**
     * @return int how many questions were published
     *
     * @throws ValidationException when a question's payload is invalid
     */
    public function handle(Lesson $lesson, ?int $reviewerId = null): int
    {
        $items = $lesson->questions()->where('status', ContentItem::STATUS_DRAFT)->get();

        foreach ($items as $item) {
            $this->save->handle(['status' => ContentItem::STATUS_PUBLISHED, 'reviewed_by' => $reviewerId], $item);
        }

        $lesson->unsetRelation('questions');

        return $items->count();
    }
}
