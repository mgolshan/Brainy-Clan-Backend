<?php

use App\Modules\Family\Models\Family;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Identity\Actions\IssueDeviceToken;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

/**
 * Profile PINs (docs/API.md "Shared devices and profile PINs" → "Profile PINs"): who sets them,
 * the fresh-token rule of `PUT /me/pin` and the per-member PIN lockout.
 */

/**
 * A JSON call with a fresh auth guard, so every call looks its bearer token up again.
 *
 * @param  array<string, mixed>  $data
 * @param  array<string, string>  $headers
 */
function pinApi(string $method, string $uri, array $data = [], ?string $token = null, array $headers = []): TestResponse
{
    app('auth')->forgetGuards();

    if ($token !== null) {
        $headers['Authorization'] = 'Bearer '.$token;
    }

    return test()->json($method, $uri, $data, $headers);
}

/**
 * A real token for the member: from a real sign-in (fresh for 10 minutes) or from a switch.
 */
function pinToken(FamilyMember $member, string $via = Device::VIA_SIGN_IN): string
{
    return app(IssueDeviceToken::class)->issue($member->user, 'Phone', 'android', null, null, null, $via)['token'];
}

/**
 * @return array<string, string>
 */
function newPin(string $pin = '2580', ?string $currentPin = null): array
{
    return ['pin' => $pin, 'pin_confirmation' => $pin, ...($currentPin !== null ? ['current_pin' => $currentPin] : [])];
}

// ---------------------------------------------------------------------------------------------
// PUT /me/pin — who may set their own PIN
// ---------------------------------------------------------------------------------------------

it('lets an adult set their own PIN on every plan, stored hashed and never returned', function (string $tier) {
    $owner = familyOwner(['tier' => $tier]);
    $token = pinToken($owner, Device::VIA_SWITCH);

    $response = pinApi('PUT', '/api/v1/me/pin', newPin('2580'), $token)
        ->assertOk()
        ->assertJsonPath('data.id', $owner->id)
        ->assertJsonPath('data.pin', ['set' => true, 'managed_by' => 'self', 'locked_until' => null, 'can_change_own' => true]);

    $owner->refresh();
    expect($owner->pin_hash)->not->toBe('2580')
        ->and(Hash::check('2580', $owner->pin_hash))->toBeTrue()
        ->and($owner->pin_managed_by)->toBe(FamilyMember::PIN_MANAGED_BY_SELF)
        ->and($owner->pin_updated_at)->not->toBeNull()
        ->and($response->getContent())->not->toContain('2580')->not->toContain('pin_hash');
})->with(Family::TIERS);

it('refuses PUT /me/pin for a child or teen on a family plan (an admin manages their PIN)', function (string $tier, int $age) {
    $owner = familyOwner(['tier' => $tier]);
    $kid = addMember($owner->family, $age);

    pinApi('PUT', '/api/v1/me/pin', newPin(), pinToken($kid))
        ->assertForbidden()
        ->assertJsonPath('code', 'pin_managed_by_admin');

    expect($kid->refresh()->pin_hash)->toBeNull();
})->with([['free', 9], ['family', 9], ['big_clan', 15], ['family', 15]]);

it('lets a Classroom student set their own PIN', function (int $age) {
    $teacher = familyOwner(['tier' => Family::TIER_CLASSROOM]);
    $student = addMember($teacher->family, $age);

    pinApi('PUT', '/api/v1/me/pin', newPin('1357'), pinToken($student, Device::VIA_SWITCH))
        ->assertOk()
        ->assertJsonPath('data.pin.set', true)
        ->assertJsonPath('data.pin.managed_by', 'self')
        ->assertJsonPath('data.pin.can_change_own', true);
})->with([8, 14]);

it('validates the new PIN: 4-8 digits, not the same digit, not a run, confirmed', function (array $body) {
    $owner = familyOwner();

    pinApi('PUT', '/api/v1/me/pin', $body, pinToken($owner))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors('pin');

    expect($owner->refresh()->pin_hash)->toBeNull();
})->with([
    'too short' => [newPin('123')],
    'too long' => [newPin('123456789')],
    'letters' => [newPin('12a4')],
    'same digit' => [newPin('0000')],
    'run up' => [newPin('1234')],
    'run down' => [newPin('987654')],
    'not confirmed' => [['pin' => '2580', 'pin_confirmation' => '2581']],
    'missing' => [['pin_confirmation' => '2580']],
]);

