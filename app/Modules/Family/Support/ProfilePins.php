<?php

namespace App\Modules\Family\Support;

use App\Modules\Core\Support\Iso;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Policy\Models\AgeBand;
use App\Modules\Policy\PolicyResolver;

/**
 * Who needs a profile PIN, who manages it and how a profile opens on a shared device (docs/API.md
 * "Shared devices and profile PINs" → "Profile PINs"). The band/tier rule itself is
 * {@see PolicyResolver::profilePinSelfManaged()}. Pass the member's band when it is already
 * resolved (lists); members need `user` and `family` loaded.
 */
class ProfilePins
{
    /** No PIN: a family-plan child or teen without an admin-set PIN. */
    public const string LOCK_OPEN = 'open';

    /** Type a PIN (the member's, or an adult admin's when `admin_pin_unlocks`). */
    public const string LOCK_PIN = 'pin';

    /** The member needs a PIN first (adults, Classroom students). */
    public const string LOCK_SETUP = 'setup';

    public const string SETUP_SIGN_IN = 'sign_in';

    public const string SETUP_SIGN_IN_CODE = 'sign_in_code';

    public const string SETUP_ADMIN_PIN = 'admin_pin';

    public function __construct(private readonly PolicyResolver $policy) {}

    /**
     * Adults (every plan) and Classroom members set their own PIN and always need one on a shared
     * device (`can_change_own`).
     */
    public function selfManaged(FamilyMember $member, ?AgeBand $band = null): bool
    {
        return $this->policy->profilePinSelfManaged($band ?? $this->policy->bandForMember($member), $member->family->tier);
    }

    public function isAdult(FamilyMember $member, ?AgeBand $band = null): bool
    {
        return $this->policy->isAdultBand($band ?? $this->policy->bandForMember($member));
    }

    /**
     * A family-plan child's or teen's PIN an admin set: an adult admin's PIN unlocks it too. A
     * PIN the member set themself never does.
     */
    public function adminPinUnlocks(FamilyMember $member, ?AgeBand $band = null): bool
    {
        return $member->hasPin()
            && $member->pin_managed_by === FamilyMember::PIN_MANAGED_BY_ADMIN
            && ! $this->selfManaged($member, $band);
    }

    /**
     * @return 'open'|'pin'|'setup'
     */
    public function lock(FamilyMember $member, ?AgeBand $band = null): string
    {
        if ($member->hasPin()) {
            return self::LOCK_PIN;
        }

        return $this->selfManaged($member, $band) ? self::LOCK_SETUP : self::LOCK_OPEN;
    }

    /**
     * How a `setup` profile gets its PIN: an adult signs in for real; a Classroom student uses
     * their code card or a teacher's PIN. Empty for other profiles.
     *
     * @return list<string>
     */
    public function setupWith(FamilyMember $member, ?AgeBand $band = null): array
    {
        if ($this->lock($member, $band) !== self::LOCK_SETUP) {
            return [];
        }

        return $this->isAdult($member, $band) ? [self::SETUP_SIGN_IN] : [self::SETUP_SIGN_IN_CODE, self::SETUP_ADMIN_PIN];
    }

    /**
     * Whether this member's PIN may unlock other profiles or set up a student: an active adult
     * admin with a PIN.
     */
    public function canUnlockOthers(FamilyMember $member, ?AgeBand $band = null): bool
    {
        return $member->status === FamilyMember::STATUS_ACTIVE
            && $member->isAdmin()
            && $member->hasPin()
            && $this->isAdult($member, $band);
    }

    /**
     * Member object `pin` (only for the member themself and for admins).
     *
     * @return array{set: bool, managed_by: string|null, locked_until: string|null, can_change_own: bool}
     */
    public function summary(FamilyMember $member, ?AgeBand $band = null): array
    {
        return [
            'set' => $member->hasPin(),
            'managed_by' => $member->hasPin() ? $member->pin_managed_by : null,
            'locked_until' => Iso::format($member->pinLockedUntil()),
            'can_change_own' => $this->selfManaged($member, $band),
        ];
    }
}
