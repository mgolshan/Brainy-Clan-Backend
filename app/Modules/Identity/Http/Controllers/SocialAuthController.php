<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Core\Docs\ApiErrors;
use App\Modules\Family\Support\SharedDeviceKeys;
use App\Modules\Identity\Actions\SignInWithSocial;
use App\Modules\Identity\Http\Requests\SocialSignInRequest;
use App\Modules\Identity\Http\Resources\MeResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;

#[Group('Identity')]
class SocialAuthController
{
    /**
     * Sign in with Google, Facebook or Apple.
     *
     * Adults only. The app signs in natively with the provider and sends its token: Google → the
     * **ID token**, Facebook → the **access token**, Apple → the **identity token** (plus the raw
     * `nonce` when the app used one, and on the first authorization the name Apple returned as
     * `display_name` — Apple never puts the name in the token). The server verifies it with the provider, then
     * signs in a linked account (200), links a user with the same provider-verified email (200), or
     * creates a new user (201). A would-be new user without `birth_year`/`birth_month` gets
     * 422 `social_signup_incomplete`: ask for them and retry with the same token. Under the self sign-up
     * age (18, like register) → 422 `validation_failed`. A new account also needs `accept_terms: true`
     * (422 `validation_failed` on `accept_terms` otherwise; the acceptance is recorded). 401 `social_token_invalid` when the token
     * can't be verified. 403 `forbidden` when the matching user is under the self sign-up age.
     *
     * On a shared device send `X-Shared-Device-Key`: the user must be an active member of that
     * device's family (else 403 `forbidden`, nothing is issued or created), the token is bound to
     * the shared device like a switch and the payload has `shared_device`. An unknown or turned-off
     * key → 401 `shared_device_invalid`.
     *
     * @unauthenticated
     */
    #[ApiErrors('social_token_invalid', 'social_signup_incomplete', 'forbidden', 'shared_device_invalid')]
    #[HeaderParameter(SharedDeviceKeys::HEADER, description: 'Optional: sign in on this shared device (its device key)', required: false, type: 'string')]
    public function signIn(SocialSignInRequest $request, string $provider, SignInWithSocial $signIn, SharedDeviceKeys $keys): JsonResponse
    {
        $sharedDevice = $keys->fromRequest($request);

        $result = $signIn->handle(
            $provider,
            (string) $request->string('token'),
            $request->profile(),
            (string) $request->string('device_name'),
            (string) $request->string('platform'),
            $request->appVersion(),
            $request->filled('nonce') ? (string) $request->string('nonce') : null,
            $request->filled('authorization_code') ? (string) $request->string('authorization_code') : null,
            $request->ip(),
            $sharedDevice,
        );

        return MeResource::withToken($result['user'], $result['token'], $sharedDevice)
            ->response()
            ->setStatusCode($result['created'] ? 201 : 200);
    }
}
