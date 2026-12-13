<?php

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Core\Support\SentryScrubber;
use App\Modules\Family\Actions\SignInOnSharedDevice;
use App\Modules\Family\Actions\VerifyProfilePin;
use App\Modules\Family\Models\Family;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Identity\Actions\ExportUserData;
use App\Modules\Identity\Actions\IssueDeviceToken;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\SocialAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Social\SocialIdentity;
use App\Modules\Identity\Social\SocialTokenVerifier;
use App\Modules\Identity\Social\SocialTokenVerifiers;
use App\Modules\Policy\Models\Setting;
use App\Modules\Policy\PolicyResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Shared devices (docs/API.md "Shared devices and profile PINs"): turning a device on and off,
 * the "Who's playing?" picker, switching, teacher-PIN setup, real sign-in with the device key,
 * one member at a time, 12 h profile tokens, removal/deletion/export, and constant queries.
 */

/**
 * A JSON call with a fresh auth guard; `$token` as bearer, `$key` as `X-Shared-Device-Key`.
 *
 * @param  array<string, mixed>  $data
 */
function sdApi(string $method, string $uri, array $data = [], ?string $token = null, ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();
    $headers = [];

    if ($token !== null) {
        $headers['Authorization'] = 'Bearer '.$token;
    }

    if ($key !== null) {
        $headers['X-Shared-Device-Key'] = $key;
    }

    return test()->json($method, $uri, $data, $headers);
}

function sdToken(FamilyMember $member, string $platform = 'android'): string
{
    return app(IssueDeviceToken::class)->handle($member->user, 'Mom\'s tablet', $platform);
}

/**
 * Sign the member in on the shared device through an open-profile switch-like path (no PIN check).
 */
function sdSignedIn(SharedDevice $device, FamilyMember $member): string
{
    return app(SignInOnSharedDevice::class)->handle($device, $member->user, Device::VIA_SWITCH)['token'];
}

function sdTokenWorks(string $token): bool
{
    return sdApi('GET', '/api/v1/me', [], $token)->status() === 200;
}

/**
 * Turn a token's device into a shared device through the API; returns the response.
 */
function sdCreate(string $token, string $name = 'Living room tablet', ?string $pin = '2580'): TestResponse
{
    return sdApi('POST', '/api/v1/family/shared-devices', ['name' => $name, 'current_pin' => $pin], $token);
}

// ---------------------------------------------------------------------------------------------
// POST /family/shared-devices
// ---------------------------------------------------------------------------------------------

it('turns the adult admin\'s device into a shared device and returns the key once', function () {
    $owner = setProfilePin(familyOwner(), '2580');
    $token = sdToken($owner, 'ios');

    $response = sdCreate($token)->assertCreated()
        ->assertJsonPath('data.shared_device.name', 'Living room tablet')
        ->assertJsonPath('data.shared_device.platform', 'ios')
        ->assertJsonPath('data.shared_device.created_by_member_id', $owner->id)
        ->assertJsonPath('data.shared_device.current_member_id', $owner->id);

    $key = $response->json('data.device_key');
    expect($key)->toMatch('/^sdk_[A-Za-z0-9]{64}$/');

    $device = SharedDevice::query()->sole();
    expect($device->key_hash)->toBe(hash('sha256', $key))
        ->and($device->last_switch_at)->not->toBeNull()
        ->and($device->toArray())->not->toHaveKey('key_hash');

    $row = Device::query()->sole();
    $pat = PersonalAccessToken::query()->findOrFail($row->personal_access_token_id);
    expect($row->shared_device_id)->toBe($device->id)
        ->and($pat->expires_at->diffInMinutes(now()->addHours(12), true))->toBeLessThan(2);

    // The caller stays signed in and GET /me says which shared device it is.
    sdApi('GET', '/api/v1/me', [], $token)->assertOk()
        ->assertJsonPath('data.shared_device.id', $device->id)
        ->assertJsonPath('data.shared_device.current_member_id', $owner->id)
        ->assertJsonPath('data.policy.shared_devices', ['auto_lock_minutes' => 5, 'max' => 3]);

    // Only once: the list never has it.
    expect(sdApi('GET', '/api/v1/family/shared-devices', [], $token)->getContent())->not->toContain($key)->not->toContain('key_hash');
});

it('refuses non-admins and admins who are not adults', function () {
    $owner = familyOwner(['tier' => Family::TIER_FAMILY]);
    $teen = setProfilePin(addMember($owner->family, 16), '2580');
    $adultMember = setProfilePin(addMember($owner->family, 35), '2580');

    sdCreate(sdToken($adultMember))->assertForbidden()->assertJsonPath('code', 'forbidden');

    $teen->forceFill(['role' => FamilyMember::ROLE_ADMIN])->save();
    sdCreate(sdToken($teen))->assertForbidden()->assertJsonPath('code', 'forbidden');

    expect(SharedDevice::query()->count())->toBe(0);
});

