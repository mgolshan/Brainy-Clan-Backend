<?php

use App\Filament\Resources\Families\Pages\ViewFamily;
use App\Filament\Resources\Families\RelationManagers\SharedDevicesRelationManager;
use App\Modules\Family\Actions\SignInOnSharedDevice;
use App\Modules\Family\Models\Family;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use App\Modules\Policy\Models\Setting;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Admin panel: the family page lists its shared devices read-only (never the key) with a "Turn
 * off" action for admin staff, at a constant number of queries; the settings exist.
 */
function adminSharedFamily(int $devices): Family
{
    $owner = familyOwner(['tier' => Family::TIER_BIG_CLAN]);

    for ($i = 0; $i < $devices; $i++) {
        $member = addMember($owner->family, 30);
        [$device] = sharedDeviceFor($owner->family, ['name' => "Tablet {$i}", 'created_by_member_id' => $member->id]);
        app(SignInOnSharedDevice::class)->handle($device, $member->user, Device::VIA_SWITCH);
    }

    return Family::query()->findOrFail($owner->family_id);
}

it('lists a family\'s shared devices and turns one off with the same Action', function () {
    $this->actingAs(User::factory()->staff()->create());
    $family = adminSharedFamily(2);
    $device = SharedDevice::query()->where('family_id', $family->id)->orderBy('id')->firstOrFail();

    Livewire::test(SharedDevicesRelationManager::class, ['ownerRecord' => $family, 'pageClass' => ViewFamily::class])
        ->assertOk()
        ->assertCanSeeTableRecords(SharedDevice::query()->where('family_id', $family->id)->get())
        ->assertDontSee($device->key_hash)
        ->callTableAction('turnOff', $device);

    expect(SharedDevice::query()->whereKey($device->id)->exists())->toBeFalse()
        ->and(Device::query()->where('shared_device_id', $device->id)->count())->toBe(0)
        ->and(SharedDevice::query()->where('family_id', $family->id)->count())->toBe(1);
});

it('hides Turn off from support staff', function () {
    $this->actingAs(User::factory()->support()->create());
    $family = adminSharedFamily(1);
    $device = SharedDevice::query()->where('family_id', $family->id)->firstOrFail();

    Livewire::test(SharedDevicesRelationManager::class, ['ownerRecord' => $family, 'pageClass' => ViewFamily::class])
        ->assertOk()
        ->assertTableActionHidden('turnOff', $device);

    expect(SharedDevice::query()->whereKey($device->id)->exists())->toBeTrue();
});

it('keeps the shared devices relation manager at a constant number of queries', function () {
    $this->actingAs(User::factory()->staff()->create());
    $count = function (Family $family): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(SharedDevicesRelationManager::class, ['ownerRecord' => $family, 'pageClass' => ViewFamily::class])->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $count(adminSharedFamily(1));

    expect($count(adminSharedFamily(5)))->toBe($count(adminSharedFamily(2)));
});

it('seeds the shared device settings', function () {
    $value = fn (string $key, ?string $tier = null) => Setting::query()->where('key', $key)->where('scope_id', $tier)->value('value');

    expect($value('shared_devices.auto_lock_minutes'))->toBe(5)
        ->and($value('shared_devices.profile_token_hours'))->toBe(12)
        ->and($value('shared_devices.max', 'free'))->toBe(3)
        ->and($value('shared_devices.max', 'family'))->toBe(3)
        ->and($value('shared_devices.max', 'big_clan'))->toBe(5)
        ->and($value('shared_devices.max', 'classroom'))->toBe(40)
        ->and(FamilyMember::query()->count())->toBe(0);
});
