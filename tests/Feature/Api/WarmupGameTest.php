<?php

use App\Modules\Content\Models\Category;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Identity\Models\OnboardingProgress;
use App\Modules\Play\Models\PlaySession;
use App\Modules\Play\Models\SessionItem;
use App\Modules\Policy\Models\Setting;
use App\Modules\Scoring\Models\PointEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * FTUE warm-up game (docs/API.md "Warm-up game"): `POST /play/sessions { mode: "warmup" }`, a few
 * easy multiple-choice items in a server-picked category, completed after the last answer, only
 * while the member's first game is not done.
 */

/**
 * A warm-up category (slug from the default `play.warmup_categories`) with easy and hard
 * multiple-choice items plus easy wisdom cards (never used for a warm-up).
 */
function wuCategory(string $slug = 'science-nature', array $attributes = []): Category
{
    $category = Category::factory()->create(['slug' => $slug, ...$attributes]);
    ContentItem::factory()->count(3)->create(['category_id' => $category->id, 'difficulty' => 1]);
    ContentItem::factory()->count(3)->create(['category_id' => $category->id, 'difficulty' => 2]);
    ContentItem::factory()->count(10)->create(['category_id' => $category->id, 'difficulty' => 5]);
    ContentItem::factory()->wisdomCard()->count(5)->create(['category_id' => $category->id, 'difficulty' => 1]);

    return $category;
}

function wuStart(): TestResponse
{
    return test()->postJson('/api/v1/play/sessions', ['mode' => 'warmup']);
}

function wuAnswer(int $sessionId, bool $correct): TestResponse
{
    $item = SessionItem::query()->where('play_session_id', $sessionId)->whereNull('answered_at')->orderBy('position')->firstOrFail();

    return test()->postJson("/api/v1/play/sessions/{$sessionId}/answers", [
        'session_item_id' => $item->id,
        'response' => ['choice_id' => $correct ? 'a' : 'b'],
        'time_ms' => 900,
    ])->assertOk();
}

function wuSetting(string $key, mixed $value): void
{
    Setting::query()->create(['key' => $key, 'scope' => 'global', 'scope_id' => null, 'value' => $value, 'description' => 'Test']);
}

it('starts a warm-up with 2 easy multiple-choice items in a server-picked category', function () {
    $category = wuCategory();
    actingAsMember(familyOwner());

    $data = wuStart()->assertCreated()->json('data');

    expect($data['session']['mode'])->toBe('warmup')
        ->and($data['session']['category_id'])->toBe($category->id)
        ->and($data['session']['status'])->toBe('active')
        ->and($data['session']['target_points'])->toBe(2)
        ->and($data['session']['blunder_cap'])->toBe(2)
        ->and($data['session']['second_chance']['ad_available'])->toBeFalse()
        ->and($data['session']['second_chance']['redemption_available'])->toBeFalse()
        ->and($data['items'])->toHaveCount(2)
        ->and(collect($data['items'])->pluck('type')->unique()->all())->toBe(['multiple_choice'])
        ->and(collect($data['items'])->pluck('points')->all())->toBe([1, 1]);

    // Easiest first: three difficulty-1 items exist, so both are difficulty 1.
    $difficulties = SessionItem::query()->where('play_session_id', $data['session']['id'])->with('contentItem')->get()
        ->map(fn (SessionItem $item) => $item->contentItem->difficulty)->all();
    expect($difficulties)->toBe([1, 1]);
});

it('ignores a sent category_id and still requires it for a normal game', function () {
    $category = wuCategory();
    $other = Category::factory()->create();
    actingAsMember(familyOwner());

    $this->postJson('/api/v1/play/sessions', ['mode' => 'warmup', 'category_id' => $other->id])
        ->assertCreated()->assertJsonPath('data.session.category_id', $category->id);
    $this->postJson('/api/v1/play/sessions', ['mode' => 'normal'])->assertUnprocessable()->assertJsonValidationErrors('category_id');
    $this->postJson('/api/v1/play/sessions', ['mode' => 'marathon'])->assertUnprocessable()->assertJsonValidationErrors('mode');
});

