<?php

namespace App\Modules\Family\Actions;

use App\Modules\Family\Models\FamilyMember;
use App\Modules\Identity\Models\Device;
use Illuminate\Database\Query\JoinClause;

/**
 * SharedDevice `current_member_id`: the active member of the device's family whose profile token
 * on it is still valid (not expired), or null while the picker shows. One query for any number of
 * shared devices.
 */
class CurrentSharedDeviceMembers
{
    /**
     * @param  list<int>  $sharedDeviceIds
     * @return array<int, int> shared device id => member id
     */
    public function handle(array $sharedDeviceIds): array
    {
        if ($sharedDeviceIds === []) {
            return [];
        }

        $rows = Device::query()
            ->join('personal_access_tokens', 'personal_access_tokens.id', '=', 'devices.personal_access_token_id')
            ->join('shared_devices', 'shared_devices.id', '=', 'devices.shared_device_id')
            ->join('family_members', function (JoinClause $join): void {
                $join->on('family_members.user_id', '=', 'devices.user_id')
                    ->on('family_members.family_id', '=', 'shared_devices.family_id')
                    ->where('family_members.status', '=', FamilyMember::STATUS_ACTIVE);
            })
            ->whereIn('devices.shared_device_id', $sharedDeviceIds)
            ->where(fn ($query) => $query->whereNull('personal_access_tokens.expires_at')->orWhere('personal_access_tokens.expires_at', '>', now()))
            ->orderBy('devices.id')
            ->toBase()
            ->get(['devices.shared_device_id', 'family_members.id as member_id']);

        $members = [];

        foreach ($rows as $row) {
            $members[(int) $row->shared_device_id] = (int) $row->member_id;
        }

        return $members;
    }

    public function forDevice(int $sharedDeviceId): ?int
    {
        return $this->handle([$sharedDeviceId])[$sharedDeviceId] ?? null;
    }
}
