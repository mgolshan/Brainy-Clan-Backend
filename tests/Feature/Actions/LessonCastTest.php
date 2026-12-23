<?php

use App\Filament\Pages\LessonCastPage;
use App\Modules\Identity\Models\User;
use App\Modules\Lessons\Generation\CastRetagAgent;
use App\Modules\Lessons\Generation\Console\GenerateLessonsCommand;
use App\Modules\Lessons\Generation\GeminiClient;
use App\Modules\Lessons\Generation\GeminiQuotaException;
use App\Modules\Lessons\Generation\Jobs\RegenerateCastSheetJob;
use App\Modules\Lessons\Generation\LessonCast;
use App\Modules\Lessons\Generation\LessonCastRetagger;
use App\Modules\Lessons\Generation\LessonCastSheets;
use App\Modules\Lessons\Generation\LessonGenerator;
use App\Modules\Lessons\Generation\NarrationEncoder;
use App\Modules\Lessons\Generation\NarrationSplit;
use App\Modules\Lessons\Generation\NarrationSplitter;
use App\Modules\Lessons\Generation\ScriptPrompts;
use App\Modules\Lessons\Generation\ScriptValidator;
use App\Modules\Lessons\Generation\StarterBriefs;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCastMember;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Models\LessonScene;
use App\Modules\Lessons\Support\MediaStorage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Livewire\Livewire;

/**
 * The recurring lesson cast: persona data, reference sheets sent with the scenes' pictures, the
 * cast rules of the validator, retagging existing lessons, batch narration (one TTS request per
 * lesson language, split at the pauses, with a per-scene fallback) and waiting out a daily quota.
 */
beforeEach(function () {
    config([
        'ai.providers.anthropic.key' => 'test-anthropic',
        'ai.providers.gemini.key' => 'test-gemini',
        'lessons.media.disk' => 'media',
        'lessons.generation.image_reference' => true,
        'lessons.generation.tts_batch' => true,
    ]);
    Storage::fake('media');
    Sleep::fake();
    $this->encoder = new class implements NarrationEncoder
    {
        /** @var list<string> */
        public array $inputs = [];

        public function encode(string $audio, string $mime): array
        {
            $this->inputs[] = $audio;

            return ['mp3' => 'ID3-'.md5($audio), 'duration_ms' => 9000];
        }
    };
    app()->instance(NarrationEncoder::class, $this->encoder);
});

