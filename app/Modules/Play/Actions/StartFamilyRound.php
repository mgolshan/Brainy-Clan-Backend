<?php

namespace App\Modules\Play\Actions;

use App\Modules\Content\Models\ContentItem;
use App\Modules\Content\Support\CategoryTree;
use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Actions\VerifyProfilePin;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Support\ProfilePins;
use App\Modules\Play\Models\FamilyRound;
use App\Modules\Play\Models\PlaySession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `POST /family-rounds` (docs/API.md "Family round"): checks every player in the order sent, picks
 * each player's questions and creates the round with one hidden play session per player
 * (`mode: family_round`). Nothing is created unless every player passes.
 *
 * Who may join, and with what (the shared-device picker's rules, {@see ProfilePins}):
 * - me (the starter) → nothing;
 * - an open profile (family-plan child or teen without a PIN) → nothing;
 * - a family-plan child or teen whose PIN an admin set → nothing when I am an adult admin, else
 *   that player's `pin`;
 * - anyone whose PIN is self-set (adults, Classroom students) → that player's own `pin`; nobody
 *   else's PIN stands in for it. Without a PIN yet → 409 `pin_setup_required` with `member_id`.
 *
 * PINs are checked with the per-member lockout ({@see VerifyProfilePin::handleMany()}; wrong →
 * `pin_incorrect` / `pin_locked` with `member_id`). A `pin` not sent where one is needed →
 * `pin_incorrect` too (unchanged `attempts_left`, never counted), `pin_locked` while locked. Starting a round abandons my previous active
 * round (with its sessions), never anyone's normal games. A fixed number of queries for any
 * player count.
 */
class StartFamilyRound
{
    public function __construct(
        private readonly ProfilePins $pins,
        private readonly VerifyProfilePin $verify,
        private readonly PickFamilyRoundItems $pick,
        private readonly AddSessionItems $addItems,
        private readonly AbandonFamilyRound $abandon,
        private readonly FindFamilyRound $find,
        private readonly CategoryTree $tree,
    ) {}

    /**
     * @param  list<array{member_id: int, pin: string|null}>  $players  in turn order (2 to `family_round.max_players`, distinct)
     *
     * @throws ApiException
     */
    public function handle(FamilyMember $starter, array $players, int $turns, ?int $categoryId): FamilyRound
    {
        $members = $this->members($starter, $players);
        $this->checkJoining($starter, $players, $members);

        $items = $this->pick->handle($members, $turns, $categoryId);

        $round = DB::transaction(function () use ($starter, $members, $items, $turns, $categoryId): FamilyRound {
            $this->abandon->previousOf($starter);

            $now = now();
            $round = FamilyRound::query()->create([
                'family_id' => $starter->family_id,
                'started_by_member_id' => $starter->id,
                'category_id' => $categoryId,
                'turns_per_player' => $turns,
                'status' => FamilyRound::STATUS_ACTIVE,
                'started_at' => $now,
                'last_activity_at' => $now,
            ]);

            $rows = [];

            foreach ($members->values() as $position => $member) {
                $memberItems = $items[$member->id];
                $points = array_sum(array_map(fn (ContentItem $item): int => $this->addItems->contentPoints($item), $memberItems));
                $session = (new PlaySession)->forceFill([
                    'family_id' => $starter->family_id,
                    'member_id' => $member->id,
                    // Mix has no single category: the player's first item's category.
                    'category_id' => $categoryId !== null && $this->allInCategory($memberItems, $categoryId) ? $categoryId : $memberItems[0]->category_id,
                    'mode' => PlaySession::MODE_FAMILY_ROUND,
                    'family_round_id' => $round->id,
                    'round_position' => $position,
                    // Completed after its last item, right or wrong; it never fails.
                    'target_points' => $points,
                    'blunder_cap' => count($memberItems),
                    'mistakes' => 0,
                    'points' => 0,
                    'second_chances_used' => 0,
                    'redemption_failed' => false,
                    'status' => PlaySession::STATUS_ACTIVE,
                    'started_at' => $now,
                ]);
                $session->setCreatedAt($now)->setUpdatedAt($now);
                $rows[] = $session->getAttributes();
            }

            PlaySession::query()->insert($rows);

            /** @var Collection<int, PlaySession> $sessions */
            $sessions = PlaySession::query()->where('family_round_id', $round->id)->get()->keyBy('member_id');

            $this->addItems->addContentToSessions($members->values()->map(fn (FamilyMember $member): array => [
                'session' => $sessions->get($member->id) ?? throw ApiException::notFound(),
                'items' => $items[$member->id],
            ])->all());

            return $round;
        });

        return $this->find->load($round, $starter);
    }

    /**
     * The players as active members of my family, in the order sent (with `user`; `family` is
     * mine). One query.
     *
     * @param  list<array{member_id: int, pin: string|null}>  $players
     * @return Collection<int, FamilyMember>
     */
    private function members(FamilyMember $starter, array $players): Collection
    {
        $found = FamilyMember::query()
            ->with('user')
            ->where('family_id', $starter->family_id)
            ->where('status', FamilyMember::STATUS_ACTIVE)
            ->whereIn('id', array_map(fn (array $player): int => $player['member_id'], $players))
            ->get()
            ->keyBy('id');

        $members = new Collection;

        foreach ($players as $index => $player) {
            /** @var FamilyMember|null $member */
            $member = $found->get($player['member_id']);

            if ($member === null) {
                throw ApiException::validation("players.{$index}.member_id", 'Choose an active member of your family.');
            }

            $member->setRelation('family', $starter->family);
            $members->push($member);
        }

        return $members;
    }

    /**
     * Checks the players in order: the first one that may not join answers. PINs before the
     * first failing player are checked (and counted) first, so the order holds.
     *
     * @param  list<array{member_id: int, pin: string|null}>  $players
     * @param  Collection<int, FamilyMember>  $members  same order
     *
     * @throws ApiException
     */
    private function checkJoining(FamilyMember $starter, array $players, Collection $members): void
    {
        $starterUnlocks = $starter->isAdmin() && $this->pins->isAdult($starter);
        $checks = [];
        $failure = null;

        foreach ($members->values() as $index => $member) {
            if ($member->id === $starter->id || $this->pins->lock($member) === ProfilePins::LOCK_OPEN) {
                continue;
            }

            if ($this->pins->lock($member) === ProfilePins::LOCK_SETUP) {
                $failure = ApiException::pinSetupRequired('This player needs a PIN first.')->withExtra(['member_id' => $member->id]);

                break;
            }

            if ($starterUnlocks && $this->pins->adminPinUnlocks($member)) {
                continue;
            }

            // A pin not sent (the app cannot always tell who has one) is pin_incorrect, never counted.
            $pin = $players[$index]['pin'] ?? null;
            $checks[] = ['owner' => $member, 'pin' => $pin === '' ? null : $pin, 'field' => "players.{$index}.pin"];
        }

        $this->verify->handleMany($checks);

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Whether the player got the round's category (else they play Mix).
     *
     * @param  list<ContentItem>  $items
     */
    private function allInCategory(array $items, int $categoryId): bool
    {
        $subtree = array_flip($this->tree->subtreeIds($categoryId));

        foreach ($items as $item) {
            if (! isset($subtree[(int) $item->category_id])) {
                return false;
            }
        }

        return true;
    }
}
