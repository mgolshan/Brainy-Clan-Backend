<?php

use App\Modules\Content\Models\Category;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Actions\VerifyProfilePin;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Notifications\Listeners\NotifyFamilyActivity;
use App\Modules\Play\Actions\AbandonIdleSessions;
use App\Modules\Play\Events\SessionCompleted;
use App\Modules\Play\Models\FamilyRound;
use App\Modules\Play\Models\MemberItemHistory;
use App\Modules\Play\Models\PlaySession;
use App\Modules\Play\Models\SessionItem;
use App\Modules\Policy\Models\Setting;
use App\Modules\Scoring\Models\PointEntry;
use App\Modules\Scoring\Models\Streak;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/**
 * Family round ("Pass the tablet", docs/API.md "Family round"): 2–6 players take turns on one
 * device; each player has a hidden play session (`mode: family_round`) and their own points.
 */

/**
 * A top-level category with multiple-choice items (difficulty 2, any age, English).
 *
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $itemAttributes
 */
function frCategory(array $attributes = [], int $items = 6, array $itemAttributes = []): Category
{
    $category = Category::factory()->create($attributes);
    ContentItem::factory()->count($items)->create(['category_id' => $category->id, ...$itemAttributes]);

    return $category;
}

/**
 * A family-plan family: the owner (adult admin, no PIN) and a 9-year-old with an open profile.
 *
 * @return array{0: FamilyMember, 1: FamilyMember}
 */
function frFamily(string $tier = 'family'): array
{
    $owner = familyOwner(['tier' => $tier]);

    return [$owner, addMember($owner->family, 9)];
}

/**
 * @return array{member_id: int, pin?: string}
 */
function frPlayer(FamilyMember $member, ?string $pin = null): array
{
    return $pin === null ? ['member_id' => $member->id] : ['member_id' => $member->id, 'pin' => $pin];
}

/**
 * @param  list<array{member_id: int, pin?: string}>  $players
 * @param  array<string, mixed>  $extra
 */
function frStart(array $players, array $extra = []): TestResponse
{
    return test()->postJson('/api/v1/family-rounds', ['players' => $players, ...$extra]);
}

/**
 * Answers the current turn (right with choice "a", wrong with "b").
 */
function frAnswer(int $roundId, bool $correct = true): TestResponse
{
    $itemId = test()->getJson("/api/v1/family-rounds/{$roundId}")->assertOk()->json('data.round.current_turn.round_item_id');

    return frAnswerItem($roundId, (int) $itemId, $correct);
}

function frAnswerItem(int $roundId, int $itemId, bool $correct = true): TestResponse
{
    return test()->postJson("/api/v1/family-rounds/{$roundId}/answers", [
        'round_item_id' => $itemId,
        'response' => ['choice_id' => $correct ? 'a' : 'b'],
        'time_ms' => 1200,
    ]);
}

function frSetting(string $key, mixed $value): void
{
    Setting::query()->updateOrCreate(['key' => $key, 'scope' => 'global', 'scope_id' => null], ['value' => $value, 'description' => 'Test']);
}

function frNothingCreated(): void
{
    expect(FamilyRound::query()->count())->toBe(0)
        ->and(PlaySession::query()->where('mode', PlaySession::MODE_FAMILY_ROUND)->count())->toBe(0)
        ->and(SessionItem::query()->count())->toBe(0)
        ->and(MemberItemHistory::query()->count())->toBe(0);
}

/**
 * The round item rows in turn order (id, member id).
 *
 * @return list<array{id: int, turn: int, member_id: int}>
 */
function frTurns(int $roundId): array
{
    return collect(test()->getJson("/api/v1/family-rounds/{$roundId}")->json('data.items'))
        ->map(fn (array $item) => ['id' => $item['id'], 'turn' => $item['turn'], 'member_id' => $item['member_id']])
        ->all();
}

// -------------------------------------------------------------------------------------------
// Starting a round: shapes and join rules
// -------------------------------------------------------------------------------------------

it('starts a round with one hidden family-round session per player', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    $owner->update(['nickname' => 'Mom']);
    $owner->user->update(['avatar' => 'owl-mom']);
    $kid->update(['nickname' => 'Sam']);
    actingAsMember($owner);

    $response = frStart([frPlayer($owner), frPlayer($kid)])->assertCreated();
    $round = $response->json('data.round');
    $items = $response->json('data.items');

    expect($round['status'])->toBe('active')
        ->and($round['turns_per_player'])->toBe(3)
        ->and($round['category_id'])->toBeNull()
        ->and($round['started_by_member_id'])->toBe($owner->id)
        ->and($round['completed_at'])->toBeNull()
        ->and($round['started_at'])->not->toBeNull()
        ->and($round['current_turn'])->toBe(['member_id' => $owner->id, 'round_item_id' => $items[0]['id'], 'turn' => 1, 'of' => 6])
        ->and($round['players'])->toBe([
            ['member_id' => $owner->id, 'nickname' => 'Mom', 'avatar' => 'owl-mom', 'theme' => 'modern', 'answered' => 0, 'correct' => 0, 'points' => 0],
            ['member_id' => $kid->id, 'nickname' => 'Sam', 'avatar' => $kid->user->avatar, 'theme' => 'playful', 'answered' => 0, 'correct' => 0, 'points' => 0],
        ])
        ->and($items)->toHaveCount(6)
        ->and(array_column($items, 'turn'))->toBe([1, 2, 3, 4, 5, 6])
        ->and(array_column($items, 'member_id'))->toBe([$owner->id, $kid->id, $owner->id, $kid->id, $owner->id, $kid->id])
        ->and(array_unique(array_column($items, 'type')))->toBe(['multiple_choice'])
        ->and(array_unique(array_column($items, 'points')))->toBe([1])
        ->and(array_unique(array_column($items, 'answered')))->toBe([false])
        ->and(array_unique(array_column($items, 'is_correct'), SORT_REGULAR))->toBe([null])
        ->and(array_keys($items[0]))->toBe(['id', 'turn', 'member_id', 'category_id', 'type', 'points', 'payload', 'answered', 'is_correct'])
        ->and($items[0]['payload'])->toHaveKeys(['question', 'choices'])
        ->and($items[0]['payload'])->not->toHaveKey('answer')
        ->and(json_encode($response->json()))->not->toContain('Because.');

    $sessions = PlaySession::query()->where('family_round_id', $round['id'])->orderBy('round_position')->get();
    expect($sessions)->toHaveCount(2)
        ->and($sessions->pluck('member_id')->all())->toBe([$owner->id, $kid->id])
        ->and($sessions->pluck('round_position')->all())->toBe([0, 1])
        ->and($sessions->pluck('mode')->unique()->all())->toBe(['family_round'])
        ->and($sessions->pluck('status')->unique()->all())->toBe(['active'])
        ->and($sessions->pluck('target_points')->all())->toBe([3, 3])
        ->and($sessions->pluck('blunder_cap')->all())->toBe([3, 3])
        ->and(MemberItemHistory::query()->where('member_id', $kid->id)->count())->toBe(3);
});

