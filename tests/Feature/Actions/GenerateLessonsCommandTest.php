<?php

use App\Modules\Lessons\Generation\Jobs\GenerateLessonJob;
use App\Modules\Lessons\Generation\LessonGenerator;
use App\Modules\Lessons\Generation\LessonScriptAgent;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * `php artisan lessons:generate`: brief selection, dry run, queueing, inline run, refusals.
 */
beforeEach(function () {
    config(['ai.providers.anthropic.key' => 'a', 'ai.providers.gemini.key' => 'g']);
    Storage::fake('media');
    foreach (['health-body', 'animals', 'science-nature', 'space', 'safety', 'everyday-skills'] as $slug) {
        LessonCategory::factory()->create(['slug' => $slug]);
    }
});

it('needs --brief or --all and rejects unknown briefs and steps', function () {
    $this->artisan('lessons:generate')->expectsOutputToContain('Pass --brief=slug')->assertFailed();
    $this->artisan('lessons:generate', ['--brief' => ['nope']])->expectsOutputToContain('Unknown brief(s): nope')->assertFailed();
    $this->artisan('lessons:generate', ['--all' => true, '--only' => 'video'])->expectsOutputToContain('--only must be one of: script, pictures, audio')->assertFailed();
});

it('shows what would run without calling any model', function () {
    LessonScriptAgent::fake()->preventStrayPrompts();
    Http::preventStrayRequests();
    Lesson::factory()->create(['slug' => 'penguins', 'status' => Lesson::STATUS_PUBLISHED]);

    $this->artisan('lessons:generate', ['--all' => true, '--dry-run' => true])
        ->expectsOutputToContain('brushing-teeth')
        ->expectsOutputToContain('skip (published/archived)')
        ->assertSuccessful();

    expect(Lesson::query()->count())->toBe(1);
});

it('limits the run to one brief file with --briefs, and --all covers every file', function () {
    $this->artisan('lessons:generate', ['--all' => true, '--briefs' => 'batch2', '--dry-run' => true])
        ->expectsOutputToContain('our-five-senses')
        ->doesntExpectOutputToContain('brushing-teeth')
        ->assertSuccessful();

    $this->artisan('lessons:generate', ['--all' => true, '--dry-run' => true])
        ->expectsOutputToContain('brushing-teeth')
        ->expectsOutputToContain('helping-at-home')
        ->assertSuccessful();

    $this->artisan('lessons:generate', ['--brief' => ['penguins'], '--briefs' => 'batch2', '--dry-run' => true])
        ->expectsOutputToContain('Unknown brief(s): penguins')
        ->assertFailed();

    $this->artisan('lessons:generate', ['--all' => true, '--briefs' => 'nope'])
        ->expectsOutputToContain('Unknown brief file [nope]')
        ->assertFailed();
});

it('queues batch-2 briefs by slug and never duplicates a lesson on rerun', function () {
    Queue::fake();

    $this->artisan('lessons:generate', ['--brief' => ['dolphins'], '--queue' => true, '--only' => 'script'])->assertSuccessful();
    $this->artisan('lessons:generate', ['--brief' => ['dolphins'], '--queue' => true, '--only' => 'script'])->assertSuccessful();

    expect(Lesson::query()->where('slug', 'dolphins')->count())->toBe(1);
});

it('queues the chosen briefs, one job per lesson', function () {
    Queue::fake();

    $this->artisan('lessons:generate', ['--brief' => ['penguins', 'magnets'], '--queue' => true, '--only' => 'script'])
        ->expectsOutputToContain('penguins: queued')
        ->assertSuccessful();

    expect(Lesson::query()->pluck('slug')->sort()->values()->all())->toBe(['magnets', 'penguins']);
    Queue::assertPushed(GenerateLessonJob::class, 2);
    Queue::assertPushed(GenerateLessonJob::class, fn (GenerateLessonJob $job) => $job->steps === ['script']);
});

it('reports a failed lesson and exits with failure', function () {
    LessonScriptAgent::fake(['', '', ''])->preventStrayPrompts();

    $this->artisan('lessons:generate', ['--brief' => ['magnets'], '--only' => 'script'])
        ->expectsOutputToContain('magnets: failed')
        ->assertFailed();

    expect(Lesson::query()->where('slug', 'magnets')->first()->generation_meta['state'])->toBe(LessonGenerator::STATE_FAILED);
});

it('refuses to run without API keys', function () {
    config(['ai.providers.gemini.key' => null]);

    $this->artisan('lessons:generate', ['--brief' => ['magnets']])->expectsOutputToContain('not configured')->assertFailed();
});

it('skips a published lesson', function () {
    Lesson::factory()->create(['slug' => 'magnets', 'status' => Lesson::STATUS_PUBLISHED]);

    $this->artisan('lessons:generate', ['--brief' => ['magnets']])->expectsOutputToContain('is published')->assertFailed();
});
