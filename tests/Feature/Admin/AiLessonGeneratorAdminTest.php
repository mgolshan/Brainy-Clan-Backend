<?php

use App\Filament\Pages\AiLessonGenerator;
use App\Filament\Resources\Lessons\Pages\EditLesson;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Identity\Models\User;
use App\Modules\Lessons\Generation\Filament\LessonGenerationAdminActions;
use App\Modules\Lessons\Generation\Jobs\GenerateLessonJob;
use App\Modules\Lessons\Generation\Jobs\RegenerateLessonMediaJob;
use App\Modules\Lessons\Generation\LessonGenerator;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * Admin side of the lesson generator: the "AI lesson generator" page (brief form, progress table)
 * and the generator's actions on the Lessons resource.
 */
beforeEach(function () {
    $this->staff = User::factory()->staff()->create();
    $this->actingAs($this->staff);
    $this->category = LessonCategory::factory()->create(['slug' => 'animals', 'name' => ['en' => 'Animals', 'fr' => 'Animaux']]);
});

function lessonGenConfigure(): void
{
    config(['ai.providers.anthropic.key' => 'a', 'ai.providers.gemini.key' => 'g']);
}

it('shows the not-configured state without API keys', function () {
    config(['ai.providers.anthropic.key' => null, 'ai.providers.gemini.key' => null]);

    $this->get('/admin/ai-lesson-generator')->assertOk()
        ->assertSee('AI lesson generation is not configured')
        ->assertSee('GEMINI_API_KEY');
});

it('is for admins only', function () {
    $this->actingAs(User::factory()->support()->create());

    $this->get('/admin/ai-lesson-generator')->assertForbidden();
});

it('queues a lesson from a brief and lists AI lessons with their progress', function () {
    lessonGenConfigure();
    Queue::fake();
    $failed = Lesson::factory()->inCategory($this->category)->create([
        'slug' => 'old-one', 'source' => Lesson::SOURCE_AI, 'status' => Lesson::STATUS_DRAFT,
        'generation_meta' => ['state' => LessonGenerator::STATE_FAILED, 'error' => 'Gemini quota reached (429)', 'durations_seconds' => ['en' => 61.2, 'fr' => 70.4]],
    ]);
    Lesson::factory()->inCategory($this->category)->create(['slug' => 'hand-made', 'source' => Lesson::SOURCE_MANUAL]);

    Livewire::test(AiLessonGenerator::class)
        ->assertCanSeeTableRecords([$failed])
        ->assertSee('Gemini quota reached (429)')
        ->assertSee('61 s / 70 s')
        ->fillForm(['category' => 'animals', 'min_age' => 6, 'max_age' => 12, 'topic' => 'Why cats purr: the voice box muscles, kittens and mothers, happy and calming purrs.'])
        ->call('generate')
        ->assertNotified();

    $lesson = Lesson::query()->where('slug', 'why-cats-purr-the-voice-box')->firstOrFail();
    expect($lesson->status)->toBe(Lesson::STATUS_DRAFT)
        ->and($lesson->source)->toBe(Lesson::SOURCE_AI)
        ->and($lesson->min_age)->toBe(6)
        ->and($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_QUEUED)
        ->and($lesson->generation_meta['created_by'])->toBe($this->staff->id);
    Queue::assertPushed(GenerateLessonJob::class, fn (GenerateLessonJob $job) => $job->lessonId === $lesson->id);

    Livewire::test(AiLessonGenerator::class)
        ->assertCanNotSeeTableRecords([Lesson::query()->where('slug', 'hand-made')->first()])
        ->callTableAction('resume', $failed);
    Queue::assertPushed(GenerateLessonJob::class, fn (GenerateLessonJob $job) => $job->lessonId === $failed->id);
    expect($failed->refresh()->generation_meta['state'])->toBe(LessonGenerator::STATE_QUEUED);
});

it('loads the progress table with a fixed number of queries', function () {
    lessonGenConfigure();
    Lesson::factory()->inCategory($this->category)->withScenes(2)->count(3)->create(['source' => Lesson::SOURCE_AI]);
    $this->get('/admin/ai-lesson-generator')->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->get('/admin/ai-lesson-generator')->assertOk();
    $few = count(DB::getQueryLog());

    Lesson::factory()->inCategory(LessonCategory::factory()->create())->withScenes(3)->count(5)->create(['source' => Lesson::SOURCE_AI]);
    DB::flushQueryLog();
    $this->get('/admin/ai-lesson-generator')->assertOk();
    $many = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($many)->toBe($few);
});

it('refuses a brief for a published lesson', function () {
    lessonGenConfigure();
    Queue::fake();
    Lesson::factory()->inCategory($this->category)->create(['slug' => 'penguins', 'status' => Lesson::STATUS_PUBLISHED]);

    Livewire::test(AiLessonGenerator::class)
        ->fillForm(['category' => 'animals', 'slug' => 'penguins', 'topic' => 'Penguins swim with flipper wings and live in the south.'])
        ->call('generate')
        ->assertNotified('Lesson not started');

    Queue::assertNothingPushed();
});

it('approves the AI questions and queues narration from the lesson edit page', function () {
    lessonGenConfigure();
    Queue::fake();
    $lesson = Lesson::factory()->inCategory($this->category)->withScenes(2)->withQuestions(2)->create(['source' => Lesson::SOURCE_AI, 'status' => Lesson::STATUS_REVIEW]);
    ContentItem::query()->where('lesson_id', $lesson->id)->update(['status' => ContentItem::STATUS_DRAFT, 'published_at' => null]);

    Livewire::test(EditLesson::class, ['record' => $lesson->getRouteKey()])
        ->callAction('approveAiQuestions')
        ->assertNotified('4 question(s) published')
        ->callAction('regenerateAllNarration');

    expect(ContentItem::query()->where('lesson_id', $lesson->id)->where('status', ContentItem::STATUS_PUBLISHED)->count())->toBe(4)
        ->and(ContentItem::query()->where('lesson_id', $lesson->id)->whereNull('published_at')->count())->toBe(0);
    Queue::assertPushed(RegenerateLessonMediaJob::class, 2);
});

it('offers the generator actions only to admins', function () {
    lessonGenConfigure();

    expect(collect(LessonGenerationAdminActions::sceneActions())->map->getName()->all())->toBe(['regeneratePicture', 'regenerateNarration'])
        ->and(collect(LessonGenerationAdminActions::listHeaderActions())->first()->isVisible())->toBeTrue();

    $this->actingAs(User::factory()->support()->create());
    expect(collect(LessonGenerationAdminActions::listHeaderActions())->first()->isVisible())->toBeFalse();
});
