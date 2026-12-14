<?php

namespace App\Modules\Play\Actions;

use App\Modules\Play\Models\FamilyRound;
use App\Modules\Play\Models\PlaySession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Scheduled (hourly): abandons unfinished sessions (`active`, `failed`, `redemption`) whose last
 * activity — the last answer's `answered_at`, else `started_at` — is older than 24 hours, so
 * resumable games don't pile up. Works in batches: one id query and one update per batch.
 *
 * Family rounds go as a whole (docs/API.md "Family round"): an active round with no answer for 24
 * hours (`last_activity_at`) is abandoned with its players' unfinished sessions; a session of a
 * round is never abandoned on its own.
 */
class AbandonIdleSessions
{
    public const int IDLE_HOURS = 24;

    private const int BATCH = 500;

    public function __construct(private readonly AbandonFamilyRound $rounds) {}

    /**
     * @return int number of abandoned sessions (family-round sessions included)
     */
    public function handle(?CarbonImmutable $now = null): int
    {
        $cutoff = ($now ?? CarbonImmutable::now())->subHours(self::IDLE_HOURS);

        return $this->idleRounds($cutoff) + $this->idleSessions($cutoff);
    }

    private function idleRounds(CarbonImmutable $cutoff): int
    {
        $abandoned = 0;

        do {
            $ids = FamilyRound::query()
                ->where('status', FamilyRound::STATUS_ACTIVE)
                ->where('last_activity_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(self::BATCH)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $abandoned += $this->rounds->abandon($ids, $cutoff);
        } while (count($ids) === self::BATCH);

        return $abandoned;
    }

    private function idleSessions(CarbonImmutable $cutoff): int
    {
        $abandoned = 0;

        do {
            $ids = $this->idleSessionsQuery($cutoff)->orderBy('id')->limit(self::BATCH)->pluck('id');

            if ($ids->isNotEmpty()) {
                // Re-check the conditions so a session answered meanwhile is left alone.
                $abandoned += $this->idleSessionsQuery($cutoff)->whereIn('id', $ids->all())->update([
                    'status' => PlaySession::STATUS_ABANDONED,
                    'updated_at' => now(),
                ]);
            }
        } while ($ids->count() === self::BATCH);

        return $abandoned;
    }

    /**
     * Last activity before the cutoff: started before it and no answer since (answers always
     * come after the start). Sessions of a family round are left to their round.
     *
     * @return Builder<PlaySession>
     */
    private function idleSessionsQuery(CarbonImmutable $cutoff): Builder
    {
        return PlaySession::query()
            ->whereNull('family_round_id')
            ->whereIn('status', PlaySession::UNFINISHED_STATUSES)
            ->where('started_at', '<', $cutoff)
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')
                ->from('session_items')
                ->whereColumn('session_items.play_session_id', 'play_sessions.id')
                ->where('session_items.answered_at', '>=', $cutoff));
    }
}
