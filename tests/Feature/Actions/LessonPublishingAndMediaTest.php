<?php

use App\Filament\Resources\Lessons\Pages\EditLesson;
use App\Filament\Resources\Lessons\Pages\ListLessons;
use App\Filament\Resources\Lessons\RelationManagers\QuestionsRelationManager;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Identity\Models\User;
use App\Modules\Lessons\Actions\ChangeLessonStatus;
use App\Modules\Lessons\Actions\CheckLessonPublishable;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Models\LessonScene;
use App\Modules\Lessons\Support\MediaStorage;
use App\Modules\Lessons\Support\MediaUrl;
use Database\Seeders\CategorySeeder;
use Database\Seeders\LessonCategorySeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Watch & Learn admin side (docs/API.md "Lessons" → "Storage and data model"): the publishing rule
 * (pictures, captions, questions, 30–180 seconds per locale), media paths and CDN URLs, the starter
 * categories and the Filament resources.
 */

/**
 * A draft lesson that passes the publishing rule: 4 complete scenes of 9 s (+ pause) narration
 * per locale and 2 questions per locale.
 */
function lpLesson(): Lesson
{
    $lesson = Lesson::factory()->draft()->withQuestions(2)->create();

    for ($position = 1; $position <= 4; $position++) {
        LessonScene::factory()->create([
            'lesson_id' => $lesson->id,
            'position' => $position,
            'audio_durations_ms' => ['en' => 9000, 'fr' => 9500],
        ]);
    }

    return $lesson;
}

it('publishes a complete lesson and sets published_at once', function () {
    $lesson = lpLesson();

    expect(app(CheckLessonPublishable::class)->errors($lesson))->toBe([]);

    app(ChangeLessonStatus::class)->handle($lesson, Lesson::STATUS_PUBLISHED);
    $publishedAt = $lesson->refresh()->published_at;

    expect($lesson->status)->toBe(Lesson::STATUS_PUBLISHED)->and($publishedAt)->not->toBeNull();

    $this->travel(1)->days();
    app(ChangeLessonStatus::class)->handle($lesson, Lesson::STATUS_REVIEW);
    app(ChangeLessonStatus::class)->handle($lesson, Lesson::STATUS_PUBLISHED);
    expect($lesson->refresh()->published_at->equalTo($publishedAt))->toBeTrue();
});

it('refuses to publish without pictures, captions or published questions in each language', function () {
    $lesson = lpLesson();
    LessonScene::query()->where('lesson_id', $lesson->id)->where('position', 2)->update(['image_path' => null, 'caption' => json_encode(['en' => 'Hello'])]);
    ContentItem::query()->where('lesson_id', $lesson->id)->where('locale', 'fr')->update(['status' => ContentItem::STATUS_DRAFT]);

    expect(app(CheckLessonPublishable::class)->errors($lesson->fresh()))->toBe([
        'Scene 2 has no picture.',
        'Scene 2 has no French caption.',
        'Add at least one published French question.',
    ]);

    expect(fn () => app(ChangeLessonStatus::class)->handle($lesson->fresh(), Lesson::STATUS_PUBLISHED))
        ->toThrow(ValidationException::class, 'This lesson cannot be published yet: Scene 2 has no picture.');
    expect($lesson->refresh()->status)->toBe(Lesson::STATUS_DRAFT);
});

it('refuses a lesson with no scene', function () {
    $lesson = Lesson::factory()->draft()->withQuestions(1)->create();

    expect(app(CheckLessonPublishable::class)->errors($lesson))->toBe(['Add at least one scene.']);
});

it('keeps each language version between 30 and 180 seconds', function () {
    $lesson = lpLesson();
    // English: 4 × (3000 + 600) = 14.4 s; French: 4 × (60000 + 600) = 242.4 s.
    LessonScene::query()->where('lesson_id', $lesson->id)->update(['audio_durations_ms' => json_encode(['en' => 3000, 'fr' => 60000])]);

    expect(app(CheckLessonPublishable::class)->errors($lesson->fresh()))->toBe([
        'The English version is 14 seconds long; a lesson must be 30 to 180 seconds.',
        'The French version is 242 seconds long; a lesson must be 30 to 180 seconds.',
    ]);

    config(['lessons.min_seconds' => 10, 'lessons.max_seconds' => 300]);
    expect(app(CheckLessonPublishable::class)->errors($lesson->fresh()))->toBe([]);
});