function castTestPng(int $red = 120): string
{
    $image = imagecreatetruecolor(64, 36);
    imagefilledrectangle($image, 0, 0, 64, 36, imagecolorallocate($image, $red, 180, 220));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * A lesson with $count scenes (captions of 20 words), pictures optional.
 */
function castTestLesson(int $count = 3, bool $withPictures = false): Lesson
{
    $category = LessonCategory::factory()->create();
    $lesson = Lesson::factory()->inCategory($category)->create(['slug' => 'cast-lesson', 'status' => Lesson::STATUS_DRAFT, 'source' => Lesson::SOURCE_AI]);

    for ($i = 1; $i <= $count; $i++) {
        LessonScene::factory()->create([
            'lesson_id' => $lesson->id,
            'position' => $i,
            'caption' => ['en' => str_repeat("word{$i} ", 20), 'fr' => str_repeat("mot{$i} ", 20)],
            'image_prompt' => "[mia] and [dad] at the park, scene {$i}.",
            'characters' => ['mia', 'dad'],
            'image_path' => $withPictures ? app(MediaStorage::class)->put($lesson, "s{$i}", castTestPng(100 + $i), 'png') : null,
            'audio_paths' => null,
            'audio_durations_ms' => null,
        ]);
    }

    return $lesson->refresh()->load('scenes');
}

/**
 * Fakes Gemini: pictures and speech; `test()->speechCalls` counts TTS requests.
 */
function castTestFakeGemini(?Closure $override = null): void
{
    test()->speechCalls = 0;
    $png = base64_encode(castTestPng());

    Http::fake(['generativelanguage.googleapis.com/*' => function (Request $request) use ($png, $override) {
        if ($override !== null && ($response = $override($request)) !== null) {
            return $response;
        }

        if (($request->data()['response_format']['type'] ?? null) === 'image') {
            return Http::response(['steps' => [['content' => [['type' => 'image', 'data' => $png, 'mime_type' => 'image/png']]]], 'usage' => ['total_output_tokens' => 1120]]);
        }

        test()->speechCalls++;

        return Http::response(['steps' => [['content' => [['type' => 'audio', 'data' => base64_encode('RIFF-recording-'.test()->speechCalls), 'mime_type' => 'audio/wav']]]]]);
    }]);
}

it('ships one recurring family with precise looks; men are always clean-shaven', function () {
    $cast = app(LessonCast::class);

    expect($cast->ids())->toBe(['mia', 'leo', 'dad', 'mom', 'grandma', 'grandpa'])
        ->and($cast->name('dad', 'fr'))->toBe('Papa')
        ->and($cast->name('grandma', 'fr'))->toBe('Grand-maman')
        ->and($cast->name('grandpa', 'fr'))->toBe('Grand-papa')
        ->and($cast->persona('mia')['look'])->toContain('curly dark brown shoulder-length hair')
        ->and($cast->persona('mia')['outfits']['default'])->toContain('yellow T-shirt')->toContain('red sneakers')
        ->and($cast->familyNote())->toContain('same warm light-tan skin tone')->toContain('no beard, no stubble, no moustache');

    foreach ($cast->personas() as $id => $persona) {
        expect($persona['look'])->toContain('warm light-tan skin')
            ->and($persona['outfits'])->toHaveKey('default')
            ->and($persona['name'])->toHaveKeys(['en', 'fr'])
            ->and($persona['personality'])->not->toBe('')
            ->and(app(ScriptValidator::class)->picturePromptProblems("[{$id}] reading a plain blank book on a sofa.", [$id]))->toBe([]);
    }

    foreach (['dad', 'grandpa'] as $man) {
        expect($cast->persona($man)['look'])->toContain('clean-shaven smooth face (no beard, no stubble, no moustache)');
    }

    expect(ScriptPrompts::HOUSE_STYLE)->toContain('always clean-shaven with a smooth face - no beard, no stubble, no moustache')
        ->and((new ScriptPrompts)->instructions())->toContain('[mia]')->toContain('[grandpa]')->toContain('"characters"');
});

it('expands cast tokens and checks them against the characters list', function () {
    $cast = app(LessonCast::class);
    $prompt = '[mia:pajamas] hugs [dad] goodnight.';

    expect($cast->expand($prompt))->toBe('Mia hugs Dad goodnight.')
        ->and($cast->describe(['mia', 'dad'], $prompt))->toContain('pale yellow button-up pajamas')->toContain('a green casual jacket')
        ->and($cast->tokenProblems($prompt, ['mia', 'dad']))->toBe([])
        ->and($cast->tokenProblems($prompt, ['mia']))->toContain('[dad] is in the picture prompt but not in characters')
        ->and($cast->tokenProblems('[mia] waves.', ['mia', 'leo']))->toContain('"leo" is in characters but the picture prompt never mentions [leo]');
});

it('sends the reference sheets of the scene cast and the previous scene with every picture', function () {
    $lesson = castTestLesson(2);
    $media = app(MediaStorage::class);
    LessonCastMember::query()->create(['persona' => 'mia', 'sheet_path' => $media->putCast('mia-sheet', 'MIASHEET-PNG', 'png')]);
    LessonCastMember::query()->create(['persona' => 'dad', 'sheet_path' => $media->putCast('dad-sheet', 'DADSHEET-PNG', 'png')]);
    castTestFakeGemini();

    app(LessonGenerator::class)->run($lesson, ['pictures']);

    $requests = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
    expect($requests)->toHaveCount(2);

    // Scene 1: the two sheets, no previous picture.
    $first = $requests[0]['input'];
    expect($first)->toHaveCount(3)
        ->and(base64_decode($first[1]['data']))->toBe('MIASHEET-PNG')
        ->and(base64_decode($first[2]['data']))->toBe('DADSHEET-PNG')
        ->and($first[0]['text'])->toStartWith('Mia and Dad at the park, scene 1.')
        ->and($first[0]['text'])->toContain('Picture 1: the character sheet of Mia')
        ->and($first[0]['text'])->toContain('Picture 2: the character sheet of Dad')
        ->and($first[0]['text'])->not->toContain('previous picture of this same story')
        ->and($first[0]['text'])->toContain('- Dad (the father): a tall friendly father')
        ->and($first[0]['text'])->toContain('absolutely no text')
        ->and($first[0]['text'])->not->toContain('[mia]');

    // Scene 2: the two sheets and scene 1's picture.
    $second = $requests[1]['input'];
    expect($second)->toHaveCount(4)
        ->and($second[3]['mime_type'])->toBe('image/png')
        ->and($second[0]['text'])->toContain('Picture 3: the previous picture of this same story')
        ->and($second[0]['text'])->not->toContain('do not copy any person');

    // A scene without cast members gets only the previous picture and a "no people" instruction.
    expect((new ScriptPrompts)->picturePrompt('A bar magnet under a clear sheet with iron filings.', [], [], true))
        ->toContain('Picture 1: the previous picture of this same story')
        ->toContain('do not copy any person from the previous picture');
});

it('draws a persona sheet from the anchor sheets and makes it the approved one', function () {
    $media = app(MediaStorage::class);
    LessonCastMember::query()->create(['persona' => 'mia', 'sheet_path' => $media->putCast('mia-sheet', castTestPng(10), 'png')]);
    LessonCastMember::query()->create(['persona' => 'dad', 'sheet_path' => $media->putCast('dad-sheet', castTestPng(20), 'png')]);
    castTestFakeGemini();

    $member = app(LessonCastSheets::class)->generate('grandma');

    expect($member->sheet_path)->toStartWith('lessons/cast/grandma-sheet-')->toEndWith('.png')
        ->and(Storage::disk('media')->exists($member->sheet_path))->toBeTrue()
        ->and($member->sheet_meta['references'])->toBe('sheets of mia, dad');

    Http::assertSent(fn (Request $request) => count($request->data()['input']) === 3
        && str_contains($request->data()['input'][0]['text'], 'Character reference sheet of Grandma')
        && str_contains($request->data()['input'][0]['text'], 'front view'));
});

it('rejects family members typed without cast tokens and facial hair', function () {
    $validator = app(ScriptValidator::class);

    expect(implode(' ', $validator->castProblems('A father and his daughter at a sink.', [])))->toContain('family member in words')
        ->and(implode(' ', $validator->castProblems('[dad] with a short beard at the sink.', ['dad'])))->toContain('facial hair')
        ->and($validator->castProblems('[dad], clean-shaven with no beard, at the sink.', ['dad']))->toBe([])
        ->and(implode(' ', $validator->castProblems('Leo plays with blocks.', [])))->toContain('write [leo]')
        ->and($validator->castProblems('A friendly dentist in light blue scrubs smiles at [mia].', ['mia']))->toBe([]);
});

it('narrates each lesson language in one request and splits it by scene', function () {
    $lesson = castTestLesson(3);
    castTestFakeGemini();
    $splitter = new class implements NarrationSplitter
    {
        /** @var list<list<int>> */
        public array $calls = [];

        public function split(string $audio, string $mime, array $wordCounts): ?array
        {
            $this->calls[] = $wordCounts;

            return array_map(fn (int $i) => "RIFF-part-{$i}-of-".$audio, array_keys($wordCounts));
        }
    };
    app()->instance(NarrationSplitter::class, $splitter);

    app(LessonGenerator::class)->run($lesson, ['audio']);
    $lesson->refresh()->load('scenes');

    expect(test()->speechCalls)->toBe(2)
        ->and($splitter->calls)->toBe([[20, 20, 20], [20, 20, 20]])
        ->and($lesson->generation_meta['usage'])->toMatchArray(['tts_calls' => 2, 'tts_batch_calls' => 2])
        ->and($this->encoder->inputs[0])->toBe('RIFF-part-0-of-RIFF-recording-1')
        ->and($this->encoder->inputs[5])->toBe('RIFF-part-2-of-RIFF-recording-2');

    foreach ($lesson->scenes as $scene) {
        expect($scene->audio_paths)->toHaveKeys(['en', 'fr'])
            ->and($scene->audio_durations_ms)->toBe(['en' => 9000, 'fr' => 9000]);
    }

    Http::assertSent(fn (Request $request) => ($request->data()['response_format']['type'] ?? null) === 'audio'
        && substr_count($request->data()['input'][0]['content'][0]['text'], '<long pause>') === 4
        && str_contains($request->data()['input'][0]['content'][0]['text'], 'word1 ')
        && str_contains($request->data()['input'][0]['content'][0]['text'], 'word3 '));
});

it('falls back to one request per scene when the recording cannot be split', function () {
    $lesson = castTestLesson(3);
    castTestFakeGemini();
    app()->instance(NarrationSplitter::class, new class implements NarrationSplitter
    {
        public function split(string $audio, string $mime, array $wordCounts): ?array
        {
            return null;
        }
    });

    app(LessonGenerator::class)->run($lesson, ['audio']);
    $lesson->refresh()->load('scenes');

    // 1 batch + 3 single clips, per language.
    expect(test()->speechCalls)->toBe(8)
        ->and($lesson->generation_meta['usage'])->toMatchArray(['tts_calls' => 8, 'tts_batch_calls' => 2])
        ->and($lesson->generation_meta['tts_batch_fallbacks'])->toHaveKeys(['en', 'fr'])
        ->and($lesson->scenes->every(fn (LessonScene $scene) => filled($scene->audio_paths['en'] ?? null) && filled($scene->audio_paths['fr'] ?? null)))->toBeTrue();
});

it('cuts a recording at the longest silences and checks the parts against the captions', function () {
    // Three captions of 10, 20 and 10 words: speech 0-3 s, 4.5-10.5 s, 12-15 s; short pauses inside.
    $silences = [
        ['start' => 3.0, 'end' => 4.5],
        ['start' => 6.0, 'end' => 6.3],
        ['start' => 10.5, 'end' => 12.0],
        ['start' => 13.0, 'end' => 13.2],
    ];

    expect(NarrationSplit::segments($silences, 15.0, [10, 20, 10]))->toBe([
        ['start' => 0.0, 'end' => 3.75],
        ['start' => 3.75, 'end' => 11.25],
        ['start' => 11.25, 'end' => 15.0],
    ])
        // A part far longer than its words predict: the split does not match.
        ->and(NarrationSplit::segments($silences, 15.0, [30, 2, 30]))->toBeNull()
        // Not enough pauses.
        ->and(NarrationSplit::segments([['start' => 3.0, 'end' => 4.0]], 15.0, [10, 10, 10]))->toBeNull()
        ->and(NarrationSplit::parseSilences("[silencedetect] silence_start: 3.0\n[silencedetect] silence_end: 4.5 | silence_duration: 1.5\nsilence_start: 14.5", 15.0))
        ->toBe([['start' => 3.0, 'end' => 4.5], ['start' => 14.5, 'end' => 15.0]]);
});

it('reads the reset time of a daily quota error', function () {
    config(['ai.providers.gemini.key' => 'k']);
    Http::fake(['*' => Http::sequence()
        ->push(['error' => ['message' => 'Quota exceeded for metric: generate_requests_per_model_per_day. Please retry in 11h2m3.5s.', 'details' => [['@type' => 'type.googleapis.com/google.rpc.QuotaFailure', 'violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel']]]]]], 429)
        ->push(['error' => ['message' => 'Resource exhausted.', 'details' => [['@type' => 'type.googleapis.com/google.rpc.QuotaFailure', 'violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel']]], ['retryDelay' => '41525s']]]], 429),
    ]);

    try {
        (new GeminiClient)->speech('Hi', 'Sulafat', 'warm');
        $this->fail('No exception.');
    } catch (GeminiQuotaException $e) {
        expect($e->daily)->toBeTrue()->and($e->retryAfterSeconds)->toBe(39724);
    }

    try {
        (new GeminiClient)->speech('Hi', 'Sulafat', 'warm');
        $this->fail('No exception.');
    } catch (GeminiQuotaException $e) {
        expect($e->daily)->toBeTrue()->and($e->retryAfterSeconds)->toBe(41525);
    }

    Sleep::assertNeverSlept();
    expect((new GeminiQuotaException('x', null, true))->retryAt())->not->toBeNull()
        ->and((new GeminiQuotaException('x'))->retryAt())->toBeNull();
});

