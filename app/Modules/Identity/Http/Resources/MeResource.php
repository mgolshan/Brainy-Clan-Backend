<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Family\Http\Resources\FamilyResource;
use App\Modules\Family\Http\Resources\MemberResource;
use App\Modules\Family\Http\Resources\SharedDeviceResource;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Identity\Actions\GetLegalStatus;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use App\Modules\Policy\PolicyResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * `{ user, member, family, policy, legal, shared_device }` (+ `token` for auth calls). The app
 * calls GET /me on launch.
 *
 * @property User $resource
 */
class MeResource extends JsonResource
{
    private ?string $token = null;

    private ?SharedDevice $sharedDevice = null;

    /**
     * @param  SharedDevice|null  $sharedDevice  the shared device the new token is bound to (AuthPayload `shared_device`)
     */
    public static function withToken(User $user, string $token, ?SharedDevice $sharedDevice = null): self
    {
        $resource = new self($user);
        $resource->token = $token;
        $resource->sharedDevice = $sharedDevice;

        return $resource;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->resource;
        $user->unsetRelation('activeMember');
        $member = $user->activeMembership();
        $member?->loadMissing(['family', 'user']);

        $policy = app(PolicyResolver::class)->forUser($user);
        $sharedDevice = $this->token !== null ? $this->sharedDevice : $this->currentSharedDevice($user);

        $payload = [
            'user' => (new UserResource($user))->resolve($request),
            'member' => $member !== null ? MemberResource::forViewer($member, $user)->resolve($request) : null,
            'family' => $member !== null ? (new FamilyResource($member->family))->resolve($request) : null,
            'policy' => $policy,
            /**
             * Legal status: `needs_acceptance` is true for non-child users whose accepted terms/privacy
             * versions differ from the current ones (then `POST /me/legal-acceptance`); always false for children.
             *
             * @var array{needs_acceptance: bool, terms_version: string, privacy_version: string, accepted_terms_version: string|null, accepted_privacy_version: string|null}
             */
            'legal' => app(GetLegalStatus::class)->handle($user, (bool) $policy['is_child']),
            /**
             * The shared device ("Family device") this token is bound to; null on a personal device
             * (docs/API.md "Shared devices and profile PINs").
             *
             * @var array{id: int, name: string, platform: string, created_at: string|null, created_by_member_id: int|null, last_switch_at: string|null, current_member_id: int|null}|null
             */
            'shared_device' => $sharedDevice !== null ? (new SharedDeviceResource($sharedDevice))->resolve($request) : null,
        ];

        return $this->token !== null ? ['token' => $this->token, ...$payload] : $payload;
    }

    /**
     * The shared device the request's token is bound to (`GET /me`).
     */
    private function currentSharedDevice(User $user): ?SharedDevice
    {
        $token = $user->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            return null;
        }

        $sharedDeviceId = Device::query()->where('personal_access_token_id', $token->getKey())->value('shared_device_id');

        return $sharedDeviceId !== null ? SharedDevice::query()->find($sharedDeviceId) : null;
    }
}