it('needs the caller\'s PIN, set and confirmed', function () {
    $owner = familyOwner();
    $token = sdToken($owner);

    sdCreate($token)->assertStatus(409)->assertJsonPath('code', 'pin_setup_required');

    setProfilePin($owner, '2580');
    sdCreate($token, pin: null)->assertUnprocessable()->assertJsonValidationErrors('current_pin');
    sdCreate($token, pin: '1111')->assertUnprocessable()->assertJsonPath('code', 'pin_incorrect')->assertJsonPath('attempts_left', 4);
    sdCreate($token, name: str_repeat('x', 41))->assertUnprocessable()->assertJsonValidationErrors('name');

    expect(SharedDevice::query()->count())->toBe(0);
    sdCreate($token)->assertCreated();
});

it('answers already_shared_device for a token already on a shared device', function () {
    $owner = setProfilePin(familyOwner(), '2580');
    $token = sdToken($owner);

    sdCreate($token)->assertCreated();
    sdCreate($token)->assertStatus(409)->assertJsonPath('code', 'already_shared_device');

    expect(SharedDevice::query()->count())->toBe(1);
});

it('applies the tier limit shared_devices.max', function (string $tier, int $max) {
    $owner = setProfilePin(familyOwner(['tier' => $tier]), '2580');

    for ($i = 0; $i < $max; $i++) {
        sharedDeviceFor($owner->family);
    }

    sdCreate(sdToken($owner))->assertForbidden()->assertJsonPath('code', 'shared_device_limit_reached');

    SharedDevice::query()->latest('id')->firstOrFail()->delete();
    sdCreate(sdToken($owner))->assertCreated();
})->with([['free', 3], ['family', 3], ['big_clan', 5], ['classroom', 40]]);

// ---------------------------------------------------------------------------------------------
// GET / PATCH / DELETE /family/shared-devices
// ---------------------------------------------------------------------------------------------

it('lists the family\'s shared devices oldest first with the current member (admins only)', function () {
    $owner = familyOwner(['tier' => Family::TIER_BIG_CLAN]);
    $kid = addMember($owner->family, 9);
    [$first] = sharedDeviceFor($owner->family, ['name' => 'Kitchen']);
    [$second] = sharedDeviceFor($owner->family, ['name' => 'Bedroom']);
    sharedDeviceFor(familyOwner()->family, ['name' => 'Elsewhere']);
    sdSignedIn($second, $kid);

    $response = sdApi('GET', '/api/v1/family/shared-devices', [], sdToken($owner))->assertOk();
    expect($response->json('data.*.name'))->toBe(['Kitchen', 'Bedroom'])
        ->and($response->json('data.0.current_member_id'))->toBeNull()
        ->and($response->json('data.1.current_member_id'))->toBe($kid->id)
        ->and(array_keys($response->json('data.0')))->toBe(['id', 'name', 'platform', 'created_at', 'created_by_member_id', 'last_switch_at', 'current_member_id']);

    sdApi('GET', '/api/v1/family/shared-devices', [], sdToken($kid))->assertForbidden();

    // An expired profile token is not "signed in".
    $this->travel(13)->hours();
    expect(sdApi('GET', '/api/v1/family/shared-devices', [], sdToken($owner))->json('data.1.current_member_id'))->toBeNull();
});

it('renames a shared device of the family only', function () {
    $owner = familyOwner();
    [$device] = sharedDeviceFor($owner->family);
    [$other] = sharedDeviceFor(familyOwner()->family);
    $token = sdToken($owner);

    sdApi('PATCH', "/api/v1/family/shared-devices/{$device->id}", ['name' => 'Playroom'], $token)->assertOk()->assertJsonPath('data.name', 'Playroom');
    sdApi('PATCH', "/api/v1/family/shared-devices/{$device->id}", ['name' => ''], $token)->assertUnprocessable();
    sdApi('PATCH', "/api/v1/family/shared-devices/{$other->id}", ['name' => 'Mine'], $token)->assertNotFound();
    sdApi('DELETE', "/api/v1/family/shared-devices/{$other->id}", [], $token)->assertNotFound();

    expect($device->refresh()->name)->toBe('Playroom')->and($other->refresh()->name)->not->toBe('Mine');
});

it('turns a shared device off: the key stops working and every bound token is revoked', function () {
    $owner = setProfilePin(familyOwner(), '2580');
    $kid = addMember($owner->family, 9);
    $adminToken = sdToken($owner);
    $key = sdCreate($adminToken)->assertCreated()->json('data.device_key');
    $device = SharedDevice::query()->sole();
    $personal = sdToken($kid);

    sdApi('DELETE', "/api/v1/family/shared-devices/{$device->id}", [], $adminToken)->assertNoContent();

    expect(SharedDevice::query()->count())->toBe(0)
        ->and(sdTokenWorks($adminToken))->toBeFalse()
        ->and(sdTokenWorks($personal))->toBeTrue()
        ->and(Device::query()->whereNotNull('shared_device_id')->count())->toBe(0);

    sdApi('GET', '/api/v1/shared-device', [], null, $key)->assertUnauthorized()->assertJsonPath('code', 'shared_device_invalid');
});

// ---------------------------------------------------------------------------------------------
// Device key
// ---------------------------------------------------------------------------------------------

it('answers shared_device_invalid for a missing, malformed or unknown key', function (?string $key) {
    sdApi('GET', '/api/v1/shared-device', [], null, $key)->assertUnauthorized()->assertJsonPath('code', 'shared_device_invalid');
    sdApi('POST', '/api/v1/shared-device/switch', [], null, $key)->assertUnauthorized()->assertJsonPath('code', 'shared_device_invalid');
    sdApi('POST', '/api/v1/shared-device/setup-pin', [], null, $key)->assertUnauthorized()->assertJsonPath('code', 'shared_device_invalid');
})->with([null, 'sdk_short', 'abc', 'sdk_'.str_repeat('a', 64)]);

