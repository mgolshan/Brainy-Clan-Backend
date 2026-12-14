<?php

namespace App\Modules\Play\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A play session reached its target (or, for warm-up and family-round sessions, its last item).
 * `$isFamilyRound`: a player's session in a family round (no `family_activity` push: the family
 * was there).
 */
class SessionCompleted
{
    use Dispatchable;

    public function __construct(
        public readonly int $sessionId,
        public readonly int $familyId,
        public readonly int $memberId,
        public readonly int $points,
        public readonly bool $isFamilyRound = false,
    ) {}
}
