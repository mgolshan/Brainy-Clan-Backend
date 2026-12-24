<?php

use App\Modules\Content\Models\Category;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Family\Actions\SignInOnSharedDevice;
use App\Modules\Family\Models\Family;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use App\Modules\Lessons\Actions\PickFeaturedLesson;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Models\LessonScene;
use App\Modules\Play\Models\PlaySession;
use App\Modules\Play\Models\SessionItem;
use App\Modules\Policy\Models\Setting;
use App\Modules\Scoring\Models\PointEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Watch & Learn lessons (docs/API.md "Lessons"): categories, lessons, detail, featured, lesson
 * play sessions, the family view, plan locks, locales and constant queries.
 */
beforeEach(function () {
    config(['lessons.media.cdn_url' => 'https://cdn.test']);
});

/**
 * A lesson category with `$lessons` published lessons, each with 2 scenes and 3 questions (en + fr).
 *
 * @param  array<string, mixed>  $attributes
 */
function lsCategory(int $lessons = 1, int $sort = 0, array $attributes = []): LessonCategory
{
    $category = LessonCategory::factory()->create(['sort' => $sort, ...$attributes]);

    for ($i = 1; $i <= $lessons; $i++) {
        Lesson::factory()->inCategory($category)->withScenes()->withQuestions()->create(['sort' => $i]);
    }

    return $category;
}

function lsLesson(?LessonCategory $category = null, array $attributes = [], int $questions = 3): Lesson
{
    return Lesson::factory()->inCategory($category ?? LessonCategory::factory()->create())
        ->withScenes()->withQuestions($questions)->create($attributes);
}

function lsAs(string $tier = Family::TIER_FREE, int $age = 40, string $locale = 'en'): FamilyMember
{
    $owner = familyOwner(['tier' => $tier], $age);
    $owner->user->forceFill(['locale' => $locale])->save();
    actingAsMember($owner);

    return $owner;
}

function lsStart(Lesson $lesson): TestResponse
{
    return test()->postJson("/api/v1/lessons/{$lesson->id}/start");
}

/**
 * Answers every unanswered item of the session: right ("a") for the first `$right`, wrong after.
 */
function lsAnswerAll(int $sessionId, int $right): TestResponse
{
    $response = null;
    $items = SessionItem::query()->where('play_session_id', $sessionId)->whereNull('answered_at')->orderBy('position')->get();

    foreach ($items as $index => $item) {
        $response = test()->postJson("/api/v1/play/sessions/{$sessionId}/answers", [
            'session_item_id' => $item->id,
            'response' => ['choice_id' => $index < $right ? 'a' : 'b'],
            'time_ms' => 1000,
        ])->assertOk();
    }

    return $response;
}

// ---------------------------------------------------------------------------------------------
// GET /lesson-categories, GET /lesson-categories/{category}/lessons
// ---------------------------------------------------------------------------------------------

it('lists active categories with visible lessons, the first two open on the free plan', function () {
    $health = lsCategory(2, 1, ['slug' => 'health-body', 'name' => ['en' => 'Health & body', 'fr' => 'Santé et corps'], 'icon' => 'heart']);
    $animals = lsCategory(1, 2);
    $science = lsCategory(1, 3);
    lsCategory(1, 4, ['is_active' => false]);
    LessonCategory::factory()->create(['sort' => 5]); // no lessons
    $draftOnly = LessonCategory::factory()->create(['sort' => 6]);
    Lesson::factory()->inCategory($draftOnly)->draft()->create();
    lsAs();

    $this->getJson('/api/v1/lesson-categories')->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0', [
            'id' => $health->id, 'slug' => 'health-body', 'name' => 'Health & body', 'icon' => 'heart',
            'sort' => 1, 'lesson_count' => 2, 'completed_count' => 0, 'is_locked' => false,
        ])
        ->assertJsonPath('data.1.id', $animals->id)
        ->assertJsonPath('data.1.is_locked', false)
        ->assertJsonPath('data.2.id', $science->id)
        ->assertJsonPath('data.2.is_locked', true);
});