it('uses the reading-time estimate for scenes without narration when checking the length', function () {
    $lesson = Lesson::factory()->draft()->withQuestions(1)->create();
    // 3 scenes × 25 words × 400 ms = 30 s in both languages.
    for ($position = 1; $position <= 3; $position++) {
        LessonScene::factory()->withoutAudio()->create([
            'lesson_id' => $lesson->id,
            'position' => $position,
            'caption' => ['en' => trim(str_repeat('word ', 25)), 'fr' => trim(str_repeat('mot ', 25))],
        ]);
    }

    expect(app(CheckLessonPublishable::class)->errors($lesson))->toBe([]);
});

it('stores media under content-hashed paths with immutable cache headers and the right type', function () {
    Storage::fake('media');
    $lesson = Lesson::factory()->create();

    $path = app(MediaStorage::class)->put($lesson, 'Scene 1', 'picture-bytes', 'webp');

    expect($path)->toBe("lessons/{$lesson->uuid}/scene-1-".substr(hash('sha256', 'picture-bytes'), 0, 12).'.webp')
        ->and(Storage::disk('media')->get($path))->toBe('picture-bytes')
        ->and(MediaStorage::hashedPath($lesson->uuid, 'scene-1', 'other-bytes', 'webp'))->not->toBe($path)
        ->and(MediaStorage::contentType('mp3'))->toBe('audio/mpeg')
        ->and(MediaStorage::contentType('WEBP'))->toBe('image/webp');

    expect(fn () => MediaStorage::contentType('exe'))->toThrow(InvalidArgumentException::class);
});

it('passes the cache headers and content type to the S3 upload', function () {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('put')->once()->withArgs(fn (string $path, string $contents, array $options): bool => str_starts_with($path, 'lessons/u-1/thumb-')
        && $options === ['CacheControl' => 'public, max-age=31536000, immutable', 'ContentType' => 'image/webp'])->andReturnTrue();
    Storage::shouldReceive('disk')->with('media')->andReturn($disk);

    app(MediaStorage::class)->put('u-1', 'thumb', 'x', 'webp');
});

it('always turns stored paths into CDN URLs', function () {
    config(['lessons.media.cdn_url' => 'https://cdn.brainyclan.com/']);

    expect(MediaUrl::for('lessons/abc/s 1-ff.webp'))->toBe('https://cdn.brainyclan.com/lessons/abc/s%201-ff.webp')
        ->and(MediaUrl::for('/lessons/abc/a.mp3'))->toBe('https://cdn.brainyclan.com/lessons/abc/a.mp3')
        ->and(MediaUrl::for(null))->toBeNull()
        ->and(MediaUrl::for(''))->toBeNull();
});

it('seeds the six starter categories in order, filed under content categories', function () {
    $this->seed(CategorySeeder::class);
    $this->seed(LessonCategorySeeder::class);
    $this->seed(LessonCategorySeeder::class);

    $categories = LessonCategory::query()->ordered()->with('contentCategory')->get();

    expect($categories->pluck('slug')->all())->toBe(['health-body', 'animals', 'science-nature', 'space', 'safety', 'everyday-skills'])
        ->and($categories->pluck('icon')->all())->toBe(['heart', 'paw', 'flask', 'rocket', 'shield', 'coins'])
        ->and($categories->first()->name)->toBe(['en' => 'Health & body', 'fr' => 'Santé et corps'])
        ->and($categories->firstWhere('slug', 'everyday-skills')->name['fr'])->toBe('La vie de tous les jours')
        ->and($categories->pluck('contentCategory.slug')->all())->toBe(['human-body', 'animals', 'science-nature', 'space', 'life-skills', 'life-skills']);
});

it('fills a lesson question\'s content category from its lesson', function () {
    $lesson = Lesson::factory()->create();

    $item = ContentItem::factory()->create(['category_id' => null, 'lesson_id' => $lesson->id, 'lesson_position' => 1]);

    expect($item->category_id)->toBe($lesson->category->content_category_id);
});