it('lets me start a round I do not play in, for two open profiles', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    $teen = addMember($owner->family, 14);
    actingAsMember($owner);

    frStart([frPlayer($teen), frPlayer($kid)])->assertCreated()
        ->assertJsonPath('data.round.started_by_member_id', $owner->id)
        ->assertJsonPath('data.round.players.0.member_id', $teen->id)
        ->assertJsonPath('data.round.players.1.member_id', $kid->id)
        ->assertJsonPath('data.round.current_turn.member_id', $teen->id);
});

it('needs no PIN for a child whose PIN an admin set when an adult admin starts the round', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    setProfilePin($kid, '4826', FamilyMember::PIN_MANAGED_BY_ADMIN);
    actingAsMember($owner);

    frStart([frPlayer($owner), frPlayer($kid)])->assertCreated();
    expect($kid->fresh()->pin_failed_attempts)->toBe(0);
});

it('needs the child\'s own PIN for an admin-set PIN when the starter is not an adult admin', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    setProfilePin($owner, '1357');
    setProfilePin($kid, '4826', FamilyMember::PIN_MANAGED_BY_ADMIN);
    $teen = addMember($owner->family, 15);
    actingAsMember($teen);

    frStart([frPlayer($teen), frPlayer($kid)])->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')
        ->assertJsonPath('member_id', $kid->id)
        ->assertJsonValidationErrors('players.1.pin');
    expect($kid->fresh()->pin_failed_attempts)->toBe(0);

    // A parent's PIN does not stand in for it here: only the player's own PIN.
    frStart([frPlayer($teen), frPlayer($kid, '1357')])->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')
        ->assertJsonPath('member_id', $kid->id);
    frNothingCreated();

    frStart([frPlayer($teen), frPlayer($kid, '4826')])->assertCreated();
});

it('treats an adult who is not an admin like any other starter', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    setProfilePin($kid, '4826', FamilyMember::PIN_MANAGED_BY_ADMIN);
    $dad = addMember($owner->family, 42);
    actingAsMember($dad);

    frStart([frPlayer($dad), frPlayer($kid)])->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')
        ->assertJsonValidationErrors('players.1.pin');
    frStart([frPlayer($dad), frPlayer($kid, '4826')])->assertCreated();
});

it('always needs an adult\'s own PIN, also when an adult admin starts, and never accepts the parent\'s PIN', function () {
    frCategory();
    [$owner] = frFamily();
    setProfilePin($owner, '1357');
    $dad = setProfilePin(addMember($owner->family, 42), '8642');
    actingAsMember($owner);

    frStart([frPlayer($owner), frPlayer($dad)])->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')
        ->assertJsonPath('member_id', $dad->id)
        ->assertJsonValidationErrors('players.1.pin');

    frStart([frPlayer($owner), frPlayer($dad, '1357')])->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')
        ->assertJsonPath('member_id', $dad->id)
        ->assertJsonPath('attempts_left', 4)
        ->assertJsonValidationErrors('players.1.pin');

    // The wrong PIN counts against the player whose PIN was typed, not the starter.
    expect($dad->fresh()->pin_failed_attempts)->toBe(1)
        ->and($owner->fresh()->pin_failed_attempts)->toBe(0);
    frNothingCreated();

    frStart([frPlayer($owner), frPlayer($dad, '8642')])->assertCreated();
    expect($dad->fresh()->pin_failed_attempts)->toBe(0);
});

it('answers pin_setup_required with member_id for an adult without a PIN', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    $dad = addMember($owner->family, 42);
    actingAsMember($owner);

    frStart([frPlayer($owner), frPlayer($kid), frPlayer($dad, '8642')])->assertStatus(409)
        ->assertJsonPath('code', 'pin_setup_required')
        ->assertJsonPath('member_id', $dad->id);
    frNothingCreated();
});

it('needs a Classroom student\'s own PIN even when the teacher starts the round', function () {
    frCategory();
    $teacher = familyOwner(['tier' => 'classroom']);
    setProfilePin($teacher, '1357');
    $student = addMember($teacher->family, 10);
    $other = addMember($teacher->family, 10);
    actingAsMember($teacher);

    frStart([frPlayer($teacher), frPlayer($student)])->assertStatus(409)
        ->assertJsonPath('code', 'pin_setup_required')
        ->assertJsonPath('member_id', $student->id);

    setProfilePin($student, '4826');
    setProfilePin($other, '7391');
    frStart([frPlayer($teacher), frPlayer($student)])->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')
        ->assertJsonPath('member_id', $student->id)
        ->assertJsonValidationErrors('players.1.pin');
    frStart([frPlayer($teacher), frPlayer($student, '1357')])->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')
        ->assertJsonPath('member_id', $student->id);
    frNothingCreated();

    frStart([frPlayer($student, '4826'), frPlayer($other, '7391')])->assertCreated()
        ->assertJsonPath('data.round.players.0.member_id', $student->id);
});

it('answers pin_incorrect with member_id, attempts_left and the player\'s field, then locks that member', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    $dad = setProfilePin(addMember($owner->family, 42), '8642');
    actingAsMember($owner);

    foreach ([4, 3, 2, 1] as $left) {
        frStart([frPlayer($owner), frPlayer($kid), frPlayer($dad, '1111')])->assertUnprocessable()
            ->assertJsonPath('code', 'pin_incorrect')
            ->assertJsonPath('member_id', $dad->id)
            ->assertJsonPath('attempts_left', $left)
            ->assertJsonPath('errors', ['players.2.pin' => ['That PIN is not right. Please try again.']]);
    }

    frStart([frPlayer($owner), frPlayer($kid), frPlayer($dad, '1111')])->assertStatus(429)
        ->assertJsonPath('code', 'pin_locked')
        ->assertJsonPath('member_id', $dad->id)
        ->assertJsonPath('retry_after', VerifyProfilePin::LOCK_MINUTES[0] * 60)
        ->assertHeader('Retry-After', (string) (VerifyProfilePin::LOCK_MINUTES[0] * 60));

    // While locked the PIN is not checked: the right one is refused too.
    frStart([frPlayer($owner), frPlayer($dad, '8642')])->assertStatus(429)
        ->assertJsonPath('code', 'pin_locked')
        ->assertJsonPath('member_id', $dad->id);
    frNothingCreated();

    $this->travel(VerifyProfilePin::LOCK_MINUTES[0] * 60 + 1)->seconds();
    frStart([frPlayer($owner), frPlayer($dad, '8642')])->assertCreated();
});

