<?php

namespace App\Modules\Play\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Play\Models\FamilyRound;
use Illuminate\Database\Eloquent\Builder;

/**
 * Family rounds as their starter sees them (docs/API.md "Family round"): only the member who
 * started a round may see or play it (404 for everyone else). Loads what the Round and RoundItem
 * objects need with a fixed number of queries for any player count.
 */
class FindFamilyRound
{
    /**
     * @throws ApiException 404 when it is not a round I started
     */
    public function forStarter(FamilyMember $starter, int $roundId, bool $lock = false): FamilyRound
    {
        /** @var FamilyRound|null $round */
        $round = $this->query($starter)->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($roundId);

        if ($round === null) {
            throw ApiException::notFound('This family round was not found.');
        }

        return $this->load($round, $starter);
    }

    /**
     * My latest active round, or null.
     */
    public function current(FamilyMember $starter): ?FamilyRound
    {
        /** @var FamilyRound|null $round */
        $round = $this->query($starter)
            ->where('status', FamilyRound::STATUS_ACTIVE)
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->first();

        return $round !== null ? $this->load($round, $starter) : null;
    }

    /**
     * Players' sessions (turn order) with their member and user, and their items with the
     * content items: five queries. Every member gets the starter's family (same family).
     */
    public function load(FamilyRound $round, FamilyMember $starter): FamilyRound
    {
        $round->load(['sessions.member.user', 'sessions.items.contentItem']);
        $round->setRelation('starter', $starter);
        $round->setRelation('family', $starter->family);

        foreach ($round->sessions as $session) {
            $session->member->setRelation('family', $starter->family);
            $session->setRelation('round', $round);
        }

        return $round;
    }

    /**
     * @return Builder<FamilyRound>
     */
    private function query(FamilyMember $starter): Builder
    {
        return FamilyRound::query()->where('started_by_member_id', $starter->id);
    }
}