it('needs a family for PUT /me/pin', function () {
    $user = User::factory()->aged(30)->create();
    $token = app(IssueDeviceToken::class)->handle($user, 'Phone', 'ios');

    pinApi('PUT', '/api/v1/me/pin', newPin(), $token)->assertStatus(409)->assertJsonPath('code', 'no_family');
});

// ---------------------------------------------------------------------------------------------
// PUT /me/pin — current_pin and the fresh-token rule
// ---------------------------------------------------------------------------------------------

it('asks for the current PIN to change an existing PIN on a token that is not fresh', function () {
    $owner = setProfilePin(familyOwner(), '2580');
    $token = pinToken($owner, Device::VIA_SWITCH);

    pinApi('PUT', '/api/v1/me/pin', newPin('1357'), $token)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors('current_pin');

    pinApi('PUT', '/api/v1/me/pin', newPin('1357', '1111'), $token)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')
        ->assertJsonPath('attempts_left', 4)
        ->assertJsonValidationErrors('current_pin');

    pinApi('PUT', '/api/v1/me/pin', newPin('1357', '2580'), $token)->assertOk();

    expect(Hash::check('1357', $owner->refresh()->pin_hash))->toBeTrue();
});

it('treats a token from a real sign-in as fresh for 10 minutes (Forgot PIN?)', function () {
    $owner = setProfilePin(familyOwner(), '2580');
    $owner->user->forceFill(['password' => Hash::make('secret-password')])->save();

    $token = pinApi('POST', '/api/v1/auth/login', ['email' => $owner->user->email, 'password' => 'secret-password', 'device_name' => 'Phone', 'platform' => 'ios'])
        ->assertOk()->json('data.token');

    $this->travel(9)->minutes();
    pinApi('PUT', '/api/v1/me/pin', newPin('1357'), $token)->assertOk();

    $this->travel(2)->minutes();
    pinApi('PUT', '/api/v1/me/pin', newPin('2468'), $token)->assertUnprocessable()->assertJsonValidationErrors('current_pin');
    pinApi('PUT', '/api/v1/me/pin', newPin('2468', '1357'), $token)->assertOk();
});

it('treats a sign-in code token as fresh but never a switch token', function () {
    $owner = familyOwner(['tier' => Family::TIER_CLASSROOM]);
    $student = setProfilePin(addMember($owner->family, 10), '2580');
    actingAsMember($owner);
    $code = $this->postJson("/api/v1/family/members/{$student->id}/sign-in-codes")->assertCreated()->json('data.code');

    $token = pinApi('POST', '/api/v1/auth/code', ['code' => $code, 'device_name' => 'Tablet', 'platform' => 'android'])->assertOk()->json('data.token');
    pinApi('PUT', '/api/v1/me/pin', newPin('1357'), $token)->assertOk();

    pinApi('PUT', '/api/v1/me/pin', newPin('2468'), pinToken($student, Device::VIA_SWITCH))
        ->assertUnprocessable()->assertJsonValidationErrors('current_pin');
});

it('lets a member without a PIN create one without current_pin on any token', function () {
    $owner = familyOwner();

    pinApi('PUT', '/api/v1/me/pin', newPin('2580'), pinToken($owner, Device::VIA_SWITCH))->assertOk();
});

// ---------------------------------------------------------------------------------------------
// PUT / DELETE /family/members/{member}/pin (admin)
// ---------------------------------------------------------------------------------------------

it('lets an admin set a family-plan child\'s or teen\'s PIN (managed by admin) and clears its lockout', function (int $age) {
    $owner = familyOwner(['tier' => Family::TIER_FAMILY]);
    $kid = addMember($owner->family, $age);
    $kid->forceFill(['pin_failed_attempts' => 3, 'pin_lock_level' => 2, 'pin_locked_until' => now()->addMinutes(10)])->save();

    pinApi('PUT', "/api/v1/family/members/{$kid->id}/pin", newPin('2580'), pinToken($owner))
        ->assertOk()
        ->assertJsonPath('data.id', $kid->id)
        ->assertJsonPath('data.pin', ['set' => true, 'managed_by' => 'admin', 'locked_until' => null, 'can_change_own' => false]);

    $kid->refresh();
    expect(Hash::check('2580', $kid->pin_hash))->toBeTrue()
        ->and($kid->pin_failed_attempts)->toBe(0)
        ->and($kid->pin_lock_level)->toBe(0)
        ->and($kid->pin_locked_until)->toBeNull();
})->with([9, 15]);