it('answers pin_incorrect for a PIN not sent without counting it, and pin_locked while that player is locked', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    $dad = setProfilePin(addMember($owner->family, 42), '8642');
    actingAsMember($owner);

    // One real wrong try first: attempts_left 4.
    frStart([frPlayer($owner), frPlayer($dad, '1111')])->assertUnprocessable()->assertJsonPath('attempts_left', 4);

    foreach (range(1, 8) as $try) {
        frStart([frPlayer($owner), frPlayer($kid), frPlayer($dad)])->assertUnprocessable()
            ->assertJsonPath('code', 'pin_incorrect')
            ->assertJsonPath('member_id', $dad->id)
            ->assertJsonPath('attempts_left', 4)
            ->assertJsonPath('errors', ['players.2.pin' => ['That PIN is not right. Please try again.']]);
    }

    // An empty or null pin is the same as none.
    frStart([frPlayer($owner), ['member_id' => $dad->id, 'pin' => null]])->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')->assertJsonPath('attempts_left', 4);
    frStart([frPlayer($owner), ['member_id' => $dad->id, 'pin' => '']])->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')->assertJsonPath('attempts_left', 4);

    expect($dad->fresh()->pin_failed_attempts)->toBe(1)
        ->and($dad->fresh()->pin_locked_until)->toBeNull();
    frNothingCreated();

    // Locked: a PIN not sent answers pin_locked too.
    $this->freezeSecond();
    foreach (range(1, 4) as $try) {
        frStart([frPlayer($owner), frPlayer($dad, '1111')])->assertStatus($try < 4 ? 422 : 429);
    }
    frStart([frPlayer($owner), frPlayer($dad)])->assertStatus(429)
        ->assertJsonPath('code', 'pin_locked')
        ->assertJsonPath('member_id', $dad->id)
        ->assertJsonPath('retry_after', VerifyProfilePin::LOCK_MINUTES[0] * 60);
    expect($dad->fresh()->pin_lock_level)->toBe(1);
    frNothingCreated();
});

it('ignores a pin sent for a player who needs none, never counting it', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    setProfilePin($owner, '1357');
    $teen = setProfilePin(addMember($owner->family, 14), '4826', FamilyMember::PIN_MANAGED_BY_ADMIN);
    actingAsMember($owner);

    // Me, an open profile and an admin-set PIN under an adult admin: nothing is checked.
    frStart([frPlayer($owner, '0000'), frPlayer($kid, '0000'), frPlayer($teen, '0000')])->assertCreated();

    expect($owner->fresh()->pin_failed_attempts)->toBe(0)
        ->and($teen->fresh()->pin_failed_attempts)->toBe(0);
});

it('keeps a member removed after the start in the round', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->assertCreated()->json('data.round.id');
    $kid->update(['status' => FamilyMember::STATUS_REMOVED]);

    foreach (range(1, 6) as $turn) {
        frAnswer($roundId)->assertOk();
    }

    $this->getJson("/api/v1/family-rounds/{$roundId}")->assertOk()
        ->assertJsonPath('data.round.status', 'completed')
        ->assertJsonPath('data.round.players.1.member_id', $kid->id)
        ->assertJsonPath('data.round.players.1.points', 3);
});

it('keeps the single PIN check without member_id', function () {
    [$owner] = frFamily();
    setProfilePin($owner, '1357');

    try {
        app(VerifyProfilePin::class)->handle($owner, '9999', null, 'current_pin');
        $this->fail('Expected pin_incorrect.');
    } catch (ApiException $exception) {
        expect($exception->errorCode)->toBe('pin_incorrect')
            ->and($exception->extra)->toBe(['attempts_left' => 4])
            ->and($exception->errors)->toHaveKey('current_pin');
    }

    $owner->forceFill(['pin_hash' => null])->save();

    expect(fn () => app(VerifyProfilePin::class)->handle($owner, '1357'))
        ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe('pin_setup_required')->and($exception->extra)->toBe([]));
});

it('checks the players in order and creates nothing unless every player passes', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    $dad = setProfilePin(addMember($owner->family, 42), '8642');
    $grandma = addMember($owner->family, 70);
    $previous = frCategory();
    actingAsMember($owner);
    $old = frStart([frPlayer($owner), frPlayer($kid)])->assertCreated()->json('data.round.id');

    // Player 2 (wrong PIN) comes before player 3 (no PIN yet).
    frStart([frPlayer($kid), frPlayer($dad, '1111'), frPlayer($grandma)])->assertUnprocessable()
        ->assertJsonPath('code', 'pin_incorrect')->assertJsonPath('member_id', $dad->id);

    // Player 1 (no PIN yet) comes first: player 2's PIN is not even checked.
    frStart([frPlayer($grandma), frPlayer($dad, '1111')])->assertStatus(409)
        ->assertJsonPath('code', 'pin_setup_required')->assertJsonPath('member_id', $grandma->id);
    expect($dad->fresh()->pin_failed_attempts)->toBe(1);

    // A right PIN, then a player without content: still nothing created, my old round untouched.
    ContentItem::query()->update(['min_age' => 18]);
    frStart([frPlayer($dad, '8642'), frPlayer($kid)])->assertStatus(409)
        ->assertJsonPath('code', 'round_content_unavailable')->assertJsonPath('member_id', $kid->id);

    expect(FamilyRound::query()->count())->toBe(1)
        ->and(FamilyRound::query()->find($old)->status)->toBe('active')
        ->and(PlaySession::query()->count())->toBe(2)
        ->and($previous->exists)->toBeTrue();
});

// -------------------------------------------------------------------------------------------
// Validation
// -------------------------------------------------------------------------------------------