it('opens every category and lesson on paid plans', function (string $tier) {
    lsCategory(5, 1);
    lsCategory(1, 2);
    $third = lsCategory(1, 3);
    lsAs($tier);

    $this->getJson('/api/v1/lesson-categories')->assertOk()->assertJsonPath('data.2.is_locked', false);
    $this->getJson('/api/v1/lesson-categories/'.LessonCategory::query()->orderBy('sort')->value('id').'/lessons')->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('data.4.is_locked', false);
    $this->getJson("/api/v1/lesson-categories/{$third->id}/lessons")->assertJsonPath('data.0.is_locked', false);
})->with(['family', 'big_clan', 'classroom']);

it('locks lessons past three per category and every lesson of a locked category on the free plan', function () {
    $first = lsCategory(4, 1);
    lsCategory(1, 2);
    $locked = lsCategory(2, 3);
    lsAs();

    $this->getJson("/api/v1/lesson-categories/{$first->id}/lessons")->assertOk()
        ->assertJsonCount(4, 'data')
        ->assertJsonPath('data.0.is_locked', false)
        ->assertJsonPath('data.2.is_locked', false)
        ->assertJsonPath('data.3.is_locked', true);

    $this->getJson("/api/v1/lesson-categories/{$locked->id}/lessons")->assertOk()
        ->assertJsonPath('data.0.is_locked', true)
        ->assertJsonPath('data.1.is_locked', true);
});

it('follows the tier settings when an admin edits the lesson limits', function () {
    Setting::query()->where('key', 'lessons.max_categories')->where('scope_id', 'free')->update(['value' => json_encode(1)]);
    Setting::query()->where('key', 'lessons.max_lessons_per_category')->where('scope_id', 'free')->update(['value' => json_encode(null)]);
    $first = lsCategory(5, 1);
    lsCategory(1, 2);
    lsAs();

    $this->getJson('/api/v1/lesson-categories')->assertJsonPath('data.1.is_locked', true);
    $this->getJson("/api/v1/lesson-categories/{$first->id}/lessons")->assertJsonPath('data.4.is_locked', false);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.policy.lessons', ['max_categories' => 1, 'max_lessons_per_category' => null]);
});

it('sends the lesson limits in the policy', function (string $tier, ?int $categories, ?int $perCategory) {
    lsAs($tier);

    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.policy.lessons', ['max_categories' => $categories, 'max_lessons_per_category' => $perCategory]);
})->with([
    ['free', 2, 3],
    ['family', null, null],
    ['big_clan', null, null],
    ['classroom', null, null],
]);

it('returns the lesson list item shape with CDN thumbnails, sorted by sort then id', function () {
    $category = LessonCategory::factory()->create();
    $b = lsLesson($category, ['sort' => 2, 'slug' => 'b-lesson', 'title' => ['en' => 'B', 'fr' => 'B fr'], 'summary' => ['en' => 'Sum', 'fr' => 'Rés']]);
    $a = lsLesson($category, ['sort' => 1, 'thumbnail_path' => 'lessons/x/thumb-abc.webp']);
    lsAs();

    $response = $this->getJson("/api/v1/lesson-categories/{$category->id}/lessons")->assertOk();
    $firstScene = $b->scenes()->orderBy('position')->first();

    expect(array_keys($response->json('data.0')))->toBe(['id', 'slug', 'category_id', 'title', 'summary', 'duration_seconds', 'thumbnail_url', 'question_count', 'is_locked', 'completed', 'best_score'])
        ->and($response->json('data.0.id'))->toBe($a->id)
        ->and($response->json('data.0.thumbnail_url'))->toBe('https://cdn.test/lessons/x/thumb-abc.webp')
        ->and($response->json('data.1'))->toBe([
            'id' => $b->id, 'slug' => 'b-lesson', 'category_id' => $category->id, 'title' => 'B', 'summary' => 'Sum',
            // 2 scenes × (4000 ms narration + 600 ms pause)
            'duration_seconds' => 9,
            'thumbnail_url' => 'https://cdn.test/'.$firstScene->image_path,
            'question_count' => 3, 'is_locked' => false, 'completed' => false, 'best_score' => null,
        ]);
});

