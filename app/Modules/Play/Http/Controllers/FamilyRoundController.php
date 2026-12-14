<?php

namespace App\Modules\Play\Http\Controllers;

use App\Modules\Core\Docs\ApiErrors;
use App\Modules\Core\Http\CurrentMember;
use App\Modules\Play\Actions\AbandonFamilyRound;
use App\Modules\Play\Actions\FindFamilyRound;
use App\Modules\Play\Actions\StartFamilyRound;
use App\Modules\Play\Actions\SubmitFamilyRoundAnswer;
use App\Modules\Play\Http\Requests\FamilyRoundAnswerRequest;
use App\Modules\Play\Http\Requests\StartFamilyRoundRequest;
use App\Modules\Play\Http\Resources\FamilyRoundItemResource;
use App\Modules\Play\Http\Resources\FamilyRoundPayload;
use App\Modules\Play\Http\Resources\FamilyRoundResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Family round ("Pass the tablet", docs/API.md "Family round"): 2–6 players take turns on one
 * device, each answering multiple-choice questions at their own level; every player's points go
 * to their own account. Only the member who started a round sees and plays it.
 */
#[Group('Play')]
class FamilyRoundController
{
    use CurrentMember;

    /**
     * Start a family round.
     *
     * `players` in turn order (2 to `family_round.max_players`, distinct active members of my
     * family; I may or may not play). Who needs a `pin`: me → none; an open profile → none; a
     * child or teen whose PIN an admin set → none when I am an adult admin, else their PIN; a
     * self-set PIN (adults, Classroom students) → always that player's own PIN. Players are checked
     * in order and nothing is created unless every player passes: 409 `pin_setup_required`
     * (`member_id`) for a player who needs a PIN and has none, 422 `pin_incorrect` (`member_id`,
     * `attempts_left`, `errors["players.N.pin"]`), 429 `pin_locked` (`member_id`, `retry_after`;
     * the per-member lockout). Each player gets `turns_per_player` multiple-choice items at their
     * own level (`category_id` when they may play it and it has enough, else Mix): 409
     * `round_content_unavailable` (`member_id`) when there are not enough for a player. Starting
     * a round abandons my previous active round (never anyone's normal games).
     */
    #[ApiErrors('pin_setup_required', 'pin_incorrect', 'pin_locked', 'round_content_unavailable')]
    public function store(StartFamilyRoundRequest $request, StartFamilyRound $start): JsonResponse
    {
        $round = $start->handle(
            $this->currentMember($request),
            $request->players(),
            $request->turnsPerPlayer(),
            $request->categoryId(),
        );

        return (new FamilyRoundPayload($round))->response()->setStatusCode(201);
    }

    /**
     * My current family round.
     *
     * My latest `active` round with its items (to offer "Continue the family round"); `data` is
     * `null` when there is none. Rounds with no answer for 24 hours are abandoned automatically.
     *
     * @response array{data: array{round: FamilyRoundResource, items: list<FamilyRoundItemResource>}|null}
     */
    public function current(Request $request, FindFamilyRound $find): FamilyRoundPayload|JsonResponse
    {
        $round = $find->current($this->currentMember($request));

        return $round === null ? new JsonResponse(['data' => null]) : new FamilyRoundPayload($round);
    }

    /**
     * A family round with its items.
     *
     * Only the member who started it (404 for everyone else).
     *
     * @response array{data: array{round: FamilyRoundResource, items: list<FamilyRoundItemResource>}}
     */
    public function show(Request $request, int $round, FindFamilyRound $find): FamilyRoundPayload
    {
        return new FamilyRoundPayload($find->forStarter($this->currentMember($request), $round));
    }

    /**
     * Answer the current turn.
     *
     * Only the starter. `round_item_id` must be `current_turn.round_item_id` (409
     * `round_turn_mismatch`); 409 `round_not_active` when the round ended. Same `response` rules
     * as a play answer (malformed → 422, not counted). The answer is scored on that player's own
     * session: points, streak, goals and leaderboard count for them. The last answer completes
     * the round.
     *
     * @response array{data: array{is_correct: bool, correct_response: array{choice_id?: string}, explanation: string|null, points_awarded: int, round: FamilyRoundResource}}
     */
    #[ApiErrors('round_not_active', 'round_turn_mismatch')]
    public function answer(FamilyRoundAnswerRequest $request, int $round, SubmitFamilyRoundAnswer $submit): JsonResponse
    {
        /** @var array<string, mixed> $response */
        $response = (array) $request->input('response', []);
        $timeMs = $request->input('time_ms');

        $result = $submit->handle(
            $this->currentMember($request),
            $round,
            $request->integer('round_item_id'),
            $response,
            is_numeric($timeMs) ? (int) $timeMs : null,
        );

        return new JsonResponse(['data' => [
            'is_correct' => $result['is_correct'],
            'correct_response' => $result['correct_response'],
            'explanation' => $result['explanation'],
            'points_awarded' => $result['points_awarded'],
            'round' => (new FamilyRoundResource($result['round']))->resolve($request),
        ]]);
    }

    /**
     * Abandon a family round.
     *
     * Only the starter. Points already earned stay. 409 `round_not_active` when it already ended.
     */
    #[ApiErrors('round_not_active')]
    public function abandon(Request $request, int $round, AbandonFamilyRound $abandon): FamilyRoundResource
    {
        return new FamilyRoundResource($abandon->handle($this->currentMember($request), $round));
    }
}
