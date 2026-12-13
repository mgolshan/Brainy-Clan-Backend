<?php

namespace App\Modules\Family\Http\Controllers;

use App\Modules\Core\Docs\ApiErrors;
use App\Modules\Family\Actions\BuildSharedDevicePicker;
use App\Modules\Family\Actions\SetUpPinOnSharedDevice;
use App\Modules\Family\Actions\SwitchSharedDeviceProfile;
use App\Modules\Family\Http\Requests\SetUpPinRequest;
use App\Modules\Family\Http\Requests\SwitchProfileRequest;
use App\Modules\Family\Http\Resources\SharedDeviceResource;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Family\Support\SharedDeviceKeys;
use App\Modules\Identity\Http\Resources\MeResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Calls a shared device makes with its device key (`X-Shared-Device-Key`, no bearer token;
 * 30/min per key and per IP): the "Who's playing?" picker, switching profiles and setting up a
 * student's PIN with a teacher's PIN (docs/API.md "Shared devices and profile PINs"). An unknown
 * or turned-off key → 401 `shared_device_invalid` (the app forgets the key).
 */
#[Group('Family')]
class SharedDevicePickerController
{
    /**
     * The "Who's playing?" picker.
     *
     * The shared device, its family, `auto_lock_minutes` and the profiles: active members, admins
     * first, then by `joined_at`. `theme`: the member's unlocked theme, else `default_ui_theme`.
     * `lock`: `open` (no PIN), `pin` (type a PIN) or `setup` (needs a PIN first; `setup_with`:
     * `["sign_in"]` for an adult, `["sign_in_code", "admin_pin"]` for a Classroom student).
     * `admin_pin_unlocks`: a family-plan child's or teen's admin-set PIN, which an adult admin's PIN
     * also opens. `locked_until`: the member's PIN lock, if any.
     *
     * @unauthenticated
     *
     * @response array{data: array{shared_device: array{id: int, name: string, platform: string, created_at: string|null, created_by_member_id: int|null, last_switch_at: string|null, current_member_id: int|null}, family: array{id: int, name: string, tier: string}, auto_lock_minutes: int, profiles: list<array{member_id: int, nickname: string, avatar: string|null, role: string, age_band: string, is_child: bool, theme: string, lock: 'open'|'pin'|'setup', setup_with: list<'sign_in'|'sign_in_code'|'admin_pin'>, admin_pin_unlocks: bool, locked_until: string|null}>}}
     */
    #[ApiErrors('shared_device_invalid')]
    #[HeaderParameter(SharedDeviceKeys::HEADER, description: 'The device key from `POST /family/shared-devices`', required: true, type: 'string')]
    public function show(Request $request, BuildSharedDevicePicker $picker): JsonResponse
    {
        $device = $this->sharedDevice($request);
        $built = $picker->handle($device);

        return new JsonResponse(['data' => [
            'shared_device' => SharedDeviceResource::withCurrentMember($device, $built['current_member_id'])->resolve($request),
            'family' => ['id' => $device->family->id, 'name' => $device->family->name, 'tier' => $device->family->tier],
            'auto_lock_minutes' => $built['auto_lock_minutes'],
            'profiles' => $built['profiles'],
        ]]);
    }

    /**
     * Switch to a profile.
     *
     * `open` profile: no PIN. `pin` profile: `pin` is the member's PIN, or — only when
     * `admin_pin_unlocks` — `unlock_member_id` (an active adult admin with a PIN) plus that admin's
     * PIN; `unlock_member_id` otherwise → 422 on `unlock_member_id`. `setup` profile → 409
     * `pin_setup_required`. Not an active member of this device's family → 404. Wrong PIN → 422
     * `pin_incorrect` (`attempts_left`); 429 `pin_locked` (`retry_after` + `Retry-After`) for the
     * member's lock (5 wrong → 5 min, then 15, then 60) or the device's (30 wrong within 1 h → 15
     * min). Success revokes every other token bound to this device (one member at a time) and
     * returns a new token for the member that expires after `shared_devices.profile_token_hours`
     * (12; then 401 and the app shows the picker). Same body as sign-in, with `shared_device`.
     *
     * @unauthenticated
     */
    #[ApiErrors('shared_device_invalid', 'not_found', 'pin_setup_required', 'pin_incorrect', 'pin_locked')]
    #[HeaderParameter(SharedDeviceKeys::HEADER, description: 'The device key from `POST /family/shared-devices`', required: true, type: 'string')]
    public function switch(SwitchProfileRequest $request, SwitchSharedDeviceProfile $switch): MeResource
    {
        $device = $this->sharedDevice($request);
        $unlockMemberId = $request->input('unlock_member_id');
        $pin = $request->input('pin');

        $result = $switch->handle(
            $device,
            $request->integer('member_id'),
            is_string($pin) ? $pin : null,
            $unlockMemberId !== null ? (int) $unlockMemberId : null,
            $this->appVersion($request),
        );

        return MeResource::withToken($result['user'], $result['token'], $device);
    }

    /**
     * Set up a student's PIN with a teacher's PIN.
     *
     * For a Classroom student without a PIN (a `setup` profile whose `setup_with` has `admin_pin`;
     * else 409 `pin_setup_unavailable`). `unlock_member_id` must be an active adult admin with a
     * PIN (422 otherwise) and `unlock_pin` that admin's PIN (422 `pin_incorrect` / 429
     * `pin_locked`, counted for the teacher). Sets the student's new `pin` (`managed_by: self`) and
     * signs them in like a switch.
     *
     * @unauthenticated
     */
    #[ApiErrors('shared_device_invalid', 'not_found', 'pin_setup_unavailable', 'pin_incorrect', 'pin_locked')]
    #[HeaderParameter(SharedDeviceKeys::HEADER, description: 'The device key from `POST /family/shared-devices`', required: true, type: 'string')]
    public function setupPin(SetUpPinRequest $request, SetUpPinOnSharedDevice $setUp): MeResource
    {
        $device = $this->sharedDevice($request);

        $result = $setUp->handle(
            $device,
            $request->integer('member_id'),
            $request->integer('unlock_member_id'),
            (string) $request->string('unlock_pin'),
            (string) $request->string('pin'),
            $this->appVersion($request),
        );

        return MeResource::withToken($result['user'], $result['token'], $device);
    }

    private function sharedDevice(Request $request): SharedDevice
    {
        /** @var SharedDevice $device */
        $device = $request->attributes->get(SharedDeviceKeys::ATTRIBUTE);

        return $device;
    }

    private function appVersion(Request $request): ?string
    {
        $version = $request->header('X-App-Version');

        return is_string($version) && $version !== '' ? substr($version, 0, 20) : null;
    }
}
