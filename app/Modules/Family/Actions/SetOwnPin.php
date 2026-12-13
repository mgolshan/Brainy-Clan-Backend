<?php

namespace App\Modules\Family\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Support\ProfilePins;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * `PUT /me/pin`: set or change my profile PIN (`managed_by: self`). Only adults and Classroom
 * members (`can_change_own`), else 403 `pin_managed_by_admin`. When I already have a PIN,
 * `current_pin` is checked (PIN lockout) unless this token is fresh: issued by a real sign-in less
 * than 10 minutes ago, not by a switch — the "Forgot PIN?" path. A new PIN clears the lockout.
 */
class SetOwnPin
{
    public function __construct(
        private readonly ProfilePins $pins,
        private readonly VerifyProfilePin $verify,
    ) {}

    public function handle(FamilyMember $member, User $user, string $pin, ?string $currentPin): FamilyMember
    {
        if (! $this->pins->selfManaged($member)) {
            throw ApiException::pinManagedByAdmin();
        }

        if ($member->hasPin() && ! $this->isFresh($user)) {
            if ($currentPin === null || $currentPin === '') {
                throw ApiException::validation('current_pin', 'Enter your current PIN.');
            }

            $this->verify->handle($member, $currentPin, null, 'current_pin');
        }

        $member->forceFill([
            'pin_hash' => Hash::make($pin),
            'pin_managed_by' => FamilyMember::PIN_MANAGED_BY_SELF,
            'pin_updated_at' => now(),
            ...VerifyProfilePin::resetColumns(),
        ])->save();

        return $member;
    }

    /**
     * The request's token came from a real sign-in less than `Device::FRESH_MINUTES` ago.
     */
    private function isFresh(User $user): bool
    {
        $token = $user->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || $token->created_at === null
            || $token->created_at->lte(now()->subMinutes(Device::FRESH_MINUTES))) {
            return false;
        }

        return Device::query()
            ->where('personal_access_token_id', $token->getKey())
            ->where('signed_in_via', Device::VIA_SIGN_IN)
            ->exists();
    }
}