it('throttles device key calls to 30 per minute', function () {
    [, $key] = sharedDeviceFor(familyOwner()->family);

    for ($i = 0; $i < 30; $i++) {
        sdApi('GET', '/api/v1/shared-device', [], null, $key)->assertOk();
    }

    sdApi('GET', '/api/v1/shared-device', [], null, $key)->assertStatus(429)->assertJsonPath('code', 'rate_limited');
});

// ---------------------------------------------------------------------------------------------
// GET /shared-device (picker)
// ---------------------------------------------------------------------------------------------

it('builds the picker: admins first, then by joined_at, with lock, setup and theme', function () {
    $owner = familyOwner(['tier' => Family::TIER_FAMILY, 'name' => 'The Golshans']);
    setProfilePin($owner, '2580');
    $kidOpen = addMember($owner->family, 9);
    $kidOpen->forceFill(['joined_at' => now()->subDays(3)])->save();
    $teenAdminPin = setProfilePin(addMember($owner->family, 15), '2580', FamilyMember::PIN_MANAGED_BY_ADMIN);
    $teenAdminPin->forceFill(['joined_at' => now()->subDays(2), 'accessibility' => ['theme' => 'dino']])->save();
    $kidSelfPin = setProfilePin(addMember($owner->family, 10), '2580', FamilyMember::PIN_MANAGED_BY_SELF);
    $kidSelfPin->forceFill(['joined_at' => now()->subDay()])->save();
    $adultNoPin = addMember($owner->family, 40);
    $coAdmin = addMember($owner->family, 38, FamilyMember::ROLE_ADMIN);
    $coAdmin->forceFill(['joined_at' => now()->subYear(), 'pin_locked_until' => now()->addMinutes(5)])->save();
    $removed = addMember($owner->family, 12);
    $removed->forceFill(['status' => FamilyMember::STATUS_REMOVED])->save();
    [$device, $key] = sharedDeviceFor($owner->family);

    $response = sdApi('GET', '/api/v1/shared-device', [], null, $key)->assertOk()
        ->assertJsonPath('data.shared_device.id', $device->id)
        ->assertJsonPath('data.shared_device.current_member_id', null)
        ->assertJsonPath('data.family', ['id' => $owner->family_id, 'name' => 'The Golshans', 'tier' => 'family'])
        ->assertJsonPath('data.auto_lock_minutes', 5);

    $profiles = collect($response->json('data.profiles'))->keyBy('member_id');
    expect($response->json('data.profiles.*.member_id'))->toBe([$coAdmin->id, $owner->id, $kidOpen->id, $teenAdminPin->id, $kidSelfPin->id, $adultNoPin->id])
        ->and($profiles)->not->toHaveKey($removed->id)
        ->and($profiles[$owner->id])->toMatchArray(['role' => 'admin', 'age_band' => 'adult', 'is_child' => false, 'lock' => 'pin', 'setup_with' => [], 'admin_pin_unlocks' => false, 'theme' => 'modern'])
        ->and($profiles[$coAdmin->id])->toMatchArray(['lock' => 'setup', 'setup_with' => ['sign_in']])
        ->and($profiles[$coAdmin->id]['locked_until'])->not->toBeNull()
        ->and($profiles[$kidOpen->id])->toMatchArray(['lock' => 'open', 'setup_with' => [], 'admin_pin_unlocks' => false, 'is_child' => true, 'theme' => 'playful', 'locked_until' => null])
        ->and($profiles[$teenAdminPin->id])->toMatchArray(['lock' => 'pin', 'admin_pin_unlocks' => true, 'age_band' => 'teen', 'theme' => 'dino'])
        ->and($profiles[$kidSelfPin->id])->toMatchArray(['lock' => 'pin', 'admin_pin_unlocks' => false])
        ->and($profiles[$adultNoPin->id])->toMatchArray(['lock' => 'setup', 'setup_with' => ['sign_in']])
        ->and(array_keys($profiles[$owner->id]))->toBe(['member_id', 'nickname', 'avatar', 'role', 'age_band', 'is_child', 'theme', 'lock', 'setup_with', 'admin_pin_unlocks', 'locked_until'])
        ->and($response->getContent())->not->toContain('pin_hash');
});

it('falls back to the band theme when the stored theme world is locked again', function () {
    $owner = familyOwner(['tier' => Family::TIER_FREE]);
    $kid = addMember($owner->family, 9);
    $kid->forceFill(['accessibility' => ['theme' => 'space']])->save();
    [, $key] = sharedDeviceFor($owner->family);

    $theme = collect(sdApi('GET', '/api/v1/shared-device', [], null, $key)->json('data.profiles'))->firstWhere('member_id', $kid->id)['theme'];

    expect($theme)->toBe('playful');
});