it('waits out a daily quota with --wait-for-quota and then finishes the lesson', function () {
    foreach (['health-body', 'animals', 'science-nature', 'space', 'safety', 'everyday-skills'] as $slug) {
        LessonCategory::factory()->create(['slug' => $slug]);
    }

    // 4 scenes × (9 s + pause) stays inside the 30-180 s range.
    $lesson = castTestLesson(4, withPictures: true);
    $lesson->forceFill(['slug' => 'magnets', 'thumbnail_path' => $lesson->scenes->first()->image_path, 'generation_meta' => ['brief' => app(StarterBriefs::class)->all()['magnets']->toArray()]])->save();
    app()->instance(NarrationSplitter::class, new class implements NarrationSplitter
    {
        public function split(string $audio, string $mime, array $wordCounts): ?array
        {
            return array_map(fn (int $i) => "RIFF-{$i}", array_keys($wordCounts));
        }
    });
    $this->quotaHits = 0;
    castTestFakeGemini(function (Request $request) {
        if (($request->data()['response_format']['type'] ?? null) === 'audio' && $this->quotaHits === 0) {
            $this->quotaHits++;

            return Http::response(['error' => ['message' => 'Quota exceeded: requests per day.', 'details' => [['retryDelay' => '3600s']]]], 429);
        }

        return null;
    });

    $this->artisan('lessons:generate', ['--brief' => ['magnets'], '--only' => 'audio', '--wait-for-quota' => true])
        ->expectsOutputToContain('Gemini quota reached; waiting 3600 s')
        ->assertSuccessful();

    Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 3600, 1);
    expect($lesson->refresh()->generation_meta['state'])->toBe(LessonGenerator::STATE_READY);
});

