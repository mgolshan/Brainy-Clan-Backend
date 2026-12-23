<?php

namespace App\Modules\Lessons\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Lessons\Http\Resources\LessonResource;
use App\Modules\Lessons\Support\LessonCatalog;
use App\Modules\Lessons\Support\LessonQuestions;
use App\Modules\Play\Actions\AddSessionItems;
use App\Modules\Play\Models\PlaySession;
use Illuminate\Support\Facades\DB;

/**
 * Starts a lesson's questions as a play session (docs/API.md "Lessons" → `POST /lessons/{lesson}/start`):
 * `mode: lesson`, one item per question in the member's locale (English without a translation), in
 * question order; target = blunder cap = the question count, so it completes after the last answer
 * and never fails. A run after the member's first completion is `practice` (no points). Starting
 * the same lesson again abandons the member's unfinished run of it; the member's games and family
 * rounds are left alone.
 */
class StartLesson
{
    public function __construct(
        private readonly LessonCatalog $catalog,
        private readonly LessonQuestions $questions,
        private readonly AddSessionItems $addItems,
    ) {}

    public function handle(FamilyMember $member, int $lessonId): PlaySession
    {
        $view = $this->catalog->for($member);
        $entry = $view->lesson($lessonId) ?? throw ApiException::notFound('This video does not exist.');

        if ($entry->isLocked) {
            throw ApiException::lessonLocked(LessonResource::present($entry));
        }

        $items = $this->questions->for($entry->lesson, $view->locale);

        if ($items->isEmpty()) {
            throw ApiException::validation('lesson', 'This video has no questions yet.');
        }

        return DB::transaction(function () use ($member, $entry, $items): PlaySession {
            $previous = PlaySession::query()
                ->where('member_id', $member->id)
                ->where('mode', PlaySession::MODE_LESSON)
                ->where('lesson_id', $entry->lesson->id)
                ->whereIn('status', PlaySession::UNFINISHED_STATUSES)
                ->lockForUpdate()
                ->pluck('id');

            if ($previous->isNotEmpty()) {
                PlaySession::query()->whereIn('id', $previous->all())->update(['status' => PlaySession::STATUS_ABANDONED, 'updated_at' => now()]);
            }

            $count = $items->count();
            $session = PlaySession::query()->create([
                'family_id' => $member->family_id,
                'member_id' => $member->id,
                'category_id' => (int) $items->first()->category_id,
                'mode' => PlaySession::MODE_LESSON,
                'lesson_id' => $entry->lesson->id,
                'practice' => LessonCatalog::hasCompleted($member, $entry->lesson->id),
                'target_points' => $count,
                'blunder_cap' => $count,
                'mistakes' => 0,
                'points' => 0,
                'second_chances_used' => 0,
                'redemption_failed' => false,
                'status' => PlaySession::STATUS_ACTIVE,
                'started_at' => now(),
            ]);
            $session->setRelation('member', $member);

            $this->addItems->addContent($session, $items);

            return $session;
        });
    }
}
