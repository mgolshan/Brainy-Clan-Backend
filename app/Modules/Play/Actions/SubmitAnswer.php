<?php

namespace App\Modules\Play\Actions;

use App\Modules\ChallengeTypes\ChallengeTypeRegistry;
use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Play\Events\AnswerSubmitted;
use App\Modules\Play\Events\SessionCompleted;
use App\Modules\Play\Models\MemberItemHistory;
use App\Modules\Play\Models\PlaySession;
use App\Modules\Play\Models\SecondChance;
use App\Modules\Play\Models\SessionItem;
use Illuminate\Support\Facades\DB;

/**
 * The server is the referee: checks a response with the item's challenge type plugin, awards
 * points (the item's `points` per correct regular answer), counts mistakes and moves the session through
 * active → completed / failed. Redemption items decide the redemption round instead.
 */
class SubmitAnswer
{
    public function __construct(
        private readonly ChallengeTypeRegistry $registry,
        private readonly AddSessionItems $addItems,
    ) {}

    /**
     * Loads the member's own session once (locked; 404 for another member's session) and reuses
     * the member the caller already has.
     *
     * @param  array<string, mixed>  $response
     * @return array{is_correct: bool, correct_response: array<string, mixed>, explanation: string|null, points_awarded: int, session: PlaySession}
     */
    public function handle(FamilyMember $member, int $sessionId, int $sessionItemId, array $response, ?int $timeMs): array
    {
        return DB::transaction(function () use ($member, $sessionId, $sessionItemId, $response, $timeMs): array {
            /** @var PlaySession $session */
            $session = PlaySession::query()->where('member_id', $member->id)->outsideFamilyRounds()->lockForUpdate()->findOrFail($sessionId);
            $member->loadMissing('family', 'user');
            $session->setRelation('member', $member);

            /** @var SessionItem|null $item */
            $item = SessionItem::query()->with('contentItem')->where('play_session_id', $session->id)->find($sessionItemId);

            if ($item === null) {
                throw ApiException::validation('session_item_id', 'This item does not belong to the session.');
            }

            return $this->answer($session, $item, $response, $timeMs);
        });
    }

    /**
     * Scores one item of a session the caller already loaded (and locked, inside the caller's
     * transaction): the session needs `member` (with `family` and `user`), the item its
     * `contentItem`. Also used by family rounds on the player's session.
     *
     * @param  array<string, mixed>  $response
     * @return array{is_correct: bool, correct_response: array<string, mixed>, explanation: string|null, points_awarded: int, session: PlaySession}
     */
    public function answer(PlaySession $session, SessionItem $item, array $response, ?int $timeMs): array
    {
        if ($item->isAnswered()) {
            throw ApiException::itemAlreadyAnswered();
        }

        $expectedStatus = $item->is_redemption ? PlaySession::STATUS_REDEMPTION : PlaySession::STATUS_ACTIVE;

        if ($session->status !== $expectedStatus) {
            throw ApiException::sessionNotActive();
        }

        $content = $item->playable();

        if ($content === null) {
            throw ApiException::sessionNotActive('This item is no longer available.');
        }

        $handler = $this->registry->get($content->type_key);
        $responseErrors = $handler->validateResponse($content, $response);

        if ($responseErrors !== []) {
            throw ApiException::validation((string) array_key_first($responseErrors), $responseErrors[array_key_first($responseErrors)][0]);
        }

        $isCorrect = $handler->check($content, $response);
        // A lesson run after the first completion is practice: no points (docs/API.md "Lessons").
        $points = $isCorrect && ! $item->is_redemption && ! $session->practice ? $item->points : 0;

        if ($points > 0 && $session->isLesson() && $this->lessonQuestionAlreadyScored($session, $content->lesson_position)) {
            // An earlier (abandoned) run of this lesson already earned this question's points.
            $points = 0;
        }

        $item->forceFill([
            'response' => $response,
            'is_correct' => $isCorrect,
            'points_awarded' => $points,
            'time_ms' => $timeMs,
            'answered_at' => now(),
        ])->save();

        if ($isCorrect && $item->content_item_id !== null) {
            MemberItemHistory::query()
                ->where('member_id', $session->member_id)
                ->where('content_item_id', $item->content_item_id)
                ->increment('times_correct');
        }

        $completed = $item->is_redemption
            ? $this->applyRedemptionAnswer($session, $isCorrect)
            : $this->applyRegularAnswer($session, $isCorrect, $points);

        AnswerSubmitted::dispatch($item->id, $session->id, $session->family_id, $session->member_id, $item->content_item_id !== null ? $content->category_id : ($item->category_id ?? $session->category_id), $isCorrect, $points, $item->is_redemption);

        if ($completed) {
            SessionCompleted::dispatch($session->id, $session->family_id, $session->member_id, $session->points, $session->isFamilyRound(), $session->isLesson() ? $session->lesson_id : null);
        }

        return [
            'is_correct' => $isCorrect,
            'correct_response' => $handler->correctResponse($content),
            'explanation' => $handler->explanation($content),
            'points_awarded' => $points,
            'session' => $session,
        ];
    }