it('validates the body', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    $removed = addMember($owner->family, 12);
    $removed->update(['status' => FamilyMember::STATUS_REMOVED]);
    [$stranger] = frFamily();
    $more = collect(range(1, 5))->map(fn () => addMember($owner->family, 10));
    actingAsMember($owner);

    frStart([])->assertUnprocessable()->assertJsonValidationErrors('players');
    $this->postJson('/api/v1/family-rounds', [])->assertUnprocessable()->assertJsonValidationErrors('players');
    frStart([frPlayer($owner)])->assertUnprocessable()->assertJsonValidationErrors('players');
    frStart([frPlayer($owner), frPlayer($kid), ...$more->map(fn ($m) => frPlayer($m))->all()])
        ->assertUnprocessable()->assertJsonValidationErrors('players');
    frStart([frPlayer($owner), frPlayer($kid), frPlayer($kid)])->assertUnprocessable()
        ->assertJsonValidationErrors(['players.1.member_id', 'players.2.member_id']);
    frStart([frPlayer($owner), frPlayer($removed)])->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('players.1.member_id');
    frStart([frPlayer($stranger), frPlayer($kid)])->assertUnprocessable()->assertJsonValidationErrors('players.0.member_id');
    frStart([['member_id' => 'abc'], frPlayer($kid)])->assertUnprocessable()->assertJsonValidationErrors('players.0.member_id');
    frStart([frPlayer($owner), frPlayer($kid)], ['turns_per_player' => 4])->assertUnprocessable()->assertJsonValidationErrors('turns_per_player');
    frStart([frPlayer($owner), frPlayer($kid)], ['category_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('category_id');
    frNothingCreated();

    // Six players are fine.
    frStart([frPlayer($owner), frPlayer($kid), ...$more->take(4)->map(fn ($m) => frPlayer($m))->all()])->assertCreated()
        ->assertJsonPath('data.round.current_turn.of', 18);
});

it('takes the player limit from the setting, kept within 2 to 6', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    $teen = addMember($owner->family, 14);
    actingAsMember($owner);

    frSetting('family_round.max_players', 2);
    frStart([frPlayer($owner), frPlayer($kid), frPlayer($teen)])->assertUnprocessable()->assertJsonValidationErrors('players');
    $this->getJson('/api/v1/me')->assertJsonPath('data.policy.family_round', ['max_players' => 2, 'turns_per_player' => [3, 5]]);

    frSetting('family_round.max_players', 1);
    $this->getJson('/api/v1/me')->assertJsonPath('data.policy.family_round.max_players', 2);
    frStart([frPlayer($owner), frPlayer($kid)])->assertCreated();

    frSetting('family_round.max_players', 9);
    $this->getJson('/api/v1/me')->assertJsonPath('data.policy.family_round.max_players', 6);
});

it('gives each player five turns when asked and accepts a null turns_per_player as the default', function () {
    frCategory([], 12);
    [$owner, $kid] = frFamily();
    actingAsMember($owner);

    frStart([frPlayer($owner), frPlayer($kid)], ['turns_per_player' => 5])->assertCreated()
        ->assertJsonPath('data.round.turns_per_player', 5)
        ->assertJsonPath('data.round.current_turn.of', 10)
        ->assertJsonCount(10, 'data.items');

    frStart([frPlayer($owner), frPlayer($kid)], ['turns_per_player' => null, 'category_id' => null])->assertCreated()
        ->assertJsonPath('data.round.turns_per_player', 3);
});

it('shows the family round settings in the policy', function () {
    [$owner] = frFamily();
    actingAsMember($owner);

    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.policy.family_round', ['max_players' => 6, 'turns_per_player' => [3, 5]]);
    expect(Setting::query()->where('key', 'family_round.max_players')->whereNull('scope_id')->value('value'))->toBe(6);
});

// -------------------------------------------------------------------------------------------
// Items
// -------------------------------------------------------------------------------------------

it('picks each player\'s items for their own age and difficulty', function () {
    $category = Category::factory()->create();
    $kidItems = ContentItem::factory()->count(3)->create(['category_id' => $category->id, 'difficulty' => 2, 'min_age' => 6, 'max_age' => 12]);
    $adultItems = ContentItem::factory()->count(3)->create(['category_id' => $category->id, 'difficulty' => 9, 'min_age' => 18]);
    $teenItems = ContentItem::factory()->count(3)->create(['category_id' => $category->id, 'difficulty' => 7, 'min_age' => 13, 'max_age' => 17]);
    ContentItem::factory()->wisdomCard()->count(5)->create(['category_id' => $category->id]);
    [$owner, $kid] = frFamily();
    $teen = addMember($owner->family, 15);
    actingAsMember($owner);

    $items = collect(frStart([frPlayer($owner), frPlayer($kid), frPlayer($teen)])->assertCreated()->json('data.items'));
    $contentIds = fn (FamilyMember $member) => SessionItem::query()->whereIn('id', $items->where('member_id', $member->id)->pluck('id'))->pluck('content_item_id')->sort()->values()->all();

    expect($contentIds($kid))->toBe($kidItems->pluck('id')->sort()->values()->all())
        ->and($contentIds($owner))->toBe($adultItems->pluck('id')->sort()->values()->all())
        ->and($contentIds($teen))->toBe($teenItems->pluck('id')->sort()->values()->all());
});

it('prefers the player\'s difficulty range, easier items first, and falls back to the nearest difficulties', function () {
    $category = Category::factory()->create();
    $easy = ContentItem::factory()->count(2)->create(['category_id' => $category->id, 'difficulty' => 2]);
    $harder = ContentItem::factory()->count(2)->create(['category_id' => $category->id, 'difficulty' => 4]);
    $tooHard = ContentItem::factory()->count(2)->create(['category_id' => $category->id, 'difficulty' => 6]);
    $farTooHard = ContentItem::factory()->create(['category_id' => $category->id, 'difficulty' => 10]);
    [$owner, $kid] = frFamily();
    $sibling = addMember($owner->family, 8);
    actingAsMember($owner);

    $round = frStart([frPlayer($kid), frPlayer($sibling)], ['turns_per_player' => 5])->assertCreated()->json('data.round.id');

    $kidItems = PlaySession::query()->where('family_round_id', $round)->where('member_id', $kid->id)->sole()
        ->items()->pluck('content_item_id')->all();
    // Child range 1-4 (default 2): the two easy ones, then the two up to 4, then the nearest (6), never 10.
    expect(array_slice($kidItems, 0, 2))->toEqualCanonicalizing($easy->pluck('id')->all())
        ->and(array_slice($kidItems, 2, 2))->toEqualCanonicalizing($harder->pluck('id')->all())
        ->and($tooHard->pluck('id')->all())->toContain($kidItems[4])
        ->and($kidItems)->not->toContain($farTooHard->id);
});

it('picks least-seen items first', function () {
    $category = Category::factory()->create();
    $items = ContentItem::factory()->count(6)->create(['category_id' => $category->id]);
    [$owner, $kid] = frFamily();
    foreach ($items->take(3) as $item) {
        MemberItemHistory::query()->create(['member_id' => $kid->id, 'content_item_id' => $item->id, 'times_seen' => 2, 'times_correct' => 0, 'last_seen_at' => now()]);
    }
    actingAsMember($owner);

    $round = frStart([frPlayer($owner), frPlayer($kid)])->assertCreated()->json('data.round.id');

    $kidItems = PlaySession::query()->where('family_round_id', $round)->where('member_id', $kid->id)->sole()->items()->pluck('content_item_id')->all();
    expect($kidItems)->toEqualCanonicalizing($items->slice(3)->pluck('id')->values()->all())
        ->and(MemberItemHistory::query()->where('member_id', $kid->id)->whereIn('content_item_id', $kidItems)->pluck('times_seen')->unique()->all())->toBe([1]);
});

