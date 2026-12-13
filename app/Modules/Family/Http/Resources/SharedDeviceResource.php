<?php

namespace App\Modules\Family\Http\Resources;

use App\Modules\Core\Support\Iso;
use App\Modules\Family\Actions\CurrentSharedDeviceMembers;
use App\Modules\Family\Models\SharedDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A shared device ("Family device"). `current_member_id`: the member signed in on it right now, or
 * null while the picker shows. Lists pass it in ({@see self::withCurrentMember()}); otherwise one
 * query looks it up. Never contains the device key.
 *
 * @property SharedDevice $resource
 */
class SharedDeviceResource extends JsonResource
{
    private bool $currentMemberKnown = false;

    private ?int $currentMemberId = null;

    public static function withCurrentMember(SharedDevice $sharedDevice, ?int $currentMemberId): self
    {
        $resource = new self($sharedDevice);
        $resource->currentMemberKnown = true;
        $resource->currentMemberId = $currentMemberId;

        return $resource;
    }

    /**
     * @return array{id: int, name: string, platform: string, created_at: string|null, created_by_member_id: int|null, last_switch_at: string|null, current_member_id: int|null}
     */
    public function toArray(Request $request): array
    {
        $device = $this->resource;

        return [
            'id' => $device->id,
            'name' => $device->name,
            'platform' => $device->platform,
            'created_at' => Iso::format($device->created_at),
            'created_by_member_id' => $device->created_by_member_id,
            'last_switch_at' => Iso::format($device->last_switch_at),
            'current_member_id' => $this->currentMemberKnown
                ? $this->currentMemberId
                : app(CurrentSharedDeviceMembers::class)->forDevice($device->id),
        ];
    }
}
