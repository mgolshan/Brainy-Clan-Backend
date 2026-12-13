<?php

namespace App\Modules\Family\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;

/**
 * `DELETE /family/members/{member}/pin` (admin, not yourself, any plan, any member): clears the
 * PIN and its lockout, e.g. a forgotten PIN. A cleared adult or Classroom student sets a new one
 * the next time; a family-plan child's profile is open again.
 */
class ClearMemberPin
{
    public function handle(FamilyMember $admin, FamilyMember $target): FamilyMember
    {
        if ($target->id === $admin->id) {
            throw ApiException::forbidden('You can\'t clear your own PIN. Change it from your profile.');
        }

        $target->forceFill([
            'pin_hash' => null,
            'pin_managed_by' => null,
            'pin_updated_at' => now(),
            ...VerifyProfilePin::resetColumns(),
        ])->save();

        return $target;
    }
}