it('shows Classroom students without a PIN as setup with a code card or a teacher\'s PIN', function () {
    $teacher = setProfilePin(familyOwner(['tier' => Family::TIER_CLASSROOM]), '2580');
    $student = addMember($teacher->family, 10);
    $withPin = setProfilePin(addMember($teacher->family, 11), '1357');
    [, $key] = sharedDeviceFor($teacher->family);

    $profiles = collect(sdApi('GET', '/api/v1/shared-device', [], null, $key)->assertOk()->json('data.profiles'))->keyBy('member_id');

    expect($profiles[$student->id])->toMatchArray(['lock' => 'setup', 'setup_with' => ['sign_in_code', 'admin_pin'], 'admin_pin_unlocks' => false])
        ->and($profiles[$withPin->id])->toMatchArray(['lock' => 'pin', 'admin_pin_unlocks' => false]);
});

it('keeps the picker and the shared devices list at a constant number of queries', function () {
    $count = function (int $members, int $devices): array {
        $owner = familyOwner(['tier' => Family::TIER_CLASSROOM]);
        setProfilePin($owner, '2580');

        for ($i = 0; $i < $members; $i++) {
            $member = addMember($owner->family, $i % 2 === 0 ? 9 : 14);
            $member->forceFill(['accessibility' => ['theme' => $i % 3 === 0 ? 'space' : 'jungle']])->save();
            earnPoints($member, 50);
        }

        $keys = [];
        for ($i = 0; $i < $devices; $i++) {
            [$device, $keys[]] = sharedDeviceFor($owner->family);
            sdSignedIn($device, $owner);
        }

        $token = sdToken($owner);
        sdApi('GET', '/api/v1/shared-device', [], null, $keys[0])->assertOk();
        sdApi('GET', '/api/v1/family/shared-devices', [], $token)->assertOk();

        $queries = [];
        foreach ([['GET', '/api/v1/shared-device', null, $keys[0]], ['GET', '/api/v1/family/shared-devices', $token, null]] as [$method, $uri, $bearer, $key]) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            sdApi($method, $uri, [], $bearer, $key)->assertOk();
            $queries[] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        return $queries;
    };

    expect($count(6, 4))->toBe($count(2, 1));
});

// ---------------------------------------------------------------------------------------------
// POST /shared-device/switch
// ---------------------------------------------------------------------------------------------

it('switches to an open profile: one member at a time, 12 h token, bound device row', function () {
    $owner = familyOwner(['tier' => Family::TIER_FAMILY]);
    $kid = addMember($owner->family, 9);
    [$device, $key] = sharedDeviceFor($owner->family, ['name' => 'Kitchen tablet', 'platform' => 'ios']);
    $previous = sdSignedIn($device, $owner);
    $personal = sdToken($owner);

    $response = sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $kid->id], null, $key)->assertOk()
        ->assertJsonPath('data.user.id', $kid->user_id)
        ->assertJsonPath('data.member.id', $kid->id)
        ->assertJsonPath('data.shared_device.id', $device->id)
        ->assertJsonPath('data.shared_device.current_member_id', $kid->id);
    $token = $response->json('data.token');

    expect(sdTokenWorks($previous))->toBeFalse()
        ->and(sdTokenWorks($personal))->toBeTrue()
        ->and(sdTokenWorks($token))->toBeTrue();

    $row = Device::query()->where('user_id', $kid->user_id)->sole();
    expect($row->shared_device_id)->toBe($device->id)
        ->and($row->name)->toBe('Kitchen tablet')
        ->and($row->platform)->toBe('ios')
        ->and($row->signed_in_via)->toBe(Device::VIA_SWITCH)
        ->and($row->token->expires_at->diffInMinutes(now()->addHours(12), true))->toBeLessThan(2)
        ->and($device->refresh()->last_switch_at)->not->toBeNull()
        ->and(Device::query()->where('shared_device_id', $device->id)->count())->toBe(1);

    sdApi('GET', '/api/v1/me', [], $token)->assertJsonPath('data.shared_device.current_member_id', $kid->id);

    $this->travel(11)->hours();
    expect(sdTokenWorks($token))->toBeTrue();

    $this->travel(62)->minutes();
    expect(sdTokenWorks($token))->toBeFalse();
});

it('uses the profile_token_hours setting for profile tokens', function () {
    Setting::query()->where('key', 'shared_devices.profile_token_hours')->update(['value' => json_encode(2)]);
    PolicyResolver::flushCache();
    $owner = familyOwner();
    $kid = addMember($owner->family, 9);
    [, $key] = sharedDeviceFor($owner->family);

    $token = sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $kid->id], null, $key)->assertOk()->json('data.token');

    $this->travel(121)->minutes();
    expect(sdTokenWorks($token))->toBeFalse();
});

it('switches to a PIN profile with the member\'s PIN only', function () {
    $owner = setProfilePin(familyOwner(), '2580');
    [, $key] = sharedDeviceFor($owner->family);

    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $owner->id], null, $key)
        ->assertUnprocessable()->assertJsonValidationErrors('pin');
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $owner->id, 'pin' => '1111'], null, $key)
        ->assertUnprocessable()->assertJsonPath('code', 'pin_incorrect')->assertJsonPath('attempts_left', 4);

    expect(Device::query()->count())->toBe(0);

    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $owner->id, 'pin' => '2580'], null, $key)
        ->assertOk()->assertJsonPath('data.member.id', $owner->id);
    expect($owner->refresh()->pin_failed_attempts)->toBe(0);
});