it('hides lessons outside the member\'s age and 404s for an inactive or empty category', function () {
    $category = LessonCategory::factory()->create();
    lsLesson($category, ['min_age' => 10]);
    $fits = lsLesson($category, ['max_age' => 9]);
    $inactive = lsCategory(1, 2, ['is_active' => false]);
    $older = lsCategory(1, 3, ['min_age' => 13]);
    lsAs(Family::TIER_FAMILY, 8);

    $this->getJson("/api/v1/lesson-categories/{$category->id}/lessons")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $fits->id);
    $this->getJson("/api/v1/lesson-categories/{$inactive->id}/lessons")->assertNotFound();
    $this->getJson("/api/v1/lesson-categories/{$older->id}/lessons")->assertNotFound();
    $this->getJson('/api/v1/lesson-categories/999999/lessons')->assertNotFound();
});

it('never hides a lesson from members older than its max_age (a recommendation only)', function () {
    $category = LessonCategory::factory()->create(['max_age' => 10]);
    $kids = lsLesson($category, ['min_age' => 4, 'max_age' => 10]);
    lsAs(Family::TIER_FAMILY, 40);

    $this->getJson('/api/v1/lesson-categories')->assertOk()->assertJsonPath('data.0.id', $category->id);
    $this->getJson("/api/v1/lesson-categories/{$category->id}/lessons")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $kids->id);
    $this->getJson("/api/v1/lessons/{$kids->id}")->assertOk();
});

it('resolves strings to the member\'s locale with an English fallback', function () {
    $category = LessonCategory::factory()->create(['name' => ['en' => 'Animals', 'fr' => 'Animaux']]);
    $lesson = lsLesson($category, ['title' => ['en' => 'Cats', 'fr' => 'Les chats'], 'summary' => ['en' => 'About cats']]);
    lsAs(locale: 'fr');

    $this->getJson('/api/v1/lesson-categories')->assertJsonPath('data.0.name', 'Animaux');
    $this->getJson("/api/v1/lesson-categories/{$category->id}/lessons")
        ->assertJsonPath('data.0.title', 'Les chats')
        ->assertJsonPath('data.0.summary', 'About cats')
        // 2 scenes × (4500 ms French narration + 600 ms pause)
        ->assertJsonPath('data.0.duration_seconds', 10);
    expect($lesson->id)->toBeInt();
});

it('needs a family', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/v1/lesson-categories')->assertStatus(409)->assertJsonPath('code', 'no_family');
});

// ---------------------------------------------------------------------------------------------
// GET /lessons/{lesson}
// ---------------------------------------------------------------------------------------------

it('returns a lesson with its scenes in the member\'s locale, media from the CDN', function () {
    $lesson = lsLesson();
    LessonScene::query()->where('lesson_id', $lesson->id)->where('position', 2)->update([
        'caption' => json_encode(['en' => 'Only English']),
        'image_alt' => json_encode(['en' => 'Alt']),
        'audio_paths' => json_encode(['en' => 'lessons/u/s2-en-aaa.mp3']),
        'audio_durations_ms' => json_encode(['en' => 2000]),
        'motion' => 'pan_left',
    ]);
    lsAs(locale: 'fr');

    $response = $this->getJson("/api/v1/lessons/{$lesson->id}")->assertOk();
    $first = $lesson->scenes()->where('position', 1)->firstOrFail();

    expect($response->json('data.lesson.id'))->toBe($lesson->id)
        ->and($response->json('data.scenes'))->toHaveCount(2)
        ->and($response->json('data.scenes.0'))->toBe([
            'position' => 1,
            'image_url' => 'https://cdn.test/'.$first->image_path,
            'image_alt' => 'Une image',
            'caption' => 'Voici une scène.',
            'audio_url' => 'https://cdn.test/'.$first->audio_paths['fr'],
            'duration_ms' => 4500 + LessonScene::NARRATION_PAUSE_MS,
            'motion' => 'zoom_in',
        ])
        // No French caption: the English caption and its English narration.
        ->and($response->json('data.scenes.1.caption'))->toBe('Only English')
        ->and($response->json('data.scenes.1.audio_url'))->toBe('https://cdn.test/lessons/u/s2-en-aaa.mp3')
        ->and($response->json('data.scenes.1.duration_ms'))->toBe(2000 + LessonScene::NARRATION_PAUSE_MS)
        ->and($response->json('data.scenes.1.motion'))->toBe('pan_left');
});

