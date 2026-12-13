<?php

namespace App\Modules\Family\Actions;

use App\Modules\Identity\Models\Device;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Signs profiles out of shared devices: deletes the Sanctum tokens bound to the given shared
 * devices and their device rows (and so their push tokens), optionally only one user's. Three
 * queries whatever the number of devices. Used by a switch (one member at a time), turning a
 * device off, removing a member and deleting the family.
 */
class RevokeSharedDeviceTokens
{
    /**
     * @param  list<int>  $sharedDeviceIds
     */
    public function handle(array $sharedDeviceIds, ?int $userId = null): void
    {
        if ($sharedDeviceIds === []) {
            return;
        }

        $devices = Device::query()
            ->whereIn('shared_device_id', $sharedDeviceIds)
            ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
            ->get(['id', 'personal_access_token_id']);

        if ($devices->isEmpty()) {
            return;
        }

        $tokenIds = $devices->pluck('personal_access_token_id')->filter()->values()->all();

        if ($tokenIds !== []) {
            PersonalAccessToken::query()->whereIn('id', $tokenIds)->delete();
        }

        Device::query()->whereIn('id', $devices->pluck('id')->all())->delete();
    }
}