it('uses each player\'s locale', function () {
    $category = Category::factory()->create();
    // English originals with their French translations: a French player never gets the original.
    $english = collect(range(1, 3))->map(fn (int $i) => ContentItem::factory()->create(['category_id' => $category->id, 'locale' => 'en', 'translation_group' => "g{$i}"]));
    $french = collect(range(1, 3))->map(fn (int $i) => ContentItem::factory()->create(['category_id' => $category->id, 'locale' => 'fr', 'translation_group' => "g{$i}"]));
    [$owner, $kid] = frFamily();
    $kid->user->update(['locale' => 'fr']);
    actingAsMember($owner);

    $round = frStart([frPlayer($owner), frPlayer($kid)])->assertCreated()->json('data.round.id');
    $ids = fn (FamilyMember $member) => PlaySession::query()->where('family_round_id', $round)->where('member_id', $member->id)->sole()->items()->pluck('content_item_id')->all();

    expect($ids($owner))->toEqualCanonicalizing($english->pluck('id')->all())
        ->and($ids($kid))->toEqualCanonicalizing($french->pluck('id')->all());
});

it('uses the chosen category when the player may play it and it has enough, else Mix', function () {
    $science = frCategory(['sort' => 1], 6);
    $teenOnly = Category::factory()->create(['sort' => 2, 'min_age' => 13]);
    $child = Category::factory()->create(['parent_id' => $teenOnly->id]);
    $teenItems = ContentItem::factory()->count(4)->create(['category_id' => $child->id]);
    [$owner, $kid] = frFamily();
    actingAsMember($owner);

    $response = frStart([frPlayer($owner), frPlayer($kid)], ['category_id' => $teenOnly->id])->assertCreated()
        ->assertJsonPath('data.round.category_id', $teenOnly->id);
    $items = collect($response->json('data.items'));

    // Subtree for the adult; the 9-year-old may not play it, so Mix (the categories they may play).
    expect($items->where('member_id', $owner->id)->pluck('category_id')->unique()->all())->toBe([$child->id])
        ->and($items->where('member_id', $kid->id)->pluck('category_id')->unique()->all())->toBe([$science->id]);

    $sessions = PlaySession::query()->where('family_round_id', $response->json('data.round.id'))->orderBy('round_position')->get();
    expect($sessions[0]->category_id)->toBe($teenOnly->id)
        ->and($sessions[1]->category_id)->toBe($science->id)
        ->and(SessionItem::query()->whereIn('content_item_id', $teenItems->pluck('id'))->count())->toBe(3);

    // Not enough items in the category for five turns: Mix for everyone.
    $items = collect(frStart([frPlayer($owner), frPlayer($kid)], ['category_id' => $teenOnly->id, 'turns_per_player' => 5])->assertCreated()->json('data.items'));
    expect($items->where('member_id', $owner->id)->pluck('category_id')->unique()->sort()->values()->all())
        ->toBe(collect([$science->id, $child->id])->sort()->values()->all());
});

it('spreads a Mix over different top-level categories', function () {
    $roots = collect(range(1, 3))->map(fn (int $sort) => frCategory(['sort' => $sort], 5));
    [$owner, $kid] = frFamily();
    actingAsMember($owner);

    $items = collect(frStart([frPlayer($owner), frPlayer($kid)])->assertCreated()->json('data.items'));

    foreach ([$owner, $kid] as $player) {
        expect($items->where('member_id', $player->id)->pluck('category_id')->sort()->values()->all())
            ->toBe($roots->pluck('id')->sort()->values()->all());
    }
});

it('skips tier-locked categories', function () {
    // Free tier: the first 3 visible top-level categories are unlocked.
    $open = collect(range(1, 3))->map(fn (int $sort) => frCategory(['sort' => $sort], 1));
    frCategory(['sort' => 10], 10);
    [$owner, $kid] = frFamily('free');
    actingAsMember($owner);

    $items = collect(frStart([frPlayer($owner), frPlayer($kid)])->assertCreated()->json('data.items'));

    expect($items->pluck('category_id')->unique()->sort()->values()->all())->toBe($open->pluck('id')->sort()->values()->all());
});

it('answers round_content_unavailable with the member_id of the first player without enough questions', function () {
    $category = Category::factory()->create();
    ContentItem::factory()->count(5)->create(['category_id' => $category->id, 'min_age' => 18]);
    ContentItem::factory()->count(2)->create(['category_id' => $category->id, 'max_age' => 12]);
    ContentItem::factory()->wisdomCard()->count(5)->create(['category_id' => $category->id]);
    [$owner, $kid] = frFamily();
    $teen = addMember($owner->family, 15);
    actingAsMember($owner);

    frStart([frPlayer($owner), frPlayer($teen), frPlayer($kid)])->assertStatus(409)
        ->assertJsonPath('code', 'round_content_unavailable')
        ->assertJsonPath('member_id', $teen->id);
    frNothingCreated();

    // Two kid items are not enough for three turns.
    frStart([frPlayer($owner), frPlayer($kid)])->assertStatus(409)
        ->assertJsonPath('member_id', $kid->id);
});

// -------------------------------------------------------------------------------------------
// Playing
// -------------------------------------------------------------------------------------------

it('plays the turns round-robin in the order sent', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    $teen = addMember($owner->family, 15);
    actingAsMember($owner);
    $roundId = frStart([frPlayer($kid), frPlayer($owner), frPlayer($teen)])->assertCreated()->json('data.round.id');
    $order = [$kid->id, $owner->id, $teen->id];

    $turns = frTurns($roundId);
    expect(array_column($turns, 'member_id'))->toBe([...$order, ...$order, ...$order]);

    foreach ($turns as $index => $turn) {
        $current = $this->getJson("/api/v1/family-rounds/{$roundId}")->json('data.round.current_turn');
        expect($current)->toBe(['member_id' => $turn['member_id'], 'round_item_id' => $turn['id'], 'turn' => $index + 1, 'of' => 9]);

        $result = frAnswerItem($roundId, $turn['id'], $index % 2 === 0)->assertOk();
        expect($result->json('data.is_correct'))->toBe($index % 2 === 0)
            ->and($result->json('data.points_awarded'))->toBe($index % 2 === 0 ? 1 : 0)
            ->and($result->json('data.correct_response'))->toBe(['choice_id' => 'a'])
            ->and($result->json('data.explanation'))->toBe('Because.');
    }

    $round = $this->getJson("/api/v1/family-rounds/{$roundId}")->json('data.round');
    expect($round['status'])->toBe('completed')
        ->and($round['current_turn'])->toBeNull()
        ->and($round['completed_at'])->not->toBeNull()
        ->and(collect($round['players'])->map(fn ($p) => [$p['member_id'], $p['answered'], $p['correct'], $p['points']])->all())->toBe([
            [$kid->id, 3, 2, 2],     // turns 1, 4, 7
            [$owner->id, 3, 1, 1],   // turns 2, 5, 8
            [$teen->id, 3, 2, 2],    // turns 3, 6, 9
        ]);
});

