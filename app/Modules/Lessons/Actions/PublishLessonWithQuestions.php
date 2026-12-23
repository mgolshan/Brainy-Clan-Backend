<?php

namespace App\Modules\Lessons\Actions;

use App\Modules\Lessons\Models\Lesson;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Publish lesson and questions": in one database transaction, publishes the lesson's draft
 * questions (ApproveLessonQuestions) and then the lesson (ChangeLessonStatus, so every other part
 * of the publishing rule still applies: pictures, captions, 30–180 seconds). If the lesson cannot
 * be published, nothing changes (the questions stay drafts) and the validation error is thrown.
 */
class PublishLessonWithQuestions
{
    public function __construct(
        private readonly ApproveLessonQuestions $approve,
        private readonly ChangeLessonStatus $status,
    ) {}

    /**
     * @return int how many questions were published
     *
     * @throws ValidationException
     */
    public function handle(Lesson $lesson, ?int $reviewerId = null): int
    {
        try {
            return DB::transaction(function () use ($lesson, $reviewerId): int {
                $count = $this->approve->handle($lesson, $reviewerId);
                $lesson->unsetRelation('scenes');
                $this->status->handle($lesson, Lesson::STATUS_PUBLISHED);

                return $count;
            });
        } finally {
            // In-memory relations may hold rolled-back states; reload them on next use.
            $lesson->unsetRelation('questions');
        }
    }
}
