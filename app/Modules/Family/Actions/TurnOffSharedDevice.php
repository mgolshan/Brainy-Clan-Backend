<?php

namespace App\Modules\Family\Actions;

use App\Modules\Family\Models\SharedDevice;
use Illuminate\Support\Facades\DB;

/**
 * `DELETE /family/shared-devices/{id}` (admin) and the admin panel's "Turn off": every token
 * bound to the device is revoked (its members are signed out there, the admin calling from the
 * device too) and the row is deleted, so the key stops working.
 */
class TurnOffSharedDevice
{
    public function __construct(private readonly RevokeSharedDeviceTokens $revoke) {}

    public function handle(SharedDevice $sharedDevice): void
    {
        DB::transaction(function () use ($sharedDevice): void {
            $this->revoke->handle([$sharedDevice->id]);
            SharedDevice::query()->whereKey($sharedDevice->id)->delete();
        });
    }
}