it('returns the answer with the updated round and marks the item answered', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');
    $first = frTurns($roundId)[0]['id'];

    $response = frAnswerItem($roundId, $first, true)->assertOk();
    expect(array_keys($response->json('data')))->toBe(['is_correct', 'correct_response', 'explanation', 'points_awarded', 'round'])
        ->and($response->json('data.round.current_turn.turn'))->toBe(2)
        ->and($response->json('data.round.current_turn.member_id'))->toBe($kid->id)
        ->and($response->json('data.round.players.0'))->toMatchArray(['answered' => 1, 'correct' => 1, 'points' => 1]);

    $item = collect($this->getJson("/api/v1/family-rounds/{$roundId}")->json('data.items'))->firstWhere('id', $first);
    expect($item['answered'])->toBeTrue()->and($item['is_correct'])->toBeTrue();
});

it('lets only the starter see, answer or abandon a round', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');
    $first = frTurns($roundId)[0]['id'];

    actingAsMember($kid);
    $this->getJson("/api/v1/family-rounds/{$roundId}")->assertNotFound()->assertJsonPath('code', 'not_found');
    frAnswerItem($roundId, $first)->assertNotFound();
    $this->postJson("/api/v1/family-rounds/{$roundId}/abandon")->assertNotFound();
    $this->getJson('/api/v1/family-rounds/current')->assertOk()->assertJsonPath('data', null);
    $this->getJson('/api/v1/family-rounds/999999')->assertNotFound();

    expect(SessionItem::query()->whereNotNull('answered_at')->count())->toBe(0);
});

it('answers round_turn_mismatch for any item but the current turn', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');
    $turns = frTurns($roundId);

    frAnswerItem($roundId, $turns[1]['id'])->assertStatus(409)->assertJsonPath('code', 'round_turn_mismatch');
    frAnswerItem($roundId, $turns[0]['id'])->assertOk();
    frAnswerItem($roundId, $turns[0]['id'])->assertStatus(409)->assertJsonPath('code', 'round_turn_mismatch');

    // An item of another session is not part of the round.
    $normal = frCategory();
    $sessionId = $this->postJson('/api/v1/play/sessions', ['category_id' => $normal->id])->assertCreated()->json('data.session.id');
    $foreign = SessionItem::query()->where('play_session_id', $sessionId)->value('id');
    frAnswerItem($roundId, $foreign)->assertUnprocessable()->assertJsonValidationErrors('round_item_id');
    $this->postJson("/api/v1/family-rounds/{$roundId}/answers", ['response' => ['choice_id' => 'a']])
        ->assertUnprocessable()->assertJsonValidationErrors('round_item_id');

    expect(SessionItem::query()->whereNotNull('answered_at')->count())->toBe(1);
});

it('does not count a malformed response', function () {
    frCategory();
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');
    $first = frTurns($roundId)[0]['id'];

    $this->postJson("/api/v1/family-rounds/{$roundId}/answers", ['round_item_id' => $first, 'response' => ['choice_id' => 'z']])
        ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('response.choice_id');
    $this->postJson("/api/v1/family-rounds/{$roundId}/answers", ['round_item_id' => $first])
        ->assertUnprocessable()->assertJsonValidationErrors('response');

    expect(SessionItem::query()->whereNotNull('answered_at')->count())->toBe(0)
        ->and(PointEntry::query()->count())->toBe(0)
        ->and(PlaySession::query()->sum('mistakes'))->toEqual(0)
        ->and($this->getJson("/api/v1/family-rounds/{$roundId}")->json('data.round.current_turn.round_item_id'))->toBe($first);
});

it('puts every player\'s points in their own ledger, streak, leaderboard and goals', function () {
    $this->travelTo(now()->setDate(2026, 12, 16)->setTime(12, 0));
    $category = frCategory([], 10);
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $plan = $this->postJson('/api/v1/goals', [
        'name' => 'Pizza Friday', 'mode' => 'cooperation', 'period_type' => 'weekly', 'target_points' => 20,
        'reward_text' => 'Pizza night!', 'starts_on' => now()->toDateString(), 'category_ids' => [$category->id],
    ])->assertCreated()->json('data.id');
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');

    foreach (range(1, 6) as $turn) {
        // Mom gets everything right, Sam gets two of three.
        frAnswer($roundId, $turn !== 6)->assertOk();
    }

    $sessions = PlaySession::query()->where('family_round_id', $roundId)->get()->keyBy('member_id');
    expect(PointEntry::query()->where('member_id', $owner->id)->sum('amount'))->toEqual(3)
        ->and(PointEntry::query()->where('member_id', $kid->id)->sum('amount'))->toEqual(2)
        ->and(PointEntry::query()->where('member_id', $kid->id)->pluck('play_session_id')->unique()->all())->toBe([$sessions[$kid->id]->id])
        ->and(PointEntry::query()->where('member_id', $kid->id)->pluck('category_id')->unique()->all())->toBe([$category->id])
        ->and(Streak::query()->where('member_id', $kid->id)->value('current'))->toBe(1)
        ->and(Streak::query()->where('member_id', $owner->id)->value('current'))->toBe(1)
        ->and(MemberItemHistory::query()->where('member_id', $kid->id)->sum('times_correct'))->toEqual(2);

    $entries = collect($this->getJson('/api/v1/family/leaderboard')->assertOk()->json('data.entries'))->keyBy('member_id');
    expect($entries[$owner->id]['points'])->toBe(3)->and($entries[$kid->id]['points'])->toBe(2);
    $this->getJson("/api/v1/goals/{$plan}")->assertOk()->assertJsonPath('data.current_period.team_total', 5);

    actingAsMember($kid);
    $this->getJson('/api/v1/me/stats')->assertOk()->assertJsonPath('data.points_total', 2);
});

it('completes the round and every session after the last turn, never failing them', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');

    foreach (range(1, 5) as $turn) {
        frAnswer($roundId, false)->assertOk()->assertJsonPath('data.round.status', 'active');
    }

    frAnswer($roundId, false)->assertOk()
        ->assertJsonPath('data.round.status', 'completed')
        ->assertJsonPath('data.round.current_turn', null);

    $round = FamilyRound::query()->findOrFail($roundId);
    $sessions = PlaySession::query()->where('family_round_id', $roundId)->get();
    expect($round->status)->toBe('completed')
        ->and($round->completed_at)->not->toBeNull()
        ->and($sessions->pluck('status')->unique()->all())->toBe(['completed'])
        ->and($sessions->pluck('mistakes')->all())->toBe([3, 3])
        ->and($sessions->every(fn (PlaySession $s) => $s->completed_at !== null))->toBeTrue();

    frAnswerItem($roundId, frTurns($roundId)[0]['id'])->assertStatus(409)->assertJsonPath('code', 'round_not_active');
    $this->postJson("/api/v1/family-rounds/{$roundId}/abandon")->assertStatus(409)->assertJsonPath('code', 'round_not_active');
    $this->getJson('/api/v1/family-rounds/current')->assertJsonPath('data', null);
    $this->getJson("/api/v1/family-rounds/{$roundId}")->assertOk()->assertJsonPath('data.round.status', 'completed');
});