it('locks a member\'s profile after 5 wrong PINs on the device', function () {
    $owner = setProfilePin(familyOwner(), '2580');
    [, $key] = sharedDeviceFor($owner->family);

    for ($i = 0; $i < 4; $i++) {
        sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $owner->id, 'pin' => '1111'], null, $key)->assertUnprocessable();
    }
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $owner->id, 'pin' => '1111'], null, $key)
        ->assertStatus(429)->assertJsonPath('code', 'pin_locked')->assertJsonPath('retry_after', 300)->assertHeader('Retry-After', '300');
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $owner->id, 'pin' => '2580'], null, $key)
        ->assertStatus(429)->assertJsonPath('code', 'pin_locked');

    expect(collect(sdApi('GET', '/api/v1/shared-device', [], null, $key)->json('data.profiles'))->firstWhere('member_id', $owner->id)['locked_until'])->not->toBeNull();
});

it('lets an adult admin\'s PIN open a family-plan child\'s admin-set PIN profile', function () {
    $owner = setProfilePin(familyOwner(['tier' => Family::TIER_FAMILY]), '2580');
    $kid = setProfilePin(addMember($owner->family, 9), '1357', FamilyMember::PIN_MANAGED_BY_ADMIN);
    [, $key] = sharedDeviceFor($owner->family);

    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $kid->id, 'unlock_member_id' => $owner->id, 'pin' => '1357'], null, $key)
        ->assertUnprocessable()->assertJsonPath('code', 'pin_incorrect');
    expect($owner->refresh()->pin_failed_attempts)->toBe(1)->and($kid->refresh()->pin_failed_attempts)->toBe(0);

    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $kid->id, 'unlock_member_id' => $owner->id, 'pin' => '2580'], null, $key)
        ->assertOk()->assertJsonPath('data.member.id', $kid->id);
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $kid->id, 'pin' => '1357'], null, $key)->assertOk();
});

it('never opens a self-set PIN with someone else\'s PIN', function () {
    $owner = setProfilePin(familyOwner(['tier' => Family::TIER_FAMILY]), '2580');
    $selfSet = setProfilePin(addMember($owner->family, 10), '1357', FamilyMember::PIN_MANAGED_BY_SELF);
    $adult = setProfilePin(addMember($owner->family, 40), '1357');
    $open = addMember($owner->family, 8);
    [, $key] = sharedDeviceFor($owner->family);

    foreach ([$selfSet, $adult, $open] as $target) {
        sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $target->id, 'unlock_member_id' => $owner->id, 'pin' => '2580'], null, $key)
            ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('unlock_member_id');
    }

    $teacher = setProfilePin(familyOwner(['tier' => Family::TIER_CLASSROOM]), '2580');
    $student = setProfilePin(addMember($teacher->family, 10), '1357', FamilyMember::PIN_MANAGED_BY_ADMIN);
    [, $classKey] = sharedDeviceFor($teacher->family);
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $student->id, 'unlock_member_id' => $teacher->id, 'pin' => '2580'], null, $classKey)
        ->assertUnprocessable()->assertJsonValidationErrors('unlock_member_id');

    expect(Device::query()->count())->toBe(0);
});

it('refuses an unlock member who is not an active adult admin with a PIN', function () {
    $owner = familyOwner(['tier' => Family::TIER_FAMILY]);
    $kid = setProfilePin(addMember($owner->family, 9), '1357', FamilyMember::PIN_MANAGED_BY_ADMIN);
    $adultMember = setProfilePin(addMember($owner->family, 40), '2580');
    $stranger = setProfilePin(familyOwner(), '2580');
    [, $key] = sharedDeviceFor($owner->family);

    foreach ([$owner->id, $adultMember->id, $stranger->id, $kid->id, 999999] as $unlockId) {
        sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $kid->id, 'unlock_member_id' => $unlockId, 'pin' => '2580'], null, $key)
            ->assertUnprocessable()->assertJsonValidationErrors('unlock_member_id');
    }
});

it('answers pin_setup_required for a setup profile and 404 outside the family', function () {
    $owner = familyOwner();
    $other = addMember(familyOwner()->family, 9);
    $removed = addMember($owner->family, 9);
    $removed->forceFill(['status' => FamilyMember::STATUS_REMOVED])->save();
    [, $key] = sharedDeviceFor($owner->family);

    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $owner->id], null, $key)->assertStatus(409)->assertJsonPath('code', 'pin_setup_required');
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $other->id], null, $key)->assertNotFound();
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $removed->id], null, $key)->assertNotFound();
    sdApi('POST', '/api/v1/shared-device/switch', [], null, $key)->assertUnprocessable()->assertJsonValidationErrors('member_id');
});