it('reports mode normal on normal sessions', function () {
    $category = wuCategory();
    actingAsMember(familyOwner(['tier' => 'family']));

    $this->postJson('/api/v1/play/sessions', ['category_id' => $category->id])
        ->assertCreated()->assertJsonPath('data.session.mode', 'normal');
});

it('takes the question count and difficulty from the settings', function () {
    wuCategory();
    wuSetting('play.warmup_items', 4);
    actingAsMember(familyOwner());

    $data = wuStart()->assertCreated()->json('data');

    expect($data['items'])->toHaveCount(4)
        ->and($data['session']['target_points'])->toBe(4);

    $difficulties = SessionItem::query()->with('contentItem')->get()->map(fn (SessionItem $item) => $item->contentItem->difficulty)->sort()->values()->all();
    expect($difficulties)->toBe([1, 1, 1, 2]);
});

it('uses only items up to the warm-up difficulty, skipping a category without enough of them', function () {
    $hard = Category::factory()->create(['slug' => 'science-nature']);
    ContentItem::factory()->count(10)->create(['category_id' => $hard->id, 'difficulty' => 4]);
    ContentItem::factory()->create(['category_id' => $hard->id, 'difficulty' => 1]);
    $easy = wuCategory('world-geography');
    actingAsMember(familyOwner());

    wuStart()->assertCreated()->assertJsonPath('data.session.category_id', $easy->id);
});

it('completes after the last answer, right or wrong, and counts the points', function () {
    wuCategory();
    $member = familyOwner();
    actingAsMember($member);
    $sessionId = wuStart()->json('data.session.id');

    wuAnswer($sessionId, false)->assertJsonPath('data.session.status', 'active');
    $last = wuAnswer($sessionId, true);

    $last->assertJsonPath('data.session.status', 'completed')
        ->assertJsonPath('data.session.points', 1)
        ->assertJsonPath('data.session.mistakes', 1)
        ->assertJsonPath('data.session.answered', 2);
    expect(PointEntry::query()->where('member_id', $member->id)->sum('amount'))->toEqual(1)
        ->and($this->getJson('/api/v1/me/onboarding')->json('data.steps.first_game'))->not->toBeNull();
});

it('never fails a warm-up, so no second chance applies', function () {
    wuCategory();
    actingAsMember(familyOwner());
    $sessionId = wuStart()->json('data.session.id');

    wuAnswer($sessionId, false);
    wuAnswer($sessionId, false)->assertJsonPath('data.session.status', 'completed')->assertJsonPath('data.session.points', 0);

    $this->postJson("/api/v1/play/sessions/{$sessionId}/second-chance", ['method' => 'free'])->assertStatus(409)->assertJsonPath('code', 'session_not_active');
    $this->postJson("/api/v1/play/sessions/{$sessionId}/redemption")->assertStatus(409)->assertJsonPath('code', 'session_not_active');
});

it('is not available once the first game is done', function () {
    wuCategory();
    actingAsMember(familyOwner());
    $sessionId = wuStart()->json('data.session.id');
    wuAnswer($sessionId, true);
    wuAnswer($sessionId, true);

    wuStart()->assertStatus(409)->assertJsonPath('code', 'warmup_unavailable');
});

it('is not available when first_game is stored for the user, even in another family', function () {
    wuCategory();
    $member = familyOwner();
    OnboardingProgress::query()->create(['user_id' => $member->user_id, 'steps' => ['first_game' => now()->toIso8601ZuluString()]]);
    actingAsMember($member);

    wuStart()->assertStatus(409)->assertJsonPath('code', 'warmup_unavailable');
    expect(PlaySession::query()->count())->toBe(0);
});

