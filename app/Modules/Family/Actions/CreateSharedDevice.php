<?php

namespace App\Modules\Family\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\Family;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Family\Support\ProfilePins;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use App\Modules\Policy\PolicyResolver;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * `POST /family/shared-devices`: an adult admin turns the device they are signed in on into a
 * shared device. Checks, in order: adult admin (403 `forbidden`), this token not on a shared
 * device yet (409 `already_shared_device`), the tier limit `shared_devices.max` (403
 * `shared_device_limit_reached`), the caller has a PIN (409 `pin_setup_required`) and confirms it
 * (`pin_incorrect` / `pin_locked`). The caller's token stays signed in, now bound to the new device
 * (the caller is its current member) with the profile token expiry. The device key is returned
 * once; only its SHA-256 is kept.
 */
class CreateSharedDevice
{
    public function __construct(
        private readonly ProfilePins $pins,
        private readonly VerifyProfilePin $verify,
        private readonly PolicyResolver $policy,
    ) {}

    /**
     * @return array{shared_device: SharedDevice, device_key: string}
     */
    public function handle(FamilyMember $admin, User $user, string $name, ?string $currentPin): array
    {
        if (! $admin->isAdmin() || ! $this->pins->isAdult($admin)) {
            throw ApiException::forbidden('Only an adult family admin can turn on a family device.');
        }

        $device = $this->currentDevice($user);

        if ($device->shared_device_id !== null) {
            throw ApiException::alreadySharedDevice();
        }

        $this->ensureBelowLimit($admin->family);

        if (! $admin->hasPin()) {
            throw ApiException::pinSetupRequired('Create your PIN first.');
        }

        if ($currentPin === null || $currentPin === '') {
            throw ApiException::validation('current_pin', 'Enter your PIN.');
        }

        $this->verify->handle($admin, $currentPin, null, 'current_pin');

        return DB::transaction(function () use ($admin, $device, $name): array {
            // Serializes creations per family, so the limit can't be passed by two requests at once.
            Family::query()->whereKey($admin->family_id)->lockForUpdate()->first(['id']);
            $this->ensureBelowLimit($admin->family);

            /** @var Device|null $lockedDevice */
            $lockedDevice = Device::query()->whereKey($device->id)->lockForUpdate()->first();

            if ($lockedDevice === null || $lockedDevice->shared_device_id !== null) {
                throw ApiException::alreadySharedDevice();
            }

            $key = SharedDevice::generateKey();
            $sharedDevice = SharedDevice::query()->create([
                'family_id' => $admin->family_id,
                'name' => $name,
                'platform' => $lockedDevice->platform,
                'key_hash' => SharedDevice::hashKey($key),
                'created_by_member_id' => $admin->id,
                'last_switch_at' => now(),
            ]);

            $lockedDevice->forceFill(['shared_device_id' => $sharedDevice->id])->save();
            PersonalAccessToken::query()->whereKey($lockedDevice->personal_access_token_id)
                ->update(['expires_at' => now()->addHours($this->policy->sharedDeviceProfileTokenHours())]);

            $sharedDevice->setRelation('family', $admin->family);

            return ['shared_device' => $sharedDevice, 'device_key' => $key];
        });
    }

    /**
     * The device row of the request's token (every app token has one).
     */
    private function currentDevice(User $user): Device
    {
        $token = $user->currentAccessToken();
        $device = $token instanceof PersonalAccessToken
            ? Device::query()->where('personal_access_token_id', $token->getKey())->first()
            : null;

        if ($device === null) {
            throw ApiException::forbidden('Sign in on this device first.');
        }

        return $device;
    }

    private function ensureBelowLimit(Family $family): void
    {
        $count = SharedDevice::query()->where('family_id', $family->id)->count();

        if ($count >= $this->policy->maxSharedDevicesFor($family->tier)) {
            throw ApiException::sharedDeviceLimitReached();
        }
    }
}
