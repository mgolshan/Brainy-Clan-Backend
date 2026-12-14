<?php

namespace App\Modules\Play\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Play\Models\FamilyRound;
use App\Modules\Play\Support\FamilyRoundBoard;
use Illuminate\Support\Facades\DB;

/**
 * `POST /family-rounds/{round}/answers` (docs/API.md "Family round"): only the starter (404
 * otherwise). The round must be active (409 `round_not_active`) and the item the current turn (409
 * `round_turn_mismatch`; an id that is not an item of the round → 422 on `round_item_id`). The
 * answer is scored by the normal answer logic ({@see SubmitAnswer::answer()}) on the player's
 * session, so the points land in that player's ledger and count for their streak, goals,
 * leaderboard, stats, item history and worlds. A malformed `response` → 422, nothing counted.
 * The last turn completes the round; each player's session completes after its last item (never
 * `failed`). The round row is locked, so answers are taken one at a time. A fixed number of
 * queries for any player count.
 */
class SubmitFamilyRoundAnswer
{
    public function __construct(
        private readonly FindFamilyRound $find,
        private readonly SubmitAnswer $submit,
    ) {}

    /**
     * @param  array<string, mixed>  $response
     * @return array{is_correct: bool, correct_response: array<string, mixed>, explanation: string|null, points_awarded: int, round: FamilyRound}
     *
     * @throws ApiException
     */
    public function handle(FamilyMember $starter, int $roundId, int $roundItemId, array $response, ?int $timeMs): array
    {
        return DB::transaction(function () use ($starter, $roundId, $roundItemId, $response, $timeMs): array {
            $round = $this->find->forStarter($starter, $roundId, lock: true);

            if (! $round->isActive()) {
                throw ApiException::roundNotActive();
            }

            $board = new FamilyRoundBoard($round);
            $turn = $board->find($roundItemId);

            if ($turn === null) {
                throw ApiException::validation('round_item_id', 'This question is not part of the family round.');
            }

            $current = $board->current();

            if ($current === null || $current['item']->id !== $roundItemId) {
                throw ApiException::roundTurnMismatch();
            }

            $result = $this->submit->answer($turn['session'], $turn['item'], $response, $timeMs);

            $now = now();
            $round->last_activity_at = $now;

            if ($board->allAnswered()) {
                $round->status = FamilyRound::STATUS_COMPLETED;
                $round->completed_at = $now;
            }

            $round->save();

            return [
                'is_correct' => $result['is_correct'],
                'correct_response' => $result['correct_response'],
                'explanation' => $result['explanation'],
                'points_awarded' => $result['points_awarded'],
                'round' => $round,
            ];
        });
    }
}
