<?php

namespace App\Modules\Lessons\Actions;

use App\Modules\Lessons\Models\Lesson;
use Illuminate\Validation\ValidationException;

/**
 * Moves a lesson to another status. Publishing checks the publishing rule (CheckLessonPublishable)
 * and fails with a validation error on `status` listing every problem; the first publication sets
 * `published_at`. Used by the admin (form, table actions) and anything else that publishes.
 */
class ChangeLessonStatus
{
    public function __construct(private readonly CheckLessonPublishable $check) {}

    /**
     * @throws ValidationException
     */
    public function handle(Lesson $lesson, string $status): Lesson
    {
        if (! in_array($status, Lesson::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Status must be one of: '.implode(', ', Lesson::STATUSES).'.']);
        }

        if ($status === Lesson::STATUS_PUBLISHED) {
            $this->assertPublishable($lesson);
        }

        $lesson->status = $status;

        if ($status === Lesson::STATUS_PUBLISHED && $lesson->published_at === null) {
            $lesson->published_at = now();
        }

        $lesson->save();

        return $lesson;
    }

    /**
     * @throws ValidationException
     */
    public function assertPublishable(Lesson $lesson): void
    {
        $errors = $this->check->errors($lesson);

        if ($errors !== []) {
            throw ValidationException::withMessages(['status' => ['This lesson cannot be published yet: '.implode(' ', $errors)]]);
        }
    }
}
