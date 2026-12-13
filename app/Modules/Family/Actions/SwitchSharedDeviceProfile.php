<?php

namespace App\Modules\Family\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Family\Support\ProfilePins;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;

/**
 * `POST /shared-device/switch`: sign the picked profile in on a shared device (docs/API.md "Shared
 * devices and profile PINs"). While the device's switching is locked → 429 `pin_locked`. Not an
 * active member of the device's family → 404. `setup` profile → 409 `pin_setup_required`. An
 * `open` profile needs no PIN; a `pin` profile needs the member's PIN, or — only when
 * `admin_pin_unlocks` — `unlock_member_id` (an active adult admin with a PIN) and that admin's
 * PIN (422 on `unlock_member_id` otherwise). Wrong PINs count for the PIN owner and the device.
 */
class SwitchSharedDeviceProfile
{
    public function __construct(
        private readonly ProfilePins $pins,
        private readonly VerifyProfilePin $verify,
        private readonly SignInOnSharedDevice $signIn,
    ) {}

    /**
     * @return array{user: User, token: string}
     */
    public function handle(SharedDevice $sharedDevice, int $memberId, ?string $pin, ?int $unlockMemberId, ?string $appVersion = null): array
    {
        $this->verify->ensureDeviceAllowed($sharedDevice);

        $member = self::findMember($sharedDevice, $memberId) ?? throw ApiException::notFound('This profile is not in this family.');
        $lock = $this->pins->lock($member);

        if ($lock === ProfilePins::LOCK_SETUP) {
            throw ApiException::pinSetupRequired('This profile needs a PIN first.');
        }

        if ($unlockMemberId !== null && ! $this->pins->adminPinUnlocks($member)) {
            throw ApiException::validation('unlock_member_id', 'Only this member\'s own PIN opens this profile.');
        }

        if ($lock === ProfilePins::LOCK_PIN) {
            $owner = $member;

            if ($unlockMemberId !== null) {
                $unlocker = self::findMember($sharedDevice, $unlockMemberId);

                if ($unlocker === null || ! $this->pins->canUnlockOthers($unlocker)) {
                    throw ApiException::validation('unlock_member_id', 'Choose an adult family admin with a PIN.');
                }

                $owner = $unlocker;
            }

            if ($pin === null || $pin === '') {
                throw ApiException::validation('pin', 'Enter the PIN.');
            }

            $this->verify->handle($owner, $pin, $sharedDevice);
        }

        $issued = $this->signIn->handle($sharedDevice, $member->user, Device::VIA_SWITCH, null, $appVersion);

        return ['user' => $member->user, 'token' => $issued['token']];
    }

    /**
     * An active member of the device's family (with `user` and `family`), or null.
     */
    public static function findMember(SharedDevice $sharedDevice, int $memberId): ?FamilyMember
    {
        /** @var FamilyMember|null $member */
        $member = FamilyMember::query()
            ->with('user')
            ->where('family_id', $sharedDevice->family_id)
            ->where('status', FamilyMember::STATUS_ACTIVE)
            ->find($memberId);

        $member?->setRelation('family', $sharedDevice->family);

        return $member;
    }
}
