<?php

namespace App\Modules\Play\Http\Resources;

use App\Modules\Core\Support\Iso;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Play\Models\FamilyRound;
use App\Modules\Play\Models\PlaySession;
use App\Modules\Play\Models\SessionItem;
use App\Modules\Play\Support\FamilyRoundBoard;
use App\Modules\Policy\Actions\EvaluateWorldUnlocks;
use App\Modules\Policy\PolicyResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * The Round object (docs/API.md "Family round"). Needs the round loaded by FindFamilyRound; at
 * most two queries (the players' theme progress), whatever the player count.
 *
 * @property FamilyRound $resource
 */
class FamilyRoundResource extends JsonResource
{
    /**
     * @return array{id: int, status: 'active'|'completed'|'abandoned', turns_per_player: int, category_id: int|null, started_by_member_id: int, current_turn: array{member_id: int, round_item_id: int, turn: int, of: int}|null, players: list<array{member_id: int, nickname: string, avatar: string|null, theme: string, answered: int, correct: int, points: int}>, started_at: string|null, completed_at: string|null}
     */
    public function toArray(Request $request): array
    {
        $round = $this->resource;
        $board = new FamilyRoundBoard($round);
        $current = $board->current();

        /** @var 'active'|'completed'|'abandoned' $status */
        $status = $round->status;

        return [
            'id' => $round->id,
            'status' => $status,
            'turns_per_player' => $round->turns_per_player,
            /** null = Mix. */
            'category_id' => $round->category_id,
            'started_by_member_id' => $round->started_by_member_id,
            /**
             * null unless the round is `active`. `turn` is 1-based; `of` = players × `turns_per_player`.
             *
             * @var array{member_id: int, round_item_id: int, turn: int, of: int}|null
             */
            'current_turn' => $current === null ? null : [
                'member_id' => $current['session']->member_id,
                'round_item_id' => $current['item']->id,
                'turn' => $current['turn'],
                'of' => $board->turnCount(),
            ],
            /**
             * In turn order. `theme`: the player's unlocked world, else their `default_ui_theme`. `points`: earned in this round.
             *
             * @var list<array{member_id: int, nickname: string, avatar: string|null, theme: string, answered: int, correct: int, points: int}>
             */
            'players' => $this->players($board->sessions()),
            'started_at' => Iso::format($round->started_at),
            'completed_at' => Iso::format($round->completed_at),
        ];
    }

    /**
     * @param  list<PlaySession>  $sessions
     * @return list<array{member_id: int, nickname: string, avatar: string|null, theme: string, answered: int, correct: int, points: int}>
     */
    private function players(array $sessions): array
    {
        $policy = app(PolicyResolver::class);
        $worlds = app(EvaluateWorldUnlocks::class);
        $members = new Collection(array_map(fn (PlaySession $session): FamilyMember => $session->member, $sessions));
        $progress = $worlds->progressForMembers($members);

        return array_map(function (PlaySession $session) use ($policy, $worlds, $progress): array {
            $member = $session->member;
            $answered = $session->items->filter(fn (SessionItem $item): bool => $item->isAnswered());

            return [
                'member_id' => $member->id,
                'nickname' => $member->nickname,
                'avatar' => $member->user->avatar,
                'theme' => $worlds->shownTheme($member, $policy->bandForMember($member), $progress[$member->id] ?? null),
                'answered' => $answered->count(),
                'correct' => $answered->filter(fn (SessionItem $item): bool => $item->is_correct === true)->count(),
                'points' => (int) $answered->sum('points_awarded'),
            ];
        }, $sessions);
    }
}