it('shows the caption for a reading-time estimate when a scene has no narration', function () {
    $lesson = Lesson::factory()->create();
    LessonScene::factory()->withoutAudio()->create(['lesson_id' => $lesson->id, 'position' => 1, 'caption' => ['en' => str_repeat('word ', 20)]]);
    lsAs();

    $this->getJson("/api/v1/lessons/{$lesson->id}")->assertOk()
        ->assertJsonPath('data.scenes.0.audio_url', null)
        ->assertJsonPath('data.scenes.0.duration_ms', 20 * LessonScene::READING_MS_PER_WORD);
});

it('answers 403 lesson_locked with the lesson but no scenes for a locked lesson', function () {
    $category = lsCategory(4, 1);
    $locked = $category->lessons()->orderBy('sort')->get()->last();
    lsAs();

    $response = $this->getJson("/api/v1/lessons/{$locked->id}")->assertForbidden()
        ->assertJsonPath('code', 'lesson_locked')
        ->assertJsonPath('lesson.id', $locked->id)
        ->assertJsonPath('lesson.is_locked', true);

    expect($response->json())->not->toHaveKey('scenes');
    lsStart($locked)->assertForbidden()->assertJsonPath('code', 'lesson_locked')->assertJsonPath('lesson.id', $locked->id);
});

it('404s for a lesson the member cannot see', function () {
    $draft = Lesson::factory()->draft()->withScenes()->create();
    $tooOld = lsLesson(attributes: ['min_age' => 50]);
    lsAs();

    $this->getJson("/api/v1/lessons/{$draft->id}")->assertNotFound();
    $this->getJson("/api/v1/lessons/{$tooOld->id}")->assertNotFound();
    lsStart($draft)->assertNotFound();
});

// ---------------------------------------------------------------------------------------------
// POST /lessons/{lesson}/start and answering
// ---------------------------------------------------------------------------------------------

it('starts the questions as a lesson session in the member\'s locale, in question order', function () {
    $lesson = lsLesson();
    // Question 2 has no French version: its English one is used.
    ContentItem::query()->where('lesson_id', $lesson->id)->where('lesson_position', 2)->where('locale', 'fr')->delete();
    // A draft question is never asked.
    ContentItem::factory()->draft()->create(['lesson_id' => $lesson->id, 'lesson_position' => 4, 'category_id' => $lesson->category->content_category_id]);
    lsAs(locale: 'fr');

    $response = lsStart($lesson)->assertCreated();

    expect($response->json('data.session'))->toMatchArray([
        'mode' => 'lesson', 'lesson_id' => $lesson->id, 'practice' => false, 'status' => 'active',
        'target_points' => 3, 'blunder_cap' => null, 'category_id' => $lesson->category->content_category_id,
    ])
        ->and(collect($response->json('data.items'))->pluck('type')->unique()->all())->toBe(['multiple_choice'])
        ->and(collect($response->json('data.items'))->pluck('payload.question')->all())->toBe(['Question 1 (fr)?', 'Question 2 (en)?', 'Question 3 (fr)?']);
});

