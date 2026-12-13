<?php

namespace App\Modules\Family\Actions;

use App\Modules\Family\Models\Family;
use App\Modules\Family\Models\SharedDevice;
use Illuminate\Database\Eloquent\Collection;

/**
 * `GET /family/shared-devices` (admin): the family's shared devices, oldest first, with the member
 * signed in on each. Two queries for any number of devices.
 */
class ListSharedDevices
{
    public function __construct(private readonly CurrentSharedDeviceMembers $currentMembers) {}

    /**
     * @return array{devices: Collection<int, SharedDevice>, current_members: array<int, int>}
     */
    public function handle(Family $family): array
    {
        $devices = SharedDevice::query()->where('family_id', $family->id)->orderBy('id')->get();

        return [
            'devices' => $devices,
            'current_members' => $this->currentMembers->handle($devices->modelKeys()),
        ];
    }
}
