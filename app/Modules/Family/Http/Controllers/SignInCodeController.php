<?php

namespace App\Modules\Family\Http\Controllers;

use App\Modules\Core\Docs\ApiErrors;
use App\Modules\Core\Http\CurrentMember;
use App\Modules\Family\Actions\IssueSignInCode;
use App\Modules\Family\Actions\SignInWithCode;
use App\Modules\Family\Http\Requests\SignInWithCodeRequest;
use App\Modules\Family\Http\Resources\SignInCodeResource;
use App\Modules\Family\Support\SharedDeviceKeys;
use App\Modules\Identity\Http\Resources\MeResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Member sign-in without email: an admin issues a one-time code, the member types it on the
 * new device.
 */
#[Group('Family')]
class SignInCodeController
{
    use CurrentMember;

    /**
     * Issue a sign-in code for a member.
     *
     * One-time code for that member's new device: valid 15 minutes, single use. Issuing a new code
     * voids the member's older unused codes. Family admins only.
     */
    #[ApiErrors('forbidden')]
    public function store(Request $request, int $member, IssueSignInCode $issue): JsonResponse
    {
        $target = $this->currentMember($request)->family->members()->with('user')->findOrFail($member);
        $issued = $issue->handle($target, $this->currentUser($request));

        return (new SignInCodeResource($issued['sign_in_code'], $issued['code']))->response()->setStatusCode(201);
    }

    /**
     * Sign in with a sign-in code.
     *
     * Redeems an admin-issued code on this device and returns a device-bound token, like
     * `/auth/login`. 422 `sign_in_code_invalid` when the code is unknown, used or expired.
     * 429 `login_locked` (`retry_after` + `Retry-After`) after 5 invalid codes from this IP
     * (5 min, then 1 h, then 24 h) or 30 failed sign-ins of any kind within 1 h.
     *
     * On a shared device send `X-Shared-Device-Key` (e.g. a student's code card on a class
     * device): the member must belong to that device's family (else 403 `forbidden`, nothing is
     * issued and the code stays unused), the token is bound to the shared device like a switch and
     * the payload has `shared_device`. An unknown or turned-off key → 401 `shared_device_invalid`.
     *
     * @unauthenticated
     */
    #[ApiErrors('sign_in_code_invalid', 'login_locked', 'shared_device_invalid', 'forbidden')]
    #[HeaderParameter(SharedDeviceKeys::HEADER, description: 'Optional: sign in on this shared device (its device key)', required: false, type: 'string')]
    public function redeem(SignInWithCodeRequest $request, SignInWithCode $signIn, SharedDeviceKeys $keys): MeResource
    {
        $sharedDevice = $keys->fromRequest($request);

        $result = $signIn->handle(
            (string) $request->string('code'),
            (string) $request->string('device_name'),
            (string) $request->string('platform'),
            $request->appVersion(),
            $request->ip(),
            $sharedDevice,
        );

        return MeResource::withToken($result['user'], $result['token'], $sharedDevice);
    }
}