it('completes after the last answer whatever the mistakes, with points on the first completion only', function () {
    $lesson = lsLesson();
    $owner = lsAs();

    $first = lsStart($lesson)->assertCreated()->json('data.session.id');
    $last = lsAnswerAll($first, 1);

    $last->assertJsonPath('data.session.status', 'completed')
        ->assertJsonPath('data.session.mistakes', 2)
        ->assertJsonPath('data.session.points', 1);
    expect(PointEntry::query()->where('member_id', $owner->id)->sum('amount'))->toBe(1)
        ->and(PointEntry::query()->where('member_id', $owner->id)->value('category_id'))->toBe($lesson->category->content_category_id);

    // Practice run: no points.
    $second = lsStart($lesson)->assertCreated()->assertJsonPath('data.session.practice', true)->json('data.session.id');
    $items = SessionItem::query()->where('play_session_id', $second)->orderBy('position')->get();
    $this->postJson("/api/v1/play/sessions/{$second}/answers", ['session_item_id' => $items[0]->id, 'response' => ['choice_id' => 'a'], 'time_ms' => 500])
        ->assertOk()->assertJsonPath('data.is_correct', true)->assertJsonPath('data.points_awarded', 0);
    lsAnswerAll($second, 2)->assertJsonPath('data.session.status', 'completed')->assertJsonPath('data.session.points', 0);

    expect(PointEntry::query()->where('member_id', $owner->id)->sum('amount'))->toBe(1);

    // Best score: the most correct answers in one completed run (3 in the practice run).
    $this->getJson("/api/v1/lesson-categories/{$lesson->lesson_category_id}/lessons")
        ->assertJsonPath('data.0.completed', true)
        ->assertJsonPath('data.0.best_score', 3);
    $this->getJson('/api/v1/lesson-categories')->assertJsonPath('data.0.completed_count', 1);
});

it('counts lesson points on the leaderboard like play points', function () {
    $lesson = lsLesson();
    $owner = lsAs();

    lsAnswerAll(lsStart($lesson)->json('data.session.id'), 3);

    $this->getJson('/api/v1/family/leaderboard')->assertOk()->assertJsonPath('data.team_total', 3);
    expect(PointEntry::query()->where('member_id', $owner->id)->pluck('reason')->unique()->all())->toBe([PointEntry::REASON_CORRECT_ANSWER]);
});

it('never pays a question twice when a run is restarted before it completes', function () {
    $lesson = lsLesson();
    $owner = lsAs();

    $first = lsStart($lesson)->json('data.session.id');
    $item = SessionItem::query()->where('play_session_id', $first)->orderBy('position')->firstOrFail();
    $this->postJson("/api/v1/play/sessions/{$first}/answers", ['session_item_id' => $item->id, 'response' => ['choice_id' => 'a'], 'time_ms' => 500])
        ->assertJsonPath('data.points_awarded', 1);

    // Starting the same lesson again abandons the unfinished run.
    $second = lsStart($lesson)->assertCreated()->assertJsonPath('data.session.practice', false)->json('data.session.id');
    expect(PlaySession::query()->findOrFail($first)->status)->toBe(PlaySession::STATUS_ABANDONED);

    lsAnswerAll($second, 3)->assertJsonPath('data.session.status', 'completed');

    expect(PointEntry::query()->where('member_id', $owner->id)->sum('amount'))->toBe(3);
});

it('has no second chance or redemption for a lesson session', function () {
    $lesson = lsLesson();
    lsAs();
    $session = lsStart($lesson)->json('data.session.id');

    $this->postJson("/api/v1/play/sessions/{$session}/second-chance", ['method' => 'free'])->assertForbidden()->assertJsonPath('code', 'second_chance_unavailable');
    $this->postJson("/api/v1/play/sessions/{$session}/redemption")->assertForbidden()->assertJsonPath('code', 'second_chance_unavailable');
    $this->getJson("/api/v1/play/sessions/{$session}")->assertOk()
        ->assertJsonPath('data.session.second_chance.ad_available', false)
        ->assertJsonPath('data.session.second_chance.redemption_available', false);
});

it('keeps lesson sessions and games apart', function () {
    $lesson = lsLesson();
    $category = Category::factory()->create();
    ContentItem::factory()->count(15)->create(['category_id' => $category->id]);
    lsAs(Family::TIER_FAMILY);

    $game = $this->postJson('/api/v1/play/sessions', ['category_id' => $category->id])->assertCreated()
        ->assertJsonPath('data.session.mode', 'normal')
        ->assertJsonPath('data.session.lesson_id', null)
        ->assertJsonPath('data.session.practice', false)
        ->json('data.session.id');
    $run = lsStart($lesson)->assertCreated()->json('data.session.id');

    // Starting a lesson does not abandon the game; the current game is never the lesson.
    expect(PlaySession::query()->findOrFail($game)->status)->toBe(PlaySession::STATUS_ACTIVE);
    $this->getJson('/api/v1/play/sessions/current')->assertJsonPath('data.session.id', $game);

    // Starting a game does not abandon the lesson run.
    $this->postJson('/api/v1/play/sessions', ['category_id' => $category->id])->assertCreated();
    expect(PlaySession::query()->findOrFail($run)->status)->toBe(PlaySession::STATUS_ACTIVE)
        ->and(PlaySession::query()->findOrFail($game)->status)->toBe(PlaySession::STATUS_ABANDONED);

    $this->postJson("/api/v1/play/sessions/{$game}/abandon");
    PlaySession::query()->where('mode', 'normal')->update(['status' => 'abandoned']);
    $this->getJson('/api/v1/play/sessions/current')->assertExactJson(['data' => null]);
});