// ---------------------------------------------------------------------------------------------
// Filament
// ---------------------------------------------------------------------------------------------

it('lists lessons and lesson categories in the admin with a constant number of queries', function () {
    $this->actingAs(User::factory()->staff()->create());
    $count = function (string $url): int {
        $this->get($url)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    Lesson::factory()->count(2)->withScenes()->withQuestions(1)->create();
    $small = [$count('/admin/lessons'), $count('/admin/lesson-categories')];
    Lesson::factory()->count(5)->withScenes()->withQuestions(1)->create();

    expect([$count('/admin/lessons'), $count('/admin/lesson-categories')])->toBe($small);
});

it('renders the lesson edit page with its scenes, questions and preview', function () {
    $this->actingAs(User::factory()->staff()->create());
    $lesson = lpLesson();

    $this->get("/admin/lessons/{$lesson->id}/edit")->assertOk()->assertSee('Scenes');

    Livewire::test(QuestionsRelationManager::class, ['ownerRecord' => $lesson, 'pageClass' => EditLesson::class])
        ->assertOk()
        ->assertCanSeeTableRecords($lesson->questions()->get());

    Livewire::test(ListLessons::class)
        ->mountTableAction('preview', $lesson)
        ->assertMountedActionModalSee(['Voici une scène.', 'Scene 4']);
});

it('shows the publishing problems when the admin publishes an incomplete lesson', function () {
    $this->actingAs(User::factory()->staff()->create());
    $lesson = lpLesson();
    LessonScene::query()->where('lesson_id', $lesson->id)->where('position', 1)->update(['image_path' => null]);

    Livewire::test(EditLesson::class, ['record' => $lesson->getRouteKey()])
        ->fillForm(['status' => Lesson::STATUS_PUBLISHED])
        ->call('save')
        ->assertHasErrors(['data.status']);

    expect($lesson->refresh()->status)->toBe(Lesson::STATUS_DRAFT);

    Livewire::test(ListLessons::class)->callTableAction('publish', $lesson)->assertNotified('Not published');
    expect($lesson->refresh()->status)->toBe(Lesson::STATUS_DRAFT);

    LessonScene::query()->where('lesson_id', $lesson->id)->update(['image_path' => 'lessons/x/s-1.webp']);
    Livewire::test(ListLessons::class)->callTableAction('publish', $lesson)->assertNotified('Published');
    expect($lesson->refresh()->status)->toBe(Lesson::STATUS_PUBLISHED);
});

it('adds a question through the questions relation manager', function () {
    $this->actingAs(User::factory()->staff()->create());
    $lesson = Lesson::factory()->draft()->create();

    Livewire::test(QuestionsRelationManager::class, ['ownerRecord' => $lesson, 'pageClass' => EditLesson::class])
        ->callTableAction('create', data: [
            'lesson_position' => 1,
            'locale' => 'fr',
            'status' => ContentItem::STATUS_PUBLISHED,
            'difficulty' => 2,
            'payload' => ['question' => 'Combien de pattes a un chat ?', 'choices' => [['id' => 'a', 'text' => 'Quatre'], ['id' => 'b', 'text' => 'Deux']]],
            'answer' => ['choice_id' => 'a', 'explanation' => ''],
        ])
        ->assertHasNoTableActionErrors();

    $item = ContentItem::query()->where('lesson_id', $lesson->id)->firstOrFail();

    expect($item->locale)->toBe('fr')
        ->and($item->type_key)->toBe('multiple_choice')
        ->and($item->category_id)->toBe($lesson->category->content_category_id)
        ->and($item->translation_group)->toBe("lesson:{$lesson->uuid}:1")
        ->and($item->answer)->toBe(['choice_id' => 'a', 'explanation' => null])
        ->and($item->published_at)->not->toBeNull();
});

it('renders the create pages of lessons and lesson categories', function () {
    $this->actingAs(User::factory()->staff()->create());
    LessonCategory::factory()->create();

    $this->get('/admin/lessons/create')->assertOk()->assertSee('Scenes');
    $this->get('/admin/lesson-categories/create')->assertOk()->assertSee('Questions filed under');
});