it('abandons a round and keeps the points already earned', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');
    frAnswer($roundId)->assertOk();
    frAnswer($roundId)->assertOk();

    $this->postJson("/api/v1/family-rounds/{$roundId}/abandon")->assertOk()
        ->assertJsonPath('data.id', $roundId)
        ->assertJsonPath('data.status', 'abandoned')
        ->assertJsonPath('data.current_turn', null)
        ->assertJsonPath('data.players.0.points', 1)
        ->assertJsonPath('data.players.1.points', 1)
        ->assertJsonMissingPath('data.items');

    expect(PlaySession::query()->where('family_round_id', $roundId)->pluck('status')->unique()->all())->toBe(['abandoned'])
        ->and(PointEntry::query()->sum('amount'))->toEqual(2);

    frAnswer($roundId)->assertStatus(409)->assertJsonPath('code', 'round_not_active');
    $this->postJson("/api/v1/family-rounds/{$roundId}/abandon")->assertStatus(409)->assertJsonPath('code', 'round_not_active');
});

// -------------------------------------------------------------------------------------------
// Round sessions and the normal play endpoints
// -------------------------------------------------------------------------------------------

it('abandons my previous round when I start a new one, but nobody\'s normal games', function () {
    $category = frCategory([], 10);
    [$owner, $kid] = frFamily();
    $teen = addMember($owner->family, 15);

    actingAsMember($kid);
    $kidGame = $this->postJson('/api/v1/play/sessions', ['category_id' => $category->id])->assertCreated()->json('data.session.id');
    actingAsMember($teen);
    $teensRound = frStart([frPlayer($teen), frPlayer($kid)])->assertCreated()->json('data.round.id');

    actingAsMember($owner);
    $ownerGame = $this->postJson('/api/v1/play/sessions', ['category_id' => $category->id])->assertCreated()->json('data.session.id');
    $first = frStart([frPlayer($owner), frPlayer($kid)])->assertCreated()->json('data.round.id');
    $second = frStart([frPlayer($owner), frPlayer($kid)])->assertCreated()->json('data.round.id');

    expect(FamilyRound::query()->find($first)->status)->toBe('abandoned')
        ->and(PlaySession::query()->where('family_round_id', $first)->pluck('status')->unique()->all())->toBe(['abandoned'])
        ->and(FamilyRound::query()->find($second)->status)->toBe('active')
        ->and(FamilyRound::query()->find($teensRound)->status)->toBe('active')
        ->and(PlaySession::query()->where('family_round_id', $teensRound)->pluck('status')->unique()->all())->toBe(['active'])
        ->and(PlaySession::query()->find($kidGame)->status)->toBe('active')
        ->and(PlaySession::query()->find($ownerGame)->status)->toBe('active');

    // And a normal game never abandons a round session.
    actingAsMember($kid);
    $this->postJson('/api/v1/play/sessions', ['category_id' => $category->id])->assertCreated();
    expect(PlaySession::query()->find($kidGame)->status)->toBe('abandoned')
        ->and(PlaySession::query()->where('family_round_id', $second)->pluck('status')->unique()->all())->toBe(['active'])
        ->and(PlaySession::query()->where('family_round_id', $teensRound)->pluck('status')->unique()->all())->toBe(['active']);

    $this->postJson('/api/v1/play/sessions', ['mode' => 'warmup']);
    expect(PlaySession::query()->where('family_round_id', $second)->pluck('status')->unique()->all())->toBe(['active']);
});

it('hides round sessions from the normal play endpoints', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');
    $kidSession = PlaySession::query()->where('family_round_id', $roundId)->where('member_id', $kid->id)->sole();
    $ownerSession = PlaySession::query()->where('family_round_id', $roundId)->where('member_id', $owner->id)->sole();
    $kidItem = $kidSession->items()->value('id');

    foreach ([[$owner, $ownerSession], [$kid, $kidSession]] as [$member, $session]) {
        actingAsMember($member);
        $item = SessionItem::query()->where('play_session_id', $session->id)->value('id');

        $this->getJson("/api/v1/play/sessions/{$session->id}")->assertNotFound();
        $this->postJson("/api/v1/play/sessions/{$session->id}/answers", ['session_item_id' => $item, 'response' => ['choice_id' => 'a']])->assertNotFound();
        $this->postJson("/api/v1/play/sessions/{$session->id}/abandon")->assertNotFound();
        $this->postJson("/api/v1/play/sessions/{$session->id}/second-chance", ['method' => 'free'])->assertNotFound();
        $this->postJson("/api/v1/play/sessions/{$session->id}/redemption")->assertNotFound();
        $this->getJson('/api/v1/play/sessions/current')->assertOk()->assertJsonPath('data', null);
    }

    expect(SessionItem::query()->whereNotNull('answered_at')->count())->toBe(0)
        ->and($kidSession->fresh()->status)->toBe('active')
        ->and($kidItem)->not->toBeNull();

    // `current` still finds the member's own normal game.
    $category = Category::query()->firstOrFail();
    $normal = $this->postJson('/api/v1/play/sessions', ['category_id' => $category->id])->assertCreated()->json('data.session.id');
    $this->getJson('/api/v1/play/sessions/current')->assertJsonPath('data.session.id', $normal);
});

it('sends no family_activity push for round sessions', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');
    Queue::fake();

    foreach (range(1, 6) as $turn) {
        frAnswer($roundId)->assertOk();
    }

    expect(PlaySession::query()->where('family_round_id', $roundId)->pluck('status')->unique()->all())->toBe(['completed']);
    Queue::assertNotPushed(CallQueuedListener::class, fn (CallQueuedListener $job) => $job->class === NotifyFamilyActivity::class);

    // A normal game still notifies.
    $session = $this->postJson('/api/v1/play/sessions', ['category_id' => Category::query()->value('id')])->json('data.session.id');
    foreach (range(1, 10) as $answer) {
        $item = SessionItem::query()->where('play_session_id', $session)->whereNull('answered_at')->orderBy('position')->value('id');
        $this->postJson("/api/v1/play/sessions/{$session}/answers", ['session_item_id' => $item, 'response' => ['choice_id' => 'a']])->assertOk();
    }
    Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job) => $job->class === NotifyFamilyActivity::class);
    expect(app(NotifyFamilyActivity::class)->shouldQueue(new SessionCompleted(1, $owner->family_id, $owner->id, 3, true)))->toBeFalse();
});

