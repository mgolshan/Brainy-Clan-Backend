<?php

namespace App\Modules\Family\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Support\ProfilePins;
use Illuminate\Support\Facades\Hash;

/**
 * `PUT /family/members/{member}/pin` (admin): set a family-plan child's or teen's PIN
 * (`managed_by: admin`; an adult admin's PIN then unlocks it too) and clear its lockout. Never
 * yourself or an adult (403 `forbidden`); Classroom students set their own PIN (403
 * `pin_managed_by_member`).
 */
class SetMemberPin
{
    public function __construct(private readonly ProfilePins $pins) {}

    public function handle(FamilyMember $admin, FamilyMember $target, string $pin): FamilyMember
    {
        if ($target->id === $admin->id) {
            throw ApiException::forbidden('Set your own PIN from your profile.');
        }

        if ($this->pins->isAdult($target)) {
            throw ApiException::forbidden('Adults set their own PIN.');
        }

        if ($this->pins->selfManaged($target)) {
            throw ApiException::pinManagedByMember();
        }

        $target->forceFill([
            'pin_hash' => Hash::make($pin),
            'pin_managed_by' => FamilyMember::PIN_MANAGED_BY_ADMIN,
            'pin_updated_at' => now(),
            ...VerifyProfilePin::resetColumns(),
        ])->save();

        return $target;
    }
}
