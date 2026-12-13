<?php

use App\Modules\Content\Models\Category;
use App\Modules\Family\Models\Family;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Identity\Models\User;
use App\Modules\Scoring\Actions\AppendPoints;
use App\Modules\Scoring\Models\PointEntry;
use App\Modules\Scoring\Models\Streak;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * A new family (free tier unless overridden) and its owner's admin membership.
 *
 * @param  array<string, mixed>  $familyAttributes
 */
function familyOwner(array $familyAttributes = [], int $age = 40): FamilyMember
{
    $owner = User::factory()->aged($age)->create();
    $family = Family::factory()->create(['owner_user_id' => $owner->id, ...$familyAttributes]);

    return $family->members()->where('user_id', $owner->id)->firstOrFail();
}

/**
 * Add a member to a family. Ages under 18 create a child account (no email/password).
 */
function addMember(Family $family, int $age = 9, string $role = FamilyMember::ROLE_MEMBER): FamilyMember
{
    $user = $age < 18 ? User::factory()->child($age)->create() : User::factory()->aged($age)->create();

    return FamilyMember::factory()->create([
        'family_id' => $family->id,
        'user_id' => $user->id,
        'role' => $role,
        'nickname' => $user->display_name,
    ]);
}

/**
 * Authenticate the API as this member's user.
 */
function actingAsMember(FamilyMember $member): User
{
    $user = $member->user;
    Sanctum::actingAs($user);

    return $user;
}

/**
 * Give the member a profile PIN, hashed like the API does (docs/API.md "Shared devices and profile PINs").
 */
function setProfilePin(FamilyMember $member, string $pin = '2580', string $managedBy = FamilyMember::PIN_MANAGED_BY_SELF): FamilyMember
{
    $member->forceFill(['pin_hash' => Hash::make($pin), 'pin_managed_by' => $managedBy, 'pin_updated_at' => now()])->save();

    return $member;
}

/**
 * A shared device of the family and its plain device key.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: SharedDevice, 1: string}
 */
function sharedDeviceFor(Family $family, array $attributes = []): array
{
    $key = SharedDevice::generateKey();
    $device = SharedDevice::factory()->withKey($key)->create(['family_id' => $family->id, 'name' => 'Living room tablet', 'platform' => 'android', ...$attributes]);

    return [$device, $key];
}

/**
 * Append a ledger entry for this member (negative = a compensating correction).
 */
function earnPoints(FamilyMember $member, int $amount): void
{
    $categoryId = Category::query()->value('id') ?? Category::factory()->create()->id;
    $reason = $amount < 0 ? PointEntry::REASON_CORRECTION : PointEntry::REASON_CORRECT_ANSWER;

    app(AppendPoints::class)->handle($member->family_id, $member->id, (int) $categoryId, $amount, $reason);
}

/**
 * Set the member's streak record (longest and current days).
 */
function setStreak(FamilyMember $member, int $longest, int $current = 0): void
{
    Streak::query()->updateOrCreate(['member_id' => $member->id], ['longest' => $longest, 'current' => $current, 'last_active_date' => null]);
}

/**
 * Unlock every seeded theme world for the member: family plan, 1000 points, a 30-day streak.
 */
function unlockAllWorlds(FamilyMember $member): FamilyMember
{
    $member->family->forceFill(['tier' => Family::TIER_FAMILY])->save();
    earnPoints($member, 1000);
    setStreak($member, 30);

    return $member;
}

/**
 * Paddle price ids for `billing.paddle.price_ids` (B12: per tier and billing period). Family keeps
 * the pre-B12 test ids (`pri_monthly`, `pri_semi`, `pri_annual`); the other tiers get
 * `pri_{tier}_{period}`. Only the given tiers are configured.
 *
 * @param  list<string>  $tiers
 * @return array<string, array<string, string>>
 */
function paddlePriceIds(array $tiers = Family::PAID_TIERS): array
{
    $ids = [];

    foreach ($tiers as $tier) {
        $ids[$tier] = $tier === Family::TIER_FAMILY
            ? ['monthly' => 'pri_monthly', 'semiannual' => 'pri_semi', 'annual' => 'pri_annual']
            : ['monthly' => "pri_{$tier}_monthly", 'semiannual' => "pri_{$tier}_semiannual", 'annual' => "pri_{$tier}_annual"];
    }

    return $ids;
}