it('refuses an admin setting their own PIN, an adult\'s PIN or a Classroom student\'s PIN', function () {
    $owner = familyOwner(['tier' => Family::TIER_FAMILY]);
    $adult = addMember($owner->family, 40);
    $token = pinToken($owner);

    pinApi('PUT', "/api/v1/family/members/{$owner->id}/pin", newPin(), $token)->assertForbidden()->assertJsonPath('code', 'forbidden');
    pinApi('PUT', "/api/v1/family/members/{$adult->id}/pin", newPin(), $token)->assertForbidden()->assertJsonPath('code', 'forbidden');

    $teacher = familyOwner(['tier' => Family::TIER_CLASSROOM]);
    $student = addMember($teacher->family, 10);
    pinApi('PUT', "/api/v1/family/members/{$student->id}/pin", newPin(), pinToken($teacher))
        ->assertForbidden()
        ->assertJsonPath('code', 'pin_managed_by_member');

    expect(FamilyMember::query()->whereNotNull('pin_hash')->count())->toBe(0);
});

it('keeps member PIN endpoints for admins of the same family', function () {
    $owner = familyOwner(['tier' => Family::TIER_FAMILY]);
    $kid = addMember($owner->family, 9);
    $sibling = addMember($owner->family, 11);
    $stranger = addMember(familyOwner()->family, 9);

    pinApi('PUT', "/api/v1/family/members/{$sibling->id}/pin", newPin(), pinToken($kid))->assertForbidden()->assertJsonPath('code', 'forbidden');
    pinApi('DELETE', "/api/v1/family/members/{$sibling->id}/pin", [], pinToken($kid))->assertForbidden();
    pinApi('PUT', "/api/v1/family/members/{$stranger->id}/pin", newPin(), pinToken($owner))->assertNotFound();
    pinApi('DELETE', "/api/v1/family/members/{$stranger->id}/pin", [], pinToken($owner))->assertNotFound();
});

it('lets an admin clear any member\'s PIN and lockout on every plan, but not their own', function (string $tier, int $age) {
    $owner = familyOwner(['tier' => $tier]);
    $member = setProfilePin(addMember($owner->family, $age), '2580');
    $member->forceFill(['pin_failed_attempts' => 2, 'pin_lock_level' => 1, 'pin_locked_until' => now()->addMinutes(3)])->save();
    setProfilePin($owner, '1357');
    $token = pinToken($owner);

    pinApi('DELETE', "/api/v1/family/members/{$member->id}/pin", [], $token)
        ->assertOk()
        ->assertJsonPath('data.pin.set', false)
        ->assertJsonPath('data.pin.managed_by', null)
        ->assertJsonPath('data.pin.locked_until', null);

    $member->refresh();
    expect($member->pin_hash)->toBeNull()
        ->and($member->pin_managed_by)->toBeNull()
        ->and($member->pin_failed_attempts)->toBe(0)
        ->and($member->pin_lock_level)->toBe(0)
        ->and($member->pin_locked_until)->toBeNull();

    pinApi('DELETE', "/api/v1/family/members/{$owner->id}/pin", [], $token)->assertForbidden()->assertJsonPath('code', 'forbidden');
    expect($owner->refresh()->pin_hash)->not->toBeNull();
})->with([['free', 9], ['family', 40], ['classroom', 10]]);

it('shows the member pin state only to the member themself and to admins', function () {
    $owner = familyOwner(['tier' => Family::TIER_FAMILY]);
    $kid = setProfilePin(addMember($owner->family, 9), '2580', FamilyMember::PIN_MANAGED_BY_ADMIN);
    $sibling = addMember($owner->family, 11);

    $asAdmin = pinApi('GET', '/api/v1/family', [], pinToken($owner))->assertOk();
    $kidRow = collect($asAdmin->json('data.members'))->firstWhere('id', $kid->id);
    expect($kidRow['pin'])->toBe(['set' => true, 'managed_by' => 'admin', 'locked_until' => null, 'can_change_own' => false]);

    $asSibling = pinApi('GET', '/api/v1/family', [], pinToken($sibling))->assertOk();
    $rows = collect($asSibling->json('data.members'))->keyBy('id');
    expect($rows[$kid->id])->not->toHaveKey('pin')
        ->and($rows[$sibling->id]['pin'])->toBe(['set' => false, 'managed_by' => null, 'locked_until' => null, 'can_change_own' => false])
        ->and($asSibling->getContent())->not->toContain('pin_hash');

    pinApi('GET', '/api/v1/me', [], pinToken($owner))->assertOk()->assertJsonPath('data.member.pin.can_change_own', true);
});