it('counts a failed normal game as the first game', function () {
    wuCategory();
    $member = familyOwner();
    PlaySession::query()->create([
        'family_id' => $member->family_id, 'member_id' => $member->id, 'category_id' => Category::factory()->create()->id,
        'target_points' => 10, 'blunder_cap' => 3, 'mistakes' => 3, 'points' => 0, 'second_chances_used' => 0,
        'redemption_failed' => false, 'status' => PlaySession::STATUS_FAILED, 'started_at' => now(),
    ]);
    actingAsMember($member);

    wuStart()->assertStatus(409)->assertJsonPath('code', 'warmup_unavailable');
});

it('can be started again while unfinished and abandons the older game', function () {
    wuCategory();
    actingAsMember(familyOwner());
    $first = wuStart()->assertCreated()->json('data.session.id');

    $second = wuStart()->assertCreated()->json('data.session.id');

    expect(PlaySession::query()->find($first)->status)->toBe('abandoned')
        ->and($this->getJson('/api/v1/play/sessions/current')->json('data.session.id'))->toBe($second);
});

it('respects the member age like normal sessions', function () {
    $category = Category::factory()->create(['slug' => 'science-nature']);
    ContentItem::factory()->count(5)->create(['category_id' => $category->id, 'difficulty' => 1, 'min_age' => 13]);
    ContentItem::factory()->count(2)->create(['category_id' => $category->id, 'difficulty' => 2, 'min_age' => 6, 'max_age' => 12]);
    $owner = familyOwner(['tier' => 'family']);
    actingAsMember(addMember($owner->family, 9));

    $data = wuStart()->assertCreated()->json('data');

    $ages = SessionItem::query()->where('play_session_id', $data['session']['id'])->with('contentItem')->get()
        ->map(fn (SessionItem $item) => [$item->contentItem->min_age, $item->contentItem->max_age])->all();
    expect($ages)->toBe([[6, 12], [6, 12]]);
});

it('skips a category the member may not see and answers 409 when nothing fits', function () {
    wuCategory('science-nature', ['min_age' => 13]);
    $owner = familyOwner(['tier' => 'family']);
    actingAsMember(addMember($owner->family, 9));

    wuStart()->assertStatus(409)->assertJsonPath('code', 'warmup_unavailable');

    $geo = wuCategory('world-geography');
    wuStart()->assertCreated()->assertJsonPath('data.session.category_id', $geo->id);
});

it('skips a tier-locked category', function () {
    // Free tier: the first 3 visible top-level categories are unlocked; science-nature is 4th.
    foreach (range(1, 3) as $sort) {
        Category::factory()->create(['sort' => $sort]);
    }
    wuCategory('science-nature', ['sort' => 10]);
    actingAsMember(familyOwner(['tier' => 'free']));

    wuStart()->assertStatus(409)->assertJsonPath('code', 'warmup_unavailable');
});

it('starts and answers a warm-up with a constant number of queries', function () {
    wuCategory();
    $member = familyOwner();
    actingAsMember($member);
    wuStart()->assertCreated(); // warms the policy and category caches

    $count = function (callable $request): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $twoItems = $count(fn () => wuStart()->assertCreated()->assertJsonCount(2, 'data.items'));

    wuSetting('play.warmup_items', 5);
    wuStart()->assertCreated(); // reloads the settings cache after the write
    $fiveItems = $count(fn () => wuStart()->assertCreated()->assertJsonCount(5, 'data.items'));

    expect($fiveItems)->toBe($twoItems);

    $sessionId = PlaySession::query()->latest('id')->value('id');
    wuAnswer($sessionId, true); // the first answer of the day also starts the streak
    $wuAnswerCounts = [
        $count(fn () => wuAnswer($sessionId, true)),
        $count(fn () => wuAnswer($sessionId, true)),
        $count(fn () => wuAnswer($sessionId, true)),
    ];
    expect(array_unique($wuAnswerCounts))->toHaveCount(1);
});
