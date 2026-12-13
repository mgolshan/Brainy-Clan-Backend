<?php

namespace App\Modules\Family\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Family\Models\SignInCode;
use App\Modules\Identity\Actions\IssueDeviceToken;
use App\Modules\Identity\Lockout\LoginLockout;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * `POST /auth/code`: redeems an admin-issued sign-in code on a new device and returns a
 * device-bound token for the member's user. Unknown, used, voided or expired codes, and codes
 * of members who left the family, are all `sign_in_code_invalid`. With a shared device
 * (`X-Shared-Device-Key`) the token is bound to it (`SignInOnSharedDevice`); a member of another
 * family gets 403 `forbidden` and the code stays unused.
 */
class SignInWithCode
{
    public function __construct(
        private readonly IssueDeviceToken $issueToken,
        private readonly LoginLockout $lockout,
        private readonly SignInOnSharedDevice $sharedSignIn,
    ) {}

    /**
     * Lockout (docs/API.md Auth → "Lockout"): a locked IP gets 429 `login_locked` before the code
     * is looked up; invalid codes count towards the IP's locks, a valid one resets the code count.
     *
     * @return array{user: User, token: string}
     */
    public function handle(string $code, string $deviceName, string $platform, ?string $appVersion = null, ?string $ipAddress = null, ?SharedDevice $sharedDevice = null): array
    {
        $this->lockout->ensureCodeAllowed($ipAddress);

        try {
            $result = $this->redeem($code, $deviceName, $platform, $appVersion, $sharedDevice);
        } catch (ApiException $e) {
            if ($e->errorCode === 'sign_in_code_invalid' && ($retryAfter = $this->lockout->recordCodeFailure($ipAddress)) > 0) {
                throw ApiException::loginLocked($retryAfter);
            }

            throw $e;
        }

        $this->lockout->recordCodeSuccess($ipAddress);

        return $result;
    }

    /**
     * @return array{user: User, token: string}
     */
    private function redeem(string $code, string $deviceName, string $platform, ?string $appVersion, ?SharedDevice $sharedDevice): array
    {
        return DB::transaction(function () use ($code, $deviceName, $platform, $appVersion, $sharedDevice): array {
            /** @var SignInCode|null $signInCode */
            $signInCode = SignInCode::query()
                ->with('member.user')
                ->where('code_hash', SignInCode::hashCode($code))
                ->usable()
                ->lockForUpdate()
                ->first();

            if ($signInCode === null || $signInCode->member->status !== FamilyMember::STATUS_ACTIVE) {
                throw ApiException::signInCodeInvalid();
            }

            $user = $signInCode->member->user;
            $issued = $sharedDevice !== null
                ? $this->sharedSignIn->handle($sharedDevice, $user, Device::VIA_SIGN_IN, $platform, $appVersion)
                : $this->issueToken->issue($user, $deviceName, $platform, $appVersion);

            $signInCode->forceFill(['used_at' => now(), 'device_id' => $issued['device']->id])->save();

            return ['user' => $user, 'token' => $issued['token']];
        });
    }
}
