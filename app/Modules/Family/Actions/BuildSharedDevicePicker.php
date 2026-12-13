<?php

namespace App\Modules\Family\Actions;

use App\Modules\Core\Support\Iso;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Family\Support\Accessibility;
use App\Modules\Family\Support\ProfilePins;
use App\Modules\Policy\Actions\EvaluateWorldUnlocks;
use App\Modules\Policy\PolicyResolver;

/**
 * `GET /shared-device`: the "Who's playing?" picker of a shared device (docs/API.md "Shared
 * devices and profile PINs"). Active members only, admins first, then by `joined_at`. Each profile
 * says how it opens (`lock`, `setup_with`, `admin_pin_unlocks`, `locked_until`) and its theme (the
 * member's unlocked theme, else the band's `ui_theme`). A fixed number of queries for any family
 * size: members + users, the current member, and at most two for theme progress.
 */
class BuildSharedDevicePicker
{
    public function __construct(
        private readonly PolicyResolver $policy,
        private readonly ProfilePins $pins,
        private readonly EvaluateWorldUnlocks $worlds,
        private readonly CurrentSharedDeviceMembers $currentMembers,
    ) {}

    /**
     * @return array{current_member_id: int|null, auto_lock_minutes: int, profiles: list<array{member_id: int, nickname: string, avatar: string|null, role: string, age_band: string, is_child: bool, theme: string, lock: string, setup_with: list<string>, admin_pin_unlocks: bool, locked_until: string|null}>}
     */
    public function handle(SharedDevice $sharedDevice): array
    {
        $family = $sharedDevice->family;

        $members = FamilyMember::query()
            ->where('family_id', $family->id)
            ->where('status', FamilyMember::STATUS_ACTIVE)
            ->with('user')
            ->orderByRaw('case when role = ? then 0 else 1 end', [FamilyMember::ROLE_ADMIN])
            ->orderBy('joined_at')
            ->orderBy('id')
            ->get();

        $members->each(fn (FamilyMember $member) => $member->setRelation('family', $family));
        $progress = $this->worlds->progressForMembers($members);

        $profiles = $members->map(function (FamilyMember $member) use ($progress): array {
            $band = $this->policy->bandForMember($member);
            $storedTheme = Accessibility::forMember($member, $band)['theme'];
            $theme = $storedTheme !== null && $this->worlds->themeUnlocked($member, $progress[$member->id] ?? null)
                ? $storedTheme
                : (string) ($band?->rule('ui_theme') ?? 'modern');

            return [
                'member_id' => $member->id,
                'nickname' => $member->nickname,
                'avatar' => $member->user->avatar,
                'role' => $member->role,
                'age_band' => $band->code ?? 'adult',
                'is_child' => $this->policy->isChildBand($band),
                'theme' => $theme,
                'lock' => $this->pins->lock($member, $band),
                'setup_with' => $this->pins->setupWith($member, $band),
                'admin_pin_unlocks' => $this->pins->adminPinUnlocks($member, $band),
                'locked_until' => Iso::format($member->pinLockedUntil()),
            ];
        })->values()->all();

        return [
            'current_member_id' => $this->currentMembers->forDevice($sharedDevice->id),
            'auto_lock_minutes' => $this->policy->sharedDeviceAutoLockMinutes(),
            'profiles' => $profiles,
        ];
    }
}
