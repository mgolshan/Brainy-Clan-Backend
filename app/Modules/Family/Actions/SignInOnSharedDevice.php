<?php

namespace App\Modules\Family\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Identity\Actions\IssueDeviceToken;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use App\Modules\Policy\PolicyResolver;
use Illuminate\Support\Facades\DB;

/**
 * Issues the profile token of a shared device (docs/API.md "Shared devices and profile PINs"):
 * a picker switch, a student set up with a teacher's PIN, or a real sign-in sent with
 * `X-Shared-Device-Key`. One member at a time: every other token bound to the device is revoked
 * first. The new token expires after `shared_devices.profile_token_hours` (12), its device row is
 * named like the shared device and bound to it, and `last_switch_at` is set. The user must be an
 * active member of the device's family (403 `forbidden`, nothing issued). The shared device row
 * is locked, so two switches at once never leave two members signed in.
 */
class SignInOnSharedDevice
{
    public function __construct(
        private readonly IssueDeviceToken $issueToken,
        private readonly RevokeSharedDeviceTokens $revoke,
        private readonly PolicyResolver $policy,
    ) {}

    /**
     * @param  string  $via  `Device::VIA_SIGN_IN` (a real sign-in: the token is fresh) or `Device::VIA_SWITCH`
     * @param  string|null  $platform  the request's platform for a real sign-in; the shared device's otherwise
     * @return array{token: string, device: Device}
     */
    public function handle(SharedDevice $sharedDevice, User $user, string $via, ?string $platform = null, ?string $appVersion = null): array
    {
        return DB::transaction(function () use ($sharedDevice, $user, $via, $platform, $appVersion): array {
            /** @var SharedDevice|null $locked */
            $locked = SharedDevice::query()->whereKey($sharedDevice->id)->lockForUpdate()->first();

            if ($locked === null) {
                throw ApiException::sharedDeviceInvalid();
            }

            $isMember = FamilyMember::query()
                ->where('family_id', $locked->family_id)
                ->where('user_id', $user->id)
                ->where('status', FamilyMember::STATUS_ACTIVE)
                ->exists();

            if (! $isMember) {
                throw ApiException::forbidden('Only members of this family can sign in on this family device.');
            }

            $this->revoke->handle([$locked->id]);

            $issued = $this->issueToken->issue(
                $user,
                $locked->name,
                $platform ?? $locked->platform,
                $appVersion,
                $locked->id,
                now()->addHours($this->policy->sharedDeviceProfileTokenHours()),
                $via,
            );

            $locked->forceFill(['last_switch_at' => now()])->save();
            $sharedDevice->forceFill(['name' => $locked->name, 'last_switch_at' => $locked->last_switch_at])->syncOriginal();

            return $issued;
        });
    }
}