it('never picks lesson questions for games, warm-ups or family rounds', function () {
    $category = Category::factory()->create(['slug' => 'science-nature']);
    $lessonCategory = LessonCategory::factory()->create(['content_category_id' => $category->id]);
    $lesson = Lesson::factory()->inCategory($lessonCategory)->withScenes()->withQuestions(5)->create();
    $normal = ContentItem::factory()->count(12)->create(['category_id' => $category->id, 'difficulty' => 1]);
    $lessonItemIds = ContentItem::query()->where('lesson_id', $lesson->id)->pluck('id')->all();
    $owner = lsAs(Family::TIER_FAMILY);
    $kid = addMember($owner->family, 9);

    $this->postJson('/api/v1/play/sessions', ['mode' => 'warmup'])->assertCreated();
    $this->postJson('/api/v1/play/sessions', ['category_id' => $category->id])->assertCreated();
    $this->postJson('/api/v1/family-rounds', ['players' => [['member_id' => $owner->id], ['member_id' => $kid->id]], 'category_id' => $category->id])->assertCreated();

    $served = SessionItem::query()->whereNotNull('content_item_id')->pluck('content_item_id')->all();

    expect($served)->not->toBeEmpty()
        ->and(array_intersect($served, $lessonItemIds))->toBe([])
        ->and(array_diff($served, $normal->pluck('id')->all()))->toBe([]);
});

it('works with a shared-device profile token', function () {
    $lesson = lsLesson();
    $owner = familyOwner();
    $kid = addMember($owner->family, 9);
    [$device] = sharedDeviceFor($owner->family);
    $token = app(SignInOnSharedDevice::class)->handle($device, $kid->user, Device::VIA_SWITCH)['token'];
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/v1/lesson-categories')->assertOk()->assertJsonCount(1, 'data');
    $session = $this->withToken($token)->postJson("/api/v1/lessons/{$lesson->id}/start")->assertCreated()->json('data.session');

    expect(PlaySession::query()->findOrFail($session['id'])->member_id)->toBe($kid->id);
});

// ---------------------------------------------------------------------------------------------
// GET /lessons/featured
// ---------------------------------------------------------------------------------------------

it('picks today\'s video deterministically per member and UTC day, skipping completed and locked lessons', function () {
    $category = lsCategory(3, 1);
    lsCategory(4, 2);
    $locked = lsCategory(2, 3);
    $owner = lsAs();

    $first = $this->getJson('/api/v1/lessons/featured')->assertOk()->json('data');
    expect($first['is_locked'])->toBeFalse()
        ->and($first['category_id'])->not->toBe($locked->id)
        ->and($this->getJson('/api/v1/lessons/featured')->json('data.id'))->toBe($first['id']);

    // Completing it moves on to another uncompleted one.
    lsAnswerAll(lsStart(Lesson::query()->findOrFail($first['id']))->json('data.session.id'), 0);
    $next = $this->getJson('/api/v1/lessons/featured')->json('data');
    expect($next['id'])->not->toBe($first['id'])->and($next['completed'])->toBeFalse();

    // Different days give a different pick at least once over a week.
    $picks = collect(range(0, 6))->map(fn (int $day) => app(PickFeaturedLesson::class)
        ->handle($owner, CarbonImmutable::parse('2027-01-01')->addDays($day))?->lesson->id)->unique();
    expect($picks->count())->toBeGreaterThan(1);
    expect($category->id)->toBeInt();
});