it('locks the device\'s switching for 15 minutes after 30 wrong PINs within an hour', function () {
    $owner = familyOwner(['tier' => Family::TIER_BIG_CLAN]);
    $kid = addMember($owner->family, 9);
    [$device, $key] = sharedDeviceFor($owner->family);
    $adults = collect(range(1, 7))->map(fn () => setProfilePin(addMember($owner->family, 30), '2580'));
    $verify = app(VerifyProfilePin::class);

    $failures = 0;
    foreach ($adults->take(6) as $adult) {
        for ($i = 0; $i < 5 && $failures < 29; $i++, $failures++) {
            try {
                $verify->handle($adult, '1111', $device);
            } catch (ApiException) {
            }
        }
    }

    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $adults[6]->id, 'pin' => '1111'], null, $key)
        ->assertStatus(429)->assertJsonPath('code', 'pin_locked')->assertJsonPath('retry_after', 900);

    // Every switch on that device waits, even the right PIN or an open profile; another device is fine.
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $adults[6]->id, 'pin' => '2580'], null, $key)->assertStatus(429);
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $kid->id], null, $key)->assertStatus(429)->assertJsonPath('code', 'pin_locked');
    [, $otherKey] = sharedDeviceFor($owner->family);
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $kid->id], null, $otherKey)->assertOk();

    $this->travel(901)->seconds();
    sdApi('POST', '/api/v1/shared-device/switch', ['member_id' => $kid->id], null, $key)->assertOk();
});

// ---------------------------------------------------------------------------------------------
// POST /shared-device/setup-pin
// ---------------------------------------------------------------------------------------------

it('sets a Classroom student\'s PIN with a teacher\'s PIN and signs them in', function () {
    $teacher = setProfilePin(familyOwner(['tier' => Family::TIER_CLASSROOM]), '2580');
    $student = addMember($teacher->family, 10);
    [$device, $key] = sharedDeviceFor($teacher->family);
    $body = ['member_id' => $student->id, 'unlock_member_id' => $teacher->id, 'unlock_pin' => '2580', 'pin' => '1357', 'pin_confirmation' => '1357'];

    sdApi('POST', '/api/v1/shared-device/setup-pin', [...$body, 'unlock_pin' => '1111'], null, $key)
        ->assertUnprocessable()->assertJsonPath('code', 'pin_incorrect')->assertJsonValidationErrors('unlock_pin');
    sdApi('POST', '/api/v1/shared-device/setup-pin', [...$body, 'pin' => '1234', 'pin_confirmation' => '1234'], null, $key)
        ->assertUnprocessable()->assertJsonValidationErrors('pin');
    expect($student->refresh()->pin_hash)->toBeNull();

    $token = sdApi('POST', '/api/v1/shared-device/setup-pin', $body, null, $key)->assertOk()
        ->assertJsonPath('data.member.id', $student->id)
        ->assertJsonPath('data.member.pin.managed_by', 'self')
        ->assertJsonPath('data.shared_device.id', $device->id)
        ->json('data.token');

    expect(Hash::check('1357', $student->refresh()->pin_hash))->toBeTrue()
        ->and(sdTokenWorks($token))->toBeTrue()
        ->and($teacher->refresh()->pin_failed_attempts)->toBe(0);

    // Not fresh: a setup is like a switch.
    sdApi('PUT', '/api/v1/me/pin', ['pin' => '2468', 'pin_confirmation' => '2468'], $token)->assertUnprocessable()->assertJsonValidationErrors('current_pin');

    // Set up now: the student types that PIN instead.
    sdApi('POST', '/api/v1/shared-device/setup-pin', $body, null, $key)->assertStatus(409)->assertJsonPath('code', 'pin_setup_unavailable');
});

it('answers pin_setup_unavailable for profiles that are not set up with a teacher\'s PIN', function () {
    $owner = setProfilePin(familyOwner(['tier' => Family::TIER_FAMILY]), '2580');
    $kid = addMember($owner->family, 9);
    $adult = addMember($owner->family, 40);
    [, $key] = sharedDeviceFor($owner->family);

    foreach ([$kid, $adult] as $target) {
        sdApi('POST', '/api/v1/shared-device/setup-pin', ['member_id' => $target->id, 'unlock_member_id' => $owner->id, 'unlock_pin' => '2580', 'pin' => '1357', 'pin_confirmation' => '1357'], null, $key)
            ->assertStatus(409)->assertJsonPath('code', 'pin_setup_unavailable');
    }
});

it('needs an adult admin with a PIN to set up a student', function () {
    $teacher = familyOwner(['tier' => Family::TIER_CLASSROOM]);
    $student = addMember($teacher->family, 10);
    $classmate = setProfilePin(addMember($teacher->family, 11), '2580');
    [, $key] = sharedDeviceFor($teacher->family);

    foreach ([$teacher->id, $classmate->id] as $unlockId) {
        sdApi('POST', '/api/v1/shared-device/setup-pin', ['member_id' => $student->id, 'unlock_member_id' => $unlockId, 'unlock_pin' => '2580', 'pin' => '1357', 'pin_confirmation' => '1357'], null, $key)
            ->assertUnprocessable()->assertJsonValidationErrors('unlock_member_id');
    }

    expect($student->refresh()->pin_hash)->toBeNull();
});

// ---------------------------------------------------------------------------------------------
// Real sign-in with X-Shared-Device-Key
// ---------------------------------------------------------------------------------------------

