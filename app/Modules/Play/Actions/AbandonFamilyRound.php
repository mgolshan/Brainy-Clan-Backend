<?php

namespace App\Modules\Play\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Play\Models\FamilyRound;
use App\Modules\Play\Models\PlaySession;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ends family rounds early (docs/API.md "Family round"): the round and its players' unfinished
 * sessions become `abandoned`. Points already earned stay (the ledger is never touched). Two
 * update queries for any number of rounds and players.
 */
class AbandonFamilyRound
{
    public function __construct(private readonly FindFamilyRound $find) {}

    /**
     * `POST /family-rounds/{round}/abandon`: only the starter (404 otherwise).
     *
     * @throws ApiException 404, 409 `round_not_active`
     */
    public function handle(FamilyMember $starter, int $roundId): FamilyRound
    {
        return DB::transaction(function () use ($starter, $roundId): FamilyRound {
            $round = $this->find->forStarter($starter, $roundId, lock: true);

            if (! $round->isActive()) {
                throw ApiException::roundNotActive();
            }

            $this->abandon([$round->id]);

            return $this->markAbandoned($round);
        });
    }

    /**
     * Keeps the loaded copy in step with the two updates (no reload).
     */
    private function markAbandoned(FamilyRound $round): FamilyRound
    {
        $round->status = FamilyRound::STATUS_ABANDONED;
        $round->syncOriginalAttribute('status');

        foreach ($round->sessions as $session) {
            if (in_array($session->status, PlaySession::UNFINISHED_STATUSES, true)) {
                $session->status = PlaySession::STATUS_ABANDONED;
                $session->syncOriginalAttribute('status');
            }
        }

        return $round;
    }

    /**
     * Starting a round abandons the starter's previous active rounds (never anyone's normal games).
     */
    public function previousOf(FamilyMember $starter): void
    {
        $ids = FamilyRound::query()
            ->where('started_by_member_id', $starter->id)
            ->where('status', FamilyRound::STATUS_ACTIVE)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->abandon($ids);
    }

    /**
     * Abandons these rounds if still active (and, with `$idleBefore`, still without an answer since
     * then), and the unfinished sessions of every one of them that is no longer active.
     *
     * @param  list<int>  $roundIds
     * @return int sessions abandoned
     */
    public function abandon(array $roundIds, ?CarbonInterface $idleBefore = null): int
    {
        if ($roundIds === []) {
            return 0;
        }

        $now = now();

        FamilyRound::query()
            ->whereIn('id', $roundIds)
            ->where('status', FamilyRound::STATUS_ACTIVE)
            ->when($idleBefore !== null, fn (Builder $query) => $query->where('last_activity_at', '<', $idleBefore))
            ->update(['status' => FamilyRound::STATUS_ABANDONED, 'updated_at' => $now]);

        return PlaySession::query()
            ->whereIn('family_round_id', FamilyRound::query()->select('id')->whereIn('id', $roundIds)->where('status', '!=', FamilyRound::STATUS_ACTIVE))
            ->whereIn('status', PlaySession::UNFINISHED_STATUSES)
            ->update(['status' => PlaySession::STATUS_ABANDONED, 'updated_at' => $now]);
    }
}
