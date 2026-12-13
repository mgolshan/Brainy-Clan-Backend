<?php

namespace App\Modules\Family\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Family\Support\ProfilePins;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * `POST /shared-device/setup-pin`: a Classroom student without a PIN creates one on a shared
 * device, with a teacher's PIN typed for this setup only (docs/API.md "Shared devices and profile
 * PINs"). Only for a profile whose `setup_with` has `admin_pin` (else 409
 * `pin_setup_unavailable`); `unlock_member_id` must be an active adult admin with a PIN (422), and
 * `unlock_pin` that admin's PIN (`pin_incorrect` / `pin_locked`). Sets the student's PIN
 * (`managed_by: self`) and signs them in like a switch.
 */
class SetUpPinOnSharedDevice
{
    public function __construct(
        private readonly ProfilePins $pins,
        private readonly VerifyProfilePin $verify,
        private readonly SignInOnSharedDevice $signIn,
    ) {}

    /**
     * @return array{user: User, token: string}
     */
    public function handle(SharedDevice $sharedDevice, int $memberId, int $unlockMemberId, string $unlockPin, string $pin, ?string $appVersion = null): array
    {
        $this->verify->ensureDeviceAllowed($sharedDevice);

        $member = SwitchSharedDeviceProfile::findMember($sharedDevice, $memberId) ?? throw ApiException::notFound('This profile is not in this family.');

        if (! in_array(ProfilePins::SETUP_ADMIN_PIN, $this->pins->setupWith($member), true)) {
            throw ApiException::pinSetupUnavailable();
        }

        $unlocker = SwitchSharedDeviceProfile::findMember($sharedDevice, $unlockMemberId);

        if ($unlocker === null || ! $this->pins->canUnlockOthers($unlocker)) {
            throw ApiException::validation('unlock_member_id', 'Choose a teacher with a PIN.');
        }

        $this->verify->handle($unlocker, $unlockPin, $sharedDevice, 'unlock_pin');

        $issued = DB::transaction(function () use ($sharedDevice, $member, $pin, $appVersion): array {
            /** @var FamilyMember $locked */
            $locked = FamilyMember::query()->whereKey($member->id)->lockForUpdate()->firstOrFail(['id', 'pin_hash']);

            // Set up by someone else in the meantime: the student types that PIN instead.
            if ($locked->pin_hash !== null) {
                throw ApiException::pinSetupUnavailable();
            }

            $member->forceFill([
                'pin_hash' => Hash::make($pin),
                'pin_managed_by' => FamilyMember::PIN_MANAGED_BY_SELF,
                'pin_updated_at' => now(),
                ...VerifyProfilePin::resetColumns(),
            ])->save();

            return $this->signIn->handle($sharedDevice, $member->user, Device::VIA_SWITCH, null, $appVersion);
        });

        return ['user' => $member->user, 'token' => $issued['token']];
    }
}