it('counts a completed round as the player\'s first game', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    actingAsMember($kid);
    expect($this->getJson('/api/v1/me/onboarding')->json('data.steps.first_game'))->toBeNull();

    actingAsMember($owner);
    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');
    foreach (range(1, 6) as $turn) {
        frAnswer($roundId, false)->assertOk();
    }

    actingAsMember($kid);
    expect($this->getJson('/api/v1/me/onboarding')->json('data.steps.first_game'))->not->toBeNull();
    $this->postJson('/api/v1/play/sessions', ['mode' => 'warmup'])->assertStatus(409)->assertJsonPath('code', 'warmup_unavailable');
});

// -------------------------------------------------------------------------------------------
// Current round and the hourly job
// -------------------------------------------------------------------------------------------

it('returns my latest active round as the current one', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    actingAsMember($owner);
    $this->getJson('/api/v1/family-rounds/current')->assertOk()->assertJsonPath('data', null);

    $roundId = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');
    frAnswer($roundId)->assertOk();

    $this->getJson('/api/v1/family-rounds/current')->assertOk()
        ->assertJsonPath('data.round.id', $roundId)
        ->assertJsonPath('data.round.current_turn.turn', 2)
        ->assertJsonCount(6, 'data.items')
        ->assertJsonPath('data.items.0.answered', true)
        ->assertJsonPath('data.items.0.is_correct', true);

    $this->postJson("/api/v1/family-rounds/{$roundId}/abandon")->assertOk();
    $this->getJson('/api/v1/family-rounds/current')->assertJsonPath('data', null);
});

it('abandons rounds with no answer for 24 hours, with their sessions, in the hourly job', function () {
    frCategory([], 20);
    [$owner, $kid] = frFamily();
    $teen = addMember($owner->family, 15);
    actingAsMember($owner);
    $idle = frStart([frPlayer($owner), frPlayer($kid)])->json('data.round.id');
    frAnswer($idle)->assertOk();
    actingAsMember($teen);
    $busy = frStart([frPlayer($teen), frPlayer($kid)])->json('data.round.id');

    $this->travel(20)->hours();
    frAnswer($busy)->assertOk();
    $this->travel(5)->hours();

    // 25 h after the start: the busy round's sessions are older than 24 h, but the round is not idle.
    expect(app(AbandonIdleSessions::class)->handle())->toBe(2);

    expect(FamilyRound::query()->find($idle)->status)->toBe('abandoned')
        ->and(PlaySession::query()->where('family_round_id', $idle)->pluck('status')->unique()->all())->toBe(['abandoned'])
        ->and(FamilyRound::query()->find($busy)->status)->toBe('active')
        ->and(PlaySession::query()->where('family_round_id', $busy)->pluck('status')->unique()->all())->toBe(['active'])
        ->and(PointEntry::query()->count())->toBe(2);

    $this->travel(20)->hours();
    $this->artisan('play:abandon-idle-sessions')->expectsOutput('Abandoned 2 idle session(s).')->assertSuccessful();
    expect(FamilyRound::query()->find($busy)->status)->toBe('abandoned');
});

it('abandons a stale round session left without its round like a normal session', function () {
    [$owner] = frFamily();
    $category = Category::factory()->create();
    $orphan = PlaySession::query()->create([
        'family_id' => $owner->family_id, 'member_id' => $owner->id, 'category_id' => $category->id,
        'mode' => PlaySession::MODE_FAMILY_ROUND, 'family_round_id' => null, 'target_points' => 3, 'blunder_cap' => 3,
        'mistakes' => 0, 'points' => 0, 'second_chances_used' => 0, 'redemption_failed' => false,
        'status' => PlaySession::STATUS_ACTIVE, 'started_at' => now()->subDays(2),
    ]);
    FamilyRound::factory()->startedBy($owner)->create(['last_activity_at' => now()->subDays(2)]);

    expect(app(AbandonIdleSessions::class)->handle())->toBe(1)
        ->and($orphan->fresh()->status)->toBe('abandoned')
        ->and(FamilyRound::query()->sole()->status)->toBe('abandoned');
});

// -------------------------------------------------------------------------------------------
// Themes and query counts
// -------------------------------------------------------------------------------------------

it('shows each player\'s unlocked world, else their default theme', function () {
    frCategory([], 10);
    [$owner, $kid] = frFamily();
    $teen = addMember($owner->family, 15);
    $kid->update(['accessibility' => ['theme' => 'jungle']]);
    earnPoints($kid, 60);
    $teen->update(['accessibility' => ['theme' => 'space']]);
    actingAsMember($owner);

    $players = frStart([frPlayer($owner), frPlayer($kid), frPlayer($teen)])->assertCreated()->json('data.round.players');

    expect(array_column($players, 'theme'))->toBe(['modern', 'jungle', 'sleek']);
});

it('starts, shows and answers with a constant number of queries for 2 or 6 players', function () {
    collect(range(1, 3))->each(fn (int $sort) => frCategory(['sort' => $sort], 15));
    [$owner, $kid] = frFamily();
    $dad = setProfilePin(addMember($owner->family, 42), '8642');
    $others = collect([9, 14, 16])->map(fn (int $age) => addMember($owner->family, $age));
    actingAsMember($owner);
    frStart([frPlayer($owner), frPlayer($kid)])->assertCreated(); // warms the policy and category caches

    $count = function (callable $request): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $two = [frPlayer($owner), frPlayer($dad, '8642')];
    $six = [...$two, frPlayer($kid), ...$others->map(fn ($m) => frPlayer($m))->all()];

    $startTwo = $count(fn () => frStart($two)->assertCreated());
    $roundTwo = FamilyRound::query()->latest('id')->value('id');
    $startSix = $count(fn () => frStart($six)->assertCreated()->assertJsonCount(18, 'data.items'));
    $roundSix = FamilyRound::query()->latest('id')->value('id');
    expect($startSix)->toBe($startTwo);

    $showTwo = $count(fn () => $this->getJson("/api/v1/family-rounds/{$roundTwo}")->assertOk());
    $showSix = $count(fn () => $this->getJson("/api/v1/family-rounds/{$roundSix}")->assertOk());
    expect($showSix)->toBe($showTwo);

    // Every player answers once first (the first answer of the day also starts a player's streak).
    foreach (range(1, 6) as $turn) {
        frAnswer($roundSix)->assertOk();
    }
    $seventh = frTurns($roundSix)[6]['id']; // Mom again
    $answerSix = $count(fn () => frAnswerItem($roundSix, $seventh)->assertOk());

    expect(FamilyRound::query()->find($roundTwo)->status)->toBe('abandoned');
    $round = frStart($two)->assertCreated()->json('data.round.id');
    $first = frTurns($round)[0]['id'];
    $answerTwo = $count(fn () => frAnswerItem($round, $first)->assertOk());

    expect($answerSix)->toBe($answerTwo);
});