// ---------------------------------------------------------------------------------------------
// PIN lockout (per PIN owner)
// ---------------------------------------------------------------------------------------------

/**
 * One `current_pin` check through `PUT /me/pin`.
 */
function checkCurrentPin(string $token, string $currentPin): TestResponse
{
    return pinApi('PUT', '/api/v1/me/pin', newPin('2468', $currentPin), $token);
}

it('locks a member after 5 wrong PINs for 5, then 15, then 60 minutes', function () {
    $owner = setProfilePin(familyOwner(), '2580');
    $token = pinToken($owner, Device::VIA_SWITCH);

    foreach ([4, 3, 2, 1] as $left) {
        checkCurrentPin($token, '1111')->assertUnprocessable()->assertJsonPath('code', 'pin_incorrect')->assertJsonPath('attempts_left', $left);
    }

    checkCurrentPin($token, '1111')->assertStatus(429)->assertJsonPath('code', 'pin_locked')
        ->assertJsonPath('retry_after', 300)->assertHeader('Retry-After', '300');

    // While locked the PIN is not checked: the right one is refused too.
    checkCurrentPin($token, '2580')->assertStatus(429)->assertJsonPath('code', 'pin_locked');
    expect($owner->refresh()->pinLockedUntil())->not->toBeNull()
        ->and(Hash::check('2580', $owner->pin_hash))->toBeTrue();

    pinApi('GET', '/api/v1/me', [], $token)->assertJsonPath('data.member.pin.locked_until', $owner->pin_locked_until->utc()->format('Y-m-d\TH:i:s\Z'));

    $this->travel(301)->seconds();

    foreach ([4, 3, 2, 1] as $left) {
        checkCurrentPin($token, '1111')->assertJsonPath('attempts_left', $left);
    }
    checkCurrentPin($token, '1111')->assertStatus(429)->assertJsonPath('retry_after', 900);

    $this->travel(901)->seconds();

    for ($i = 0; $i < 4; $i++) {
        checkCurrentPin($token, '1111')->assertUnprocessable();
    }
    checkCurrentPin($token, '1111')->assertStatus(429)->assertJsonPath('retry_after', 3600);

    $this->travel(3601)->seconds();

    for ($i = 0; $i < 4; $i++) {
        checkCurrentPin($token, '1111')->assertUnprocessable();
    }
    checkCurrentPin($token, '1111')->assertStatus(429)->assertJsonPath('retry_after', 3600);
});

it('resets the count and the escalation after a right PIN', function () {
    $owner = setProfilePin(familyOwner(), '2580');
    $token = pinToken($owner, Device::VIA_SWITCH);

    for ($i = 0; $i < 5; $i++) {
        checkCurrentPin($token, '1111');
    }
    $this->travel(301)->seconds();

    checkCurrentPin($token, '1111')->assertJsonPath('attempts_left', 4);
    checkCurrentPin($token, '2580')->assertOk();

    expect($owner->refresh()->pin_failed_attempts)->toBe(0)->and($owner->pin_lock_level)->toBe(0);

    for ($i = 0; $i < 4; $i++) {
        checkCurrentPin($token, '1111')->assertUnprocessable();
    }
    checkCurrentPin($token, '1111')->assertStatus(429)->assertJsonPath('retry_after', 300);
});

it('ends a lockout when an admin clears or sets the PIN', function () {
    $owner = familyOwner(['tier' => Family::TIER_FAMILY]);
    $kid = setProfilePin(addMember($owner->family, 9), '2580', FamilyMember::PIN_MANAGED_BY_ADMIN);
    $kid->forceFill(['pin_failed_attempts' => 0, 'pin_lock_level' => 3, 'pin_locked_until' => now()->addHour()])->save();

    pinApi('PUT', "/api/v1/family/members/{$kid->id}/pin", newPin('1357'), pinToken($owner))->assertOk();

    expect($kid->refresh()->pinLockedUntil())->toBeNull()->and($kid->pin_lock_level)->toBe(0);
});
