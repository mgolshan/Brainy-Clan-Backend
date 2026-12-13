<?php

namespace App\Modules\Family\Http\Controllers;

use App\Modules\Core\Docs\ApiErrors;
use App\Modules\Core\Http\CurrentMember;
use App\Modules\Family\Actions\ClearMemberPin;
use App\Modules\Family\Actions\SetMemberPin;
use App\Modules\Family\Actions\SetOwnPin;
use App\Modules\Family\Http\Requests\SetMemberPinRequest;
use App\Modules\Family\Http\Requests\SetOwnPinRequest;
use App\Modules\Family\Http\Resources\MemberResource;
use App\Modules\Family\Models\FamilyMember;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;

/**
 * Profile PINs for shared devices (docs/API.md "Shared devices and profile PINs" → "Profile PINs").
 */
#[Group('Family')]
class ProfilePinController
{
    use CurrentMember;

    /**
     * Set or change my PIN.
     *
     * 4–8 digits, not all the same digit and not a straight run (`1234`, `987654`): else 422 on
     * `pin`. Only for adults (any plan) and Classroom members (`pin.can_change_own`): a child or
     * teen on a family plan gets 403 `pin_managed_by_admin` (an admin sets their PIN).
     * `current_pin` is required when I already have a PIN, unless this token is fresh: issued by a
     * real sign-in (`/auth/login`, `/auth/social/*`, `/auth/code`, `/auth/join`, `/auth/register`)
     * less than 10 minutes ago, not by a switch ("Forgot PIN?": sign in again, then set a new PIN).
     * A wrong `current_pin` → 422 `pin_incorrect` (`attempts_left`) or 429 `pin_locked`
     * (`retry_after` + `Retry-After`; 5 wrong → 5 min, then 15 min, then 60 min). Sets
     * `managed_by: self` and clears the lockout.
     */
    #[ApiErrors('pin_managed_by_admin', 'pin_incorrect', 'pin_locked')]
    public function updateMine(SetOwnPinRequest $request, SetOwnPin $setPin): MemberResource
    {
        $currentPin = $request->input('current_pin');

        $member = $setPin->handle(
            $this->currentMember($request),
            $this->currentUser($request),
            (string) $request->string('pin'),
            is_string($currentPin) ? $currentPin : null,
        );

        return MemberResource::forViewer($member, $this->currentUser($request));
    }

    /**
     * Set a child's or teen's PIN (admin).
     *
     * Family plans only (free, family, big_clan): the profile then needs that PIN on a shared
     * device, and an adult admin's PIN unlocks it too (`managed_by: admin`). Clears the member's
     * PIN lockout. Never yourself or an adult (403 `forbidden`); in a Classroom students set their
     * own PIN (403 `pin_managed_by_member`).
     */
    #[ApiErrors('forbidden', 'pin_managed_by_member')]
    public function update(SetMemberPinRequest $request, int $member, SetMemberPin $setPin): MemberResource
    {
        $target = $setPin->handle($this->currentMember($request), $this->findInFamily($request, $member), (string) $request->string('pin'));

        return MemberResource::forViewer($target, $this->currentUser($request));
    }

    /**
     * Clear a member's PIN (admin).
     *
     * Any plan, any member except yourself (403 `forbidden`), e.g. a forgotten PIN. Clears the PIN
     * lockout too. A cleared adult or Classroom student sets a new PIN the next time; a family-plan
     * child's profile is open again.
     */
    #[ApiErrors('forbidden')]
    public function destroy(Request $request, int $member, ClearMemberPin $clear): MemberResource
    {
        $target = $clear->handle($this->currentMember($request), $this->findInFamily($request, $member));

        return MemberResource::forViewer($target, $this->currentUser($request));
    }

    private function findInFamily(Request $request, int $memberId): FamilyMember
    {
        return $this->currentMember($request)->family->members()->with(['user' => fn ($query) => $query->withExists('socialAccounts'), 'family'])->findOrFail($memberId);
    }
}
