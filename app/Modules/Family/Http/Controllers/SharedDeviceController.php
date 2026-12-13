<?php

namespace App\Modules\Family\Http\Controllers;

use App\Modules\Core\Docs\ApiErrors;
use App\Modules\Core\Http\CurrentMember;
use App\Modules\Family\Actions\CreateSharedDevice;
use App\Modules\Family\Actions\ListSharedDevices;
use App\Modules\Family\Actions\RenameSharedDevice;
use App\Modules\Family\Actions\TurnOffSharedDevice;
use App\Modules\Family\Http\Requests\CreateSharedDeviceRequest;
use App\Modules\Family\Http\Requests\UpdateSharedDeviceRequest;
use App\Modules\Family\Http\Resources\SharedDeviceResource;
use App\Modules\Family\Models\SharedDevice;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Shared devices ("Family device", "Class device" in a Classroom): one tablet for everyone with a
 * "Who's playing?" picker (docs/API.md "Shared devices and profile PINs"). Family admins.
 */
#[Group('Family')]
class SharedDeviceController
{
    use CurrentMember;

    /**
     * Turn this device into a shared device (adult admin).
     *
     * An **adult** admin only (403 `forbidden`). The caller must have a PIN (409
     * `pin_setup_required`: create one first with `PUT /me/pin`) and confirm it with `current_pin`
     * (422 `pin_incorrect` / 429 `pin_locked`). 409 `already_shared_device` when this token is
     * already on a shared device; 403 `shared_device_limit_reached` at the tier setting
     * `shared_devices.max` (free 3, family 3, big_clan 5, classroom 40). The caller stays signed
     * in, now bound to the new shared device (its current member; the token now expires after
     * `shared_devices.profile_token_hours`). The `device_key` (`sdk_` + 64 characters) is shown
     * **once**: keep it in secure storage and send it as `X-Shared-Device-Key`.
     *
     * @status 201
     *
     * @response array{data: array{shared_device: array{id: int, name: string, platform: string, created_at: string|null, created_by_member_id: int|null, last_switch_at: string|null, current_member_id: int|null}, device_key: string}}
     */
    #[ApiErrors('forbidden', 'already_shared_device', 'shared_device_limit_reached', 'pin_setup_required', 'pin_incorrect', 'pin_locked')]
    public function store(CreateSharedDeviceRequest $request, CreateSharedDevice $create): JsonResponse
    {
        $currentPin = $request->input('current_pin');

        $created = $create->handle(
            $this->currentMember($request),
            $this->currentUser($request),
            (string) $request->string('name'),
            is_string($currentPin) ? $currentPin : null,
        );

        return new JsonResponse(['data' => [
            'shared_device' => (new SharedDeviceResource($created['shared_device']))->resolve($request),
            'device_key' => $created['device_key'],
        ]], 201);
    }

    /**
     * List the family's shared devices (admin).
     *
     * Oldest first. `current_member_id` is the member signed in on it right now (null: the picker
     * shows).
     *
     * @response array{data: list<array{id: int, name: string, platform: string, created_at: string|null, created_by_member_id: int|null, last_switch_at: string|null, current_member_id: int|null}>}
     */
    public function index(Request $request, ListSharedDevices $list): JsonResponse
    {
        $result = $list->handle($this->currentMember($request)->family);

        return new JsonResponse(['data' => $result['devices']
            ->map(fn (SharedDevice $device) => SharedDeviceResource::withCurrentMember($device, $result['current_members'][$device->id] ?? null)->resolve($request))
            ->values()
            ->all()]);
    }

    /**
     * Rename a shared device (admin).
     */
    public function update(UpdateSharedDeviceRequest $request, int $sharedDevice, RenameSharedDevice $rename): SharedDeviceResource
    {
        return new SharedDeviceResource($rename->handle($this->findInFamily($request, $sharedDevice), (string) $request->string('name')));
    }

    /**
     * Turn a shared device off (admin).
     *
     * The device key stops working (the device gets 401 `shared_device_invalid` and goes back to
     * the welcome screen) and every token bound to it is revoked, also the admin's own when called
     * from that device ("Turn off family device").
     */
    public function destroy(Request $request, int $sharedDevice, TurnOffSharedDevice $turnOff): Response
    {
        $turnOff->handle($this->findInFamily($request, $sharedDevice));

        return response()->noContent();
    }

    private function findInFamily(Request $request, int $sharedDeviceId): SharedDevice
    {
        /** @var SharedDevice $device */
        $device = SharedDevice::query()->where('family_id', $this->currentMember($request)->family_id)->findOrFail($sharedDeviceId);

        return $device;
    }
}
