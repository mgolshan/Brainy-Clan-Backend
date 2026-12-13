<?php

namespace App\Modules\Family\Actions;

use App\Modules\Family\Models\SharedDevice;

/**
 * `PATCH /family/shared-devices/{id}` (admin): rename a shared device. New profile tokens on it
 * get the new name.
 */
class RenameSharedDevice
{
    public function handle(SharedDevice $sharedDevice, string $name): SharedDevice
    {
        $sharedDevice->forceFill(['name' => $name])->save();

        return $sharedDevice;
    }
}