it('does not wait for the quota without the option, and never waits less than 5 minutes', function () {
    LessonCategory::factory()->create(['slug' => 'science-nature']);
    $lesson = castTestLesson(2, withPictures: true);
    $lesson->forceFill(['slug' => 'magnets', 'thumbnail_path' => $lesson->scenes->first()->image_path, 'generation_meta' => ['brief' => app(StarterBriefs::class)->all()['magnets']->toArray()]])->save();
    castTestFakeGemini(fn (Request $request) => ($request->data()['response_format']['type'] ?? null) === 'audio'
        ? Http::response(['error' => ['message' => 'limit reached per day', 'details' => [['retryDelay' => '2s']]]], 429)
        : null);

    $this->artisan('lessons:generate', ['--brief' => ['magnets'], '--only' => 'audio'])->expectsOutputToContain('magnets: failed')->assertFailed();
    Sleep::assertNeverSlept();

    $this->artisan('lessons:generate', ['--brief' => ['magnets'], '--only' => 'audio', '--wait-for-quota' => true])
        ->expectsOutputToContain('waiting 300 s')
        ->assertFailed();

    // At most MAX_QUOTA_WAITS (3) waits per lesson, each at least 5 minutes: no tight loop.
    Sleep::assertSleptTimes(3);
});