it('falls back to a completed lesson and returns null without unlocked lessons', function () {
    lsAs();
    $this->getJson('/api/v1/lessons/featured')->assertOk()->assertExactJson(['data' => null]);

    $lesson = lsLesson();
    lsAnswerAll(lsStart($lesson)->json('data.session.id'), 3);

    $this->getJson('/api/v1/lessons/featured')->assertJsonPath('data.id', $lesson->id)->assertJsonPath('data.completed', true);
});

// ---------------------------------------------------------------------------------------------
// GET /family/members/{member}/lessons
// ---------------------------------------------------------------------------------------------

it('lists a member\'s completed lessons for admins and the member, most recent first', function () {
    $older = lsLesson();
    $newer = lsLesson();
    lsLesson(); // never completed
    $owner = familyOwner();
    $kid = addMember($owner->family, 9);
    $other = addMember($owner->family, 30);

    actingAsMember($kid);
    $this->travel(-2)->hours();
    lsAnswerAll(lsStart($older)->json('data.session.id'), 2);
    $this->travelBack();
    lsAnswerAll(lsStart($newer)->json('data.session.id'), 1);

    app('auth')->forgetGuards();
    actingAsMember($owner);
    $response = $this->getJson("/api/v1/family/members/{$kid->id}/lessons")->assertOk()->assertJsonCount(2, 'data');

    expect($response->json('data.0.lesson.id'))->toBe($newer->id)
        ->and(array_keys($response->json('data.0')))->toBe(['lesson', 'completed_at', 'best_score', 'question_count'])
        ->and($response->json('data.0.best_score'))->toBe(1)
        ->and($response->json('data.1.lesson.id'))->toBe($older->id)
        ->and($response->json('data.1.best_score'))->toBe(2)
        ->and($response->json('data.1.question_count'))->toBe(3)
        ->and($response->json('data.1.completed_at'))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/');

    app('auth')->forgetGuards();
    actingAsMember($kid);
    $this->getJson("/api/v1/family/members/{$kid->id}/lessons")->assertOk()->assertJsonCount(2, 'data');

    app('auth')->forgetGuards();
    actingAsMember($other);
    $this->getJson("/api/v1/family/members/{$kid->id}/lessons")->assertForbidden()->assertJsonPath('code', 'forbidden');

    $stranger = addMember(familyOwner()->family, 9);
    app('auth')->forgetGuards();
    actingAsMember($owner);
    $this->getJson("/api/v1/family/members/{$stranger->id}/lessons")->assertNotFound();
});

// ---------------------------------------------------------------------------------------------
// No N+1
// ---------------------------------------------------------------------------------------------

/**
 * Queries of one GET (after a warm-up call).
 */
function lsQueries(string $url): int
{
    test()->getJson($url)->assertOk();
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->getJson($url)->assertOk();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('runs a constant number of queries for the lesson endpoints', function () {
    $owner = lsAs(Family::TIER_FAMILY);
    $kid = addMember($owner->family, 9);
    $category = lsCategory(2, 1);
    lsCategory(1, 2);
    $lesson = $category->lessons()->firstOrFail();
    lsAnswerAll(lsStart($lesson)->json('data.session.id'), 2);
    $urls = fn (): array => [
        '/api/v1/lesson-categories',
        "/api/v1/lesson-categories/{$category->id}/lessons",
        '/api/v1/lessons/featured',
        "/api/v1/lessons/{$lesson->id}",
        "/api/v1/family/members/{$owner->id}/lessons",
        "/api/v1/family/members/{$kid->id}/lessons",
    ];
    $small = array_map(fn (string $url): int => lsQueries($url), $urls());

    for ($i = 0; $i < 4; $i++) {
        $extra = Lesson::factory()->inCategory($category)->withScenes(4)->withQuestions()->create(['sort' => 10 + $i]);
        lsAnswerAll(lsStart($extra)->json('data.session.id'), 1);
    }
    lsCategory(3, 3);
    lsCategory(2, 4);
    $lesson->scenes()->create(['position' => 3, 'image_path' => 'lessons/x/s3-1.webp', 'caption' => ['en' => 'More', 'fr' => 'Plus']]);

    expect(array_map(fn (string $url): int => lsQueries($url), $urls()))->toBe($small);
});