it('binds a password sign-in to the shared device; wrong family 403; bad key 401', function () {
    $owner = familyOwner();
    $owner->user->forceFill(['password' => Hash::make('secret-password')])->save();
    $kid = addMember($owner->family, 9);
    [$device, $key] = sharedDeviceFor($owner->family);
    $kidToken = sdSignedIn($device, $kid);
    $body = ['email' => $owner->user->email, 'password' => 'secret-password', 'device_name' => 'iPad', 'platform' => 'ios'];

    $response = sdApi('POST', '/api/v1/auth/login', $body, null, $key)->assertOk()
        ->assertJsonPath('data.shared_device.id', $device->id)
        ->assertJsonPath('data.shared_device.current_member_id', $owner->id);
    $token = $response->json('data.token');

    $row = Device::query()->where('user_id', $owner->user_id)->sole();
    expect(sdTokenWorks($kidToken))->toBeFalse()
        ->and($row->shared_device_id)->toBe($device->id)
        ->and($row->signed_in_via)->toBe(Device::VIA_SIGN_IN)
        ->and($row->token->expires_at)->not->toBeNull();

    // Fresh: create the PIN without a current one.
    sdApi('PUT', '/api/v1/me/pin', ['pin' => '2580', 'pin_confirmation' => '2580'], $token)->assertOk();

    [, $otherKey] = sharedDeviceFor(familyOwner()->family);
    sdApi('POST', '/api/v1/auth/login', $body, null, $otherKey)->assertForbidden()->assertJsonPath('code', 'forbidden');
    sdApi('POST', '/api/v1/auth/login', $body, null, 'sdk_'.str_repeat('b', 64))->assertUnauthorized()->assertJsonPath('code', 'shared_device_invalid');

    expect(Device::query()->where('user_id', $owner->user_id)->count())->toBe(1);

    // Without the header nothing changes.
    sdApi('POST', '/api/v1/auth/login', $body)->assertOk()->assertJsonPath('data.shared_device', null);
});

it('binds a sign-in code to the shared device; another family\'s device keeps the code unused', function () {
    $teacher = familyOwner(['tier' => Family::TIER_CLASSROOM]);
    $student = addMember($teacher->family, 10);
    [$device, $key] = sharedDeviceFor($teacher->family);
    [, $otherKey] = sharedDeviceFor(familyOwner()->family);
    actingAsMember($teacher);
    $code = $this->postJson("/api/v1/family/members/{$student->id}/sign-in-codes")->assertCreated()->json('data.code');
    $body = ['code' => $code, 'device_name' => 'Tablet', 'platform' => 'android'];

    sdApi('POST', '/api/v1/auth/code', $body, null, $otherKey)->assertForbidden()->assertJsonPath('code', 'forbidden');
    expect(Device::query()->count())->toBe(0);

    $token = sdApi('POST', '/api/v1/auth/code', $body, null, $key)->assertOk()
        ->assertJsonPath('data.shared_device.id', $device->id)
        ->json('data.token');

    // Fresh: the student creates their PIN right away.
    sdApi('PUT', '/api/v1/me/pin', ['pin' => '1357', 'pin_confirmation' => '1357'], $token)->assertOk();
    expect(Device::query()->sole()->shared_device_id)->toBe($device->id);
});

it('binds a social sign-in to the shared device and creates nothing for a stranger', function () {
    $owner = familyOwner();
    [$device, $key] = sharedDeviceFor($owner->family);
    $fake = function (string $sub, string $email): void {
        app()->instance(SocialTokenVerifiers::VERIFIERS[SocialAccount::GOOGLE], new class(new SocialIdentity(SocialAccount::GOOGLE, $sub, $email, 'Someone')) implements SocialTokenVerifier
        {
            public function __construct(private readonly SocialIdentity $identity) {}

            public function verify(string $token, ?string $nonce = null): SocialIdentity
            {
                return $this->identity;
            }
        });
    };
    $body = ['token' => 'provider-token', 'device_name' => 'Pixel', 'platform' => 'android', 'accept_terms' => true, 'birth_year' => 1985, 'birth_month' => 3];

    $fake('g-owner', $owner->user->email);
    sdApi('POST', '/api/v1/auth/social/google', $body, null, $key)->assertOk()->assertJsonPath('data.shared_device.id', $device->id);
    expect(Device::query()->sole()->shared_device_id)->toBe($device->id);

    $fake('g-stranger', 'stranger@example.com');
    sdApi('POST', '/api/v1/auth/social/google', $body, null, $key)->assertForbidden()->assertJsonPath('code', 'forbidden');
    expect(User::query()->where('email', 'stranger@example.com')->exists())->toBeFalse()
        ->and(SocialAccount::query()->where('provider_user_id', 'g-stranger')->exists())->toBeFalse();
});

// ---------------------------------------------------------------------------------------------
// Logout, devices list, removal, deletion, export
// ---------------------------------------------------------------------------------------------

it('signs only the profile token out on logout; the key keeps working', function () {
    $owner = familyOwner();
    $kid = addMember($owner->family, 9);
    [$device, $key] = sharedDeviceFor($owner->family);
    $token = sdSignedIn($device, $kid);

    sdApi('POST', '/api/v1/auth/logout', [], $token)->assertNoContent();

    expect(sdTokenWorks($token))->toBeFalse();
    sdApi('GET', '/api/v1/shared-device', [], null, $key)->assertOk()->assertJsonPath('data.shared_device.current_member_id', null);
});