    /**
     * Whether another run of this lesson by the member already earned points on the question at
     * this position (in any locale), so restarting a lesson never pays a question twice.
     */
    private function lessonQuestionAlreadyScored(PlaySession $session, ?int $lessonPosition): bool
    {
        return DB::table('session_items')
            ->join('play_sessions', 'play_sessions.id', '=', 'session_items.play_session_id')
            ->join('content_items', 'content_items.id', '=', 'session_items.content_item_id')
            ->where('play_sessions.member_id', $session->member_id)
            ->where('play_sessions.lesson_id', $session->lesson_id)
            ->where('play_sessions.id', '!=', $session->id)
            ->where('session_items.points_awarded', '>', 0)
            ->where('content_items.lesson_position', $lessonPosition)
            ->exists();
    }

    /**
     * @return bool whether the session just completed
     */
    private function applyRegularAnswer(PlaySession $session, bool $isCorrect, int $points): bool
    {
        if ($isCorrect) {
            $session->points += $points;
        } else {
            $session->mistakes++;
        }

        if ($session->completesAfterLastItem()) {
            // The warm-up game and family-round sessions end after their last item, right or wrong; they never fail.
            $finished = ! SessionItem::query()
                ->where('play_session_id', $session->id)
                ->where('is_redemption', false)
                ->whereNull('answered_at')
                ->exists();

            if ($finished || $session->points >= $session->target_points) {
                $session->status = PlaySession::STATUS_COMPLETED;
                $session->completed_at = now();
            }
        } elseif ($session->points >= $session->target_points) {
            $session->status = PlaySession::STATUS_COMPLETED;
            $session->completed_at = now();
        } elseif ($session->mistakes >= $session->blunder_cap) {
            $session->status = PlaySession::STATUS_FAILED;
        }

        $session->save();

        return $session->status === PlaySession::STATUS_COMPLETED;
    }

    /**
     * Any wrong answer fails the round (no more redemption for this session); all items right
     * counts as a second chance.
     */
    private function applyRedemptionAnswer(PlaySession $session, bool $isCorrect): bool
    {
        if (! $isCorrect) {
            $session->status = PlaySession::STATUS_FAILED;
            $session->redemption_failed = true;
            $session->save();

            return false;
        }

        $remaining = SessionItem::query()
            ->where('play_session_id', $session->id)
            ->where('is_redemption', true)
            ->whereNull('answered_at')
            ->exists();

        if (! $remaining) {
            SecondChance::query()->create([
                'play_session_id' => $session->id,
                'member_id' => $session->member_id,
                'method' => SecondChance::METHOD_REDEMPTION,
                'granted_at' => now(),
            ]);

            $session->status = PlaySession::STATUS_ACTIVE;
            $session->mistakes = 0;
            $session->second_chances_used++;
            $session->save();

            $this->addItems->topUp($session);
        }

        return false;
    }
}