it('retags an existing lesson with cast tokens without touching the captions', function () {
    $lesson = castTestLesson(2);
    $lesson->scenes[0]->update(['image_prompt' => 'A cheerful girl of about seven with curly dark hair and her father at the park.', 'characters' => null]);
    $lesson->scenes[1]->update(['image_prompt' => 'A tall oak tree in the park.', 'characters' => null]);
    $captions = $lesson->scenes()->orderBy('position')->pluck('caption')->all();

    $answer = fn (string $first) => ['scenes' => [
        ['position' => 1, 'characters' => ['mia', 'dad'], 'picture_prompt' => $first, 'added' => []],
        ['position' => 2, 'characters' => [], 'picture_prompt' => 'A tall oak tree in the park.', 'added' => []],
    ]];
    CastRetagAgent::fake([
        new StructuredTextResponse($answer('A girl with curly hair and [dad] at the park.'), '{}', new TextUsage(10, 10), new Meta('anthropic', 'claude-sonnet-5-6')),
        new StructuredTextResponse($answer('[mia] and [dad] at the park.'), '{}', new TextUsage(10, 10), new Meta('anthropic', 'claude-sonnet-5-6')),
    ])->preventStrayPrompts();

    $report = app(LessonCastRetagger::class)->retag($lesson->fresh());
    $scenes = $lesson->scenes()->orderBy('position')->get();

    expect($report['changed'])->toBe(2)
        ->and($scenes[0]->image_prompt)->toBe('[mia] and [dad] at the park.')
        ->and($scenes[0]->characters)->toBe(['mia', 'dad'])
        ->and($scenes[1]->characters)->toBe([])
        ->and($scenes->pluck('caption')->all())->toBe($captions)
        ->and($lesson->refresh()->generation_meta['cast_retag']['before'][1])->toBe('A cheerful girl of about seven with curly dark hair and her father at the park.');

    CastRetagAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Your previous answer was rejected') && str_contains($prompt->prompt, "heroine's look"));
});