it('shows shared_device_id in the devices list and signs only that token out', function () {
    $owner = familyOwner();
    $kid = addMember($owner->family, 9);
    [$device] = sharedDeviceFor($owner->family);
    $shared = sdSignedIn($device, $kid);
    $personal = sdToken($kid);
    $adminToken = sdToken($owner);

    $rows = collect(sdApi('GET', "/api/v1/family/members/{$kid->id}/devices", [], $adminToken)->assertOk()->json('data'));
    expect($rows->pluck('shared_device_id')->sort()->values()->all())->toBe([null, $device->id]);

    $sharedRow = $rows->firstWhere('shared_device_id', $device->id);
    sdApi('DELETE', "/api/v1/family/members/{$kid->id}/devices/{$sharedRow['id']}", [], $adminToken)->assertNoContent();

    expect(sdTokenWorks($shared))->toBeFalse()->and(sdTokenWorks($personal))->toBeTrue()
        ->and(SharedDevice::query()->count())->toBe(1);
});

it('removes a removed member from the picker and signs them out of shared devices', function () {
    $owner = familyOwner(['tier' => Family::TIER_FAMILY]);
    $adult = addMember($owner->family, 40);
    $kid = addMember($owner->family, 9);
    [$device, $key] = sharedDeviceFor($owner->family);
    $adultShared = sdSignedIn($device, $adult);
    $adultPersonal = sdToken($adult);
    $adminToken = sdToken($owner);

    sdApi('DELETE', "/api/v1/family/members/{$adult->id}", [], $adminToken)->assertNoContent();
    expect(sdTokenWorks($adultShared))->toBeFalse()->and(sdTokenWorks($adultPersonal))->toBeTrue();

    $kidShared = sdSignedIn($device, $kid);
    sdApi('DELETE', "/api/v1/family/members/{$kid->id}", [], $adminToken)->assertNoContent();
    expect(sdTokenWorks($kidShared))->toBeFalse();

    $ids = sdApi('GET', '/api/v1/shared-device', [], null, $key)->assertOk()->json('data.profiles.*.member_id');
    expect($ids)->toBe([$owner->id]);
});

it('deletes the shared devices with the family', function () {
    $owner = familyOwner();
    $adult = addMember($owner->family, 40);
    [$device, $key] = sharedDeviceFor($owner->family);
    $adultShared = sdSignedIn($device, $adult);
    [$otherDevice] = sharedDeviceFor(familyOwner()->family);

    sdApi('DELETE', '/api/v1/family', ['confirm' => $owner->family->name, 'delete_my_account' => false], sdToken($owner))->assertSuccessful();

    expect(SharedDevice::query()->pluck('id')->all())->toBe([$otherDevice->id])
        ->and(sdTokenWorks($adultShared))->toBeFalse();
    sdApi('GET', '/api/v1/shared-device', [], null, $key)->assertUnauthorized()->assertJsonPath('code', 'shared_device_invalid');
});

it('exports pin_set and, for admins, the shared devices they turned on', function () {
    $owner = setProfilePin(familyOwner(), '2580');
    $kid = addMember($owner->family, 9);
    sharedDeviceFor($owner->family, ['name' => 'Kitchen', 'created_by_member_id' => $owner->id]);
    sharedDeviceFor($owner->family, ['name' => 'Someone else', 'created_by_member_id' => null]);

    $export = app(ExportUserData::class)->build($owner->user);
    $membership = $export['memberships'][0];
    expect($membership['pin_set'])->toBeTrue()
        ->and($membership['shared_devices'])->toHaveCount(1)
        ->and(array_keys($membership['shared_devices'][0]))->toBe(['name', 'platform', 'created_at'])
        ->and($membership['shared_devices'][0]['name'])->toBe('Kitchen')
        ->and(json_encode($export))->not->toContain('key_hash')->not->toContain('pin_hash');

    $kidMembership = app(ExportUserData::class)->build($kid->user)['memberships'][0];
    expect($kidMembership['pin_set'])->toBeFalse()->and($kidMembership)->not->toHaveKey('shared_devices');
});

it('returns null shared_device on a personal device and the policy limits per tier', function () {
    $owner = familyOwner(['tier' => Family::TIER_CLASSROOM]);

    sdApi('GET', '/api/v1/me', [], sdToken($owner))->assertOk()
        ->assertJsonPath('data.shared_device', null)
        ->assertJsonPath('data.policy.shared_devices', ['auto_lock_minutes' => 5, 'max' => 40]);
});

it('scrubs PINs and device keys from Sentry data', function () {
    $key = SharedDevice::generateKey();
    $scrubbed = SentryScrubber::scrubArray([
        'pin' => '2580', 'current_pin' => '2580', 'unlock_pin' => '2580', 'pin_confirmation' => '2580',
        'device_key' => $key, 'X-Shared-Device-Key' => [$key], 'message' => "key {$key} used",
    ]);

    expect($scrubbed['pin'])->toBe(SentryScrubber::FILTERED)
        ->and($scrubbed['current_pin'])->toBe(SentryScrubber::FILTERED)
        ->and($scrubbed['unlock_pin'])->toBe(SentryScrubber::FILTERED)
        ->and($scrubbed['pin_confirmation'])->toBe(SentryScrubber::FILTERED)
        ->and($scrubbed['device_key'])->toBe(SentryScrubber::FILTERED)
        ->and($scrubbed['X-Shared-Device-Key'])->toBe(SentryScrubber::FILTERED)
        ->and($scrubbed['message'])->not->toContain($key);
});