it('shows the cast page to staff and lets only admins regenerate a sheet', function () {
    Queue::fake();
    LessonCastMember::query()->create(['persona' => 'mia', 'sheet_path' => 'lessons/cast/mia-sheet-abc.png', 'sheet_meta' => ['generated_at' => '2026-12-23T20:00:00+00:00', 'references' => 'existing pictures']]);

    $this->actingAs(User::factory()->staff()->create());
    $this->get('/admin/lesson-cast')->assertOk()
        ->assertSee('Grand-maman')
        ->assertSee('mia-sheet-abc.png')
        ->assertSee('no beard, no stubble, no moustache');

    Livewire::test(LessonCastPage::class)->call('regenerateSheet', 'grandpa');
    Queue::assertPushed(RegenerateCastSheetJob::class, fn (RegenerateCastSheetJob $job) => $job->persona === 'grandpa');

    Queue::fake();
    $this->actingAs(User::factory()->support()->create());
    Livewire::test(LessonCastPage::class)->call('regenerateSheet', 'grandpa');
    Queue::assertNothingPushed();
});

it('stops the run when the prepaid credits are used up, or checks again hourly with --wait-for-quota', function () {
    LessonCategory::factory()->create(['slug' => 'science-nature']);
    $lesson = castTestLesson(2, withPictures: true);
    $lesson->forceFill(['slug' => 'magnets', 'thumbnail_path' => $lesson->scenes->first()->image_path, 'generation_meta' => ['brief' => app(StarterBriefs::class)->all()['magnets']->toArray()]])->save();
    castTestFakeGemini(fn (Request $request) => Http::response(['error' => ['message' => 'Your prepayment credits are depleted.']], 402));

    $this->artisan('lessons:generate', ['--brief' => ['magnets', 'penguins'], '--only' => 'audio'])
        ->expectsOutputToContain('prepaid credits are used up: stopping the run')
        ->assertFailed();
    Sleep::assertNeverSlept();
    expect(Lesson::query()->where('slug', 'penguins')->first()?->generation_meta['state'] ?? null)->not->toBe(LessonGenerator::STATE_FAILED);

    $this->artisan('lessons:generate', ['--brief' => ['magnets'], '--only' => 'audio', '--wait-for-quota' => true])
        ->expectsOutputToContain('waiting 3600 s')
        ->assertFailed();
    Sleep::assertSleptTimes(GenerateLessonsCommand::MAX_BILLING_WAITS);
});
