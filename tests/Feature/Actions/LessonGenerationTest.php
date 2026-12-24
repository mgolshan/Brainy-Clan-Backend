<?php

use App\Modules\Content\Models\ContentItem;
use App\Modules\Lessons\Generation\GeminiClient;
use App\Modules\Lessons\Generation\Jobs\GenerateLessonJob;
use App\Modules\Lessons\Generation\Jobs\RegenerateLessonMediaJob;
use App\Modules\Lessons\Generation\LessonBrief;
use App\Modules\Lessons\Generation\LessonGenerator;
use App\Modules\Lessons\Generation\LessonScriptAgent;
use App\Modules\Lessons\Generation\NarrationEncoder;
use App\Modules\Lessons\Generation\QueueLessonGeneration;
use App\Modules\Lessons\Generation\ScriptPrompts;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Models\LessonScene;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;

/**
 * Watch & Learn lesson generator: script (faked Claude), pictures and narration (faked Gemini REST,
 * fake encoder), validation and content rules, length range, idempotency, resuming, regeneration.
 */
beforeEach(function () {
    config([
        'ai.providers.anthropic.key' => 'test-anthropic',
        'ai.providers.gemini.key' => 'test-gemini',
        'lessons.media.disk' => 'media',
        'lessons.generation.image_reference' => false,
        // One TTS request per clip here; the batch narration has its own tests (LessonCastTest).
        'lessons.generation.tts_batch' => false,
        'lessons.generation.estimate_window' => [20, 170],
    ]);
    Storage::fake('media');
    Sleep::fake();
    $this->gemini = null;
    $this->category = LessonCategory::factory()->create(['slug' => 'health-body', 'name' => ['en' => 'Health & body', 'fr' => 'Santé et corps']]);
    $this->clipMs = 9000;
    app()->instance(NarrationEncoder::class, new class($this) implements NarrationEncoder
    {
        public int $calls = 0;

        public function __construct(private readonly object $test) {}

        public function encode(string $audio, string $mime): array
        {
            $this->calls++;

            return ['mp3' => 'ID3fake-mp3-'.md5($audio), 'duration_ms' => is_callable($this->test->clipMs) ? ($this->test->clipMs)($this->calls) : $this->test->clipMs];
        }
    });
});

/**
 * A valid script: $scenes scenes of ~20 words each, 3 questions.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function lessonGenScript(int $scenes = 6, array $overrides = []): array
{
    $list = [];

    for ($i = 1; $i <= $scenes; $i++) {
        $list[] = [
            'caption' => [
                'en' => "Scene {$i} teaches that brushing twice a day for two minutes keeps teeth strong and clean. Germs do not like it!",
                'fr' => "La scène {$i} t'apprend que brosser tes dents deux fois par jour pendant deux minutes les garde fortes et propres.",
            ],
            'picture_prompt' => "[mia] brushing her teeth at a bathroom sink, scene {$i}.",
            'characters' => ['mia'],
            'alt' => ['en' => "A girl brushing her teeth ({$i}).", 'fr' => "Une fille se brosse les dents ({$i})."],
            'motion' => LessonScene::MOTIONS[$i % 5],
        ];
    }

    $question = fn (int $n) => [
        'question' => ['en' => "How long should you brush ({$n})?", 'fr' => "Combien de temps dois-tu te brosser les dents ({$n})?"],
        'choices_en' => ['Two minutes', 'Ten seconds', 'One hour', 'Half a day'],
        'choices_fr' => ['Deux minutes', 'Dix secondes', 'Une heure', 'Une demi-journée'],
        'correct' => 'a',
        'explanation' => ['en' => 'Two minutes cleans every tooth.', 'fr' => 'Deux minutes nettoient chaque dent.'],
        'taught_in_scene' => 2,
    ];

    return array_replace([
        'title' => ['en' => 'Why we brush our teeth', 'fr' => 'Pourquoi on se brosse les dents'],
        'summary' => ['en' => 'Germs, sugar and a two-minute habit.', 'fr' => 'Les microbes, le sucre et deux minutes.'],
        'scenes' => $list,
        'questions' => [$question(1), $question(2), $question(3)],
    ], $overrides);
}

/**
 * @param  list<array<string, mixed>|string>  $scripts  scripts (or raw text for a malformed answer)
 */
function lessonGenFakeScripts(array $scripts): void
{
    LessonScriptAgent::fake(array_map(
        fn ($script) => is_array($script)
            ? new StructuredTextResponse($script, (string) json_encode($script), new TextUsage(3000, 5000), new Meta('anthropic', 'claude-opus-5-6'))
            : new StructuredTextResponse([], $script, new TextUsage(3000, 10), new Meta('anthropic', 'claude-opus-5-6')),
        $scripts,
    ))->preventStrayPrompts();
}

function lessonGenPng(int $width = 1376, int $height = 768): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, 120, 180, 220));
    imagefilledellipse($image, (int) ($width / 2), (int) ($height / 2), 300, 300, imagecolorallocate($image, 250, 200, 90));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * Fakes the Gemini Interactions endpoint (pictures and speech). `test()->gemini` may hold a closure
 * (Request) => response|null that answers first (set it later in a test to change the answers).
 */
function lessonGenFakeGemini(): void
{
    $png = base64_encode(lessonGenPng());

    Http::fake(['generativelanguage.googleapis.com/*' => function (Request $request) use ($png) {
        $override = test()->gemini;

        if ($override instanceof Closure && ($response = $override($request)) !== null) {
            return $response;
        }

        if (($request->data()['response_format']['type'] ?? null) === 'image') {
            return Http::response(['status' => 'completed', 'steps' => [['type' => 'model_output', 'content' => [['type' => 'image', 'data' => $png, 'mime_type' => 'image/png']]]], 'usage' => ['total_input_tokens' => 300, 'total_output_tokens' => 1120]]);
        }

        $pcm = base64_encode(str_repeat("\x00\x01", 2400));

        return Http::response(['status' => 'completed', 'steps' => [['type' => 'model_output', 'content' => [['type' => 'audio', 'data' => $pcm, 'mime_type' => 'audio/l16;rate=24000']]]], 'usage' => ['total_input_tokens' => 20, 'total_output_tokens' => 250]]);
    }]);
}

function lessonGenBrief(array $overrides = []): LessonBrief
{
    return LessonBrief::fromArray([
        'slug' => 'brushing-teeth',
        'category' => 'health-body',
        'sort' => 1,
        'min_age' => 4,
        'max_age' => 10,
        'topic' => 'Why and how we brush our teeth: twice a day, two minutes, pea-sized fluoride toothpaste.',
        ...$overrides,
    ]);
}

function lessonGenRun(?LessonBrief $brief = null, array $steps = LessonGenerator::STEPS): Lesson
{
    $generator = app(LessonGenerator::class);
    $lesson = $generator->prepare($brief ?? lessonGenBrief());
    $generator->run($lesson, $steps);

    return $lesson->refresh();
}

it('generates a complete lesson in review: scenes, pictures, narration and questions', function () {
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();

    $lesson = lessonGenRun();

    expect($lesson->status)->toBe(Lesson::STATUS_REVIEW)
        ->and($lesson->source)->toBe(Lesson::SOURCE_AI)
        ->and($lesson->lesson_category_id)->toBe($this->category->id)
        ->and($lesson->title)->toBe(['en' => 'Why we brush our teeth', 'fr' => 'Pourquoi on se brosse les dents'])
        ->and($lesson->min_age)->toBe(4)
        ->and($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_READY)
        ->and($lesson->generation_meta['error'])->toBeNull()
        ->and($lesson->generation_meta['prompt_version'])->toBe(ScriptPrompts::PROMPT_VERSION)
        ->and($lesson->generation_meta['models'])->toBe(['script' => 'claude-opus-5-6', 'image' => config('lessons.generation.image_model'), 'tts' => config('lessons.generation.tts_model')])
        ->and($lesson->generation_meta['voice'])->toBe(config('lessons.generation.tts_voice'))
        ->and($lesson->generation_meta['usage'])->toMatchArray(['script_calls' => 1, 'script_input_tokens' => 3000, 'script_output_tokens' => 5000, 'image_calls' => 6, 'tts_calls' => 12])
        ->and($lesson->generation_meta['durations_seconds'])->toBe(['en' => 57.6, 'fr' => 57.6])
        ->and($lesson->generation_meta['brief']['slug'])->toBe('brushing-teeth');

    $scenes = $lesson->scenes()->get();
    expect($scenes)->toHaveCount(6);

    foreach ($scenes as $scene) {
        expect($scene->image_path)->toStartWith("lessons/{$lesson->uuid}/s{$scene->position}-")->toEndWith('.webp')
            ->and(Storage::disk('media')->exists($scene->image_path))->toBeTrue()
            ->and(array_keys($scene->audio_paths))->toBe(['en', 'fr'])
            ->and($scene->audio_paths['fr'])->toStartWith("lessons/{$lesson->uuid}/s{$scene->position}-fr-")->toEndWith('.mp3')
            ->and(Storage::disk('media')->exists($scene->audio_paths['en']))->toBeTrue()
            ->and($scene->audio_durations_ms)->toBe(['en' => 9000, 'fr' => 9000])
            ->and($scene->image_prompt)->not->toContain('Art style');
    }

    $picture = getimagesizefromstring((string) Storage::disk('media')->get($scenes[0]->image_path));
    $thumb = getimagesizefromstring((string) Storage::disk('media')->get($lesson->thumbnail_path));
    expect([$picture[0], $picture[1], $picture['mime']])->toBe([1280, 720, 'image/webp'])
        ->and([$thumb[0], $thumb[1]])->toBe([480, 270]);

    $questions = ContentItem::query()->where('lesson_id', $lesson->id)->orderBy('lesson_position')->orderBy('locale')->get();
    expect($questions)->toHaveCount(6)
        ->and($questions->pluck('locale')->all())->toBe(['en', 'fr', 'en', 'fr', 'en', 'fr'])
        ->and($questions->pluck('lesson_position')->unique()->values()->all())->toBe([1, 2, 3])
        ->and($questions[0]->translation_group)->toBe($questions[1]->translation_group)
        ->and($questions[0]->translation_group)->not->toBe($questions[2]->translation_group)
        ->and($questions[0]->type_key)->toBe('multiple_choice')
        ->and($questions[0]->category_id)->toBe($this->category->content_category_id)
        ->and($questions[0]->status)->toBe(ContentItem::STATUS_DRAFT)
        ->and($questions[0]->source)->toBe('ai')
        ->and($questions[1]->payload['choices'][0])->toBe(['id' => 'a', 'text' => 'Deux minutes'])
        ->and($questions[1]->answer)->toBe(['choice_id' => 'a', 'explanation' => 'Deux minutes nettoient chaque dent.']);

    // Every picture prompt ends with the house style; every clip uses the same voice and a style annotation.
    Http::assertSent(fn (Request $request) => ($request->data()['response_format']['type'] ?? null) === 'image'
        && str_contains($request->data()['input'][0]['text'], 'absolutely no text')
        && $request->data()['response_format']['aspect_ratio'] === '16:9'
        && $request->header('x-goog-api-key') === ['test-gemini']);
    Http::assertSent(fn (Request $request) => ($request->data()['response_format']['type'] ?? null) === 'audio'
        && $request->data()['generation_config']['speech_config'][0]['voice'] === config('lessons.generation.tts_voice')
        && $request->data()['input'][0]['content'][0]['annotations'][0]['type'] === 'speech_metadata');
    Http::assertSentCount(18);
});

it('sends the owner content rules and the brief to the script model', function () {
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();

    lessonGenRun(null, ['script']);

    LessonScriptAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'pea-sized fluoride toothpaste')
        && str_contains($prompt->prompt, "Learners' ages: 4–10")
        && str_contains($prompt->prompt, 'between 30 and 180 seconds'));

    expect((new ScriptPrompts)->instructions())
        ->toContain('No woke culture, No hate, No brain washing, No political or cultural bias, No misinformation, No sexual contents, No trangender or LGBTQ+ related contents')
        ->toContain('call 911')
        ->toContain('"tu" (never "vous")');
});

it('retries a malformed script with the problems, then fails with a clear error', function () {
    $broken = lessonGenScript(3, ['questions' => []]);
    lessonGenFakeScripts([$broken, 'not json at all', $broken]);
    lessonGenFakeGemini();

    $lesson = lessonGenRun();

    expect($lesson->status)->toBe(Lesson::STATUS_DRAFT)
        ->and($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_FAILED)
        ->and($lesson->generation_meta['step'])->toBe('script')
        ->and($lesson->generation_meta['error'])->toContain('rejected after 3 attempt(s)')
        ->and($lesson->generation_meta['error'])->toContain('Write 5 to 8 scenes (got 3)')
        ->and($lesson->generation_meta['error'])->toContain('Write exactly 3 questions (got 0)')
        ->and($lesson->generation_meta['usage']['script_calls'])->toBe(3)
        ->and($lesson->scenes()->count())->toBe(0);

    LessonScriptAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Your previous attempt was rejected') && str_contains($prompt->prompt, 'did not return the expected JSON'));
    Http::assertNothingSent();
});

it('fails clearly when the model answers nothing usable', function () {
    lessonGenFakeScripts(['', '', '']);
    lessonGenFakeGemini();

    $lesson = lessonGenRun();

    expect($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_FAILED)
        ->and($lesson->generation_meta['error'])->toContain('did not return the expected JSON');
});

it('rejects scripts that break the content rules', function (Closure $break, string $reason) {
    $bad = lessonGenScript(6);
    $break($bad);
    lessonGenFakeScripts([$bad, $bad, $bad]);
    lessonGenFakeGemini();

    $lesson = lessonGenRun();

    expect($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_FAILED)
        ->and($lesson->generation_meta['error'])->toContain($reason)
        ->and($lesson->scenes()->count())->toBe(0);
})->with([
    'LGBTQ+ topic' => [function (array &$s) {
        $s['scenes'][2]['caption']['en'] = 'Some families celebrate LGBTQ pride.';
    }, 'LGBTQ+'],
    'politics' => [function (array &$s) {
        $s['questions'][0]['explanation']['en'] = 'The government says so.';
    }, 'politics or activism'],
    'sexual content' => [function (array &$s) {
        $s['scenes'][1]['alt']['en'] = 'A sexy picture.';
    }, 'sexual content'],
    'brand name' => [function (array &$s) {
        $s['scenes'][1]['caption']['en'] = 'Use Colgate every day.';
    }, 'brand or company name'],
    'wrong emergency number' => [function (array &$s) {
        $s['scenes'][3]['caption']['en'] = 'In an emergency, call 112 right away.';
    }, 'emergency number other than 911'],
    'vous in French' => [function (array &$s) {
        $s['scenes'][0]['caption']['fr'] = 'Bonjour! Aujourd\'hui vous allez apprendre.';
    }, '"vous"'],
    'vous verb form in French' => [function (array &$s) {
        $s['scenes'][0]['caption']['fr'] = 'Trouvez deux sorties chez toi.';
    }, '"vous" verb form'],
    'inclusive writing' => [function (array &$s) {
        $s['scenes'][0]['caption']['fr'] = 'Les ami·e·s se brossent les dents.';
    }, 'inclusive writing'],
    'text in a picture' => [function (array &$s) {
        $s['scenes'][0]['picture_prompt'] = 'A poster that says "Brush your teeth" on the bathroom wall.';
    }, 'writing in the picture'],
    'three sentences' => [function (array &$s) {
        $s['scenes'][0]['caption']['en'] = 'One. Two. Three.';
    }, 'more than 2 sentences'],
    'three choices' => [function (array &$s) {
        $s['questions'][1]['choices_fr'] = ['Un', 'Deux', 'Trois'];
    }, 'exactly 4 non-empty choices in fr'],
]);

it('asks again when the estimated narration is out of range, before paying for media', function () {
    $long = lessonGenScript(8);

    foreach ($long['scenes'] as &$scene) {
        $scene['caption']['en'] = 'Brushing keeps teeth strong and clean every day, and germs, sugar, plaque and acid all stay away when you brush carefully along the gums and on every tooth surface, front and back, top and bottom.';
    }
    unset($scene);

    lessonGenFakeScripts([$long, lessonGenScript(6)]);
    lessonGenFakeGemini();
    config(['lessons.generation.estimate_window' => [45, 70]]);

    $lesson = lessonGenRun();

    expect($lesson->status)->toBe(Lesson::STATUS_REVIEW)
        ->and($lesson->generation_meta['usage']['script_calls'])->toBe(2)
        ->and($lesson->generation_meta['attempts']['script'])->toBe(2);

    LessonScriptAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'The en narration is too long'));
});

it('rewrites the script when the measured narration is too long, then saves it in range', function () {
    lessonGenFakeScripts([lessonGenScript(6), lessonGenScript(5)]);
    lessonGenFakeGemini();
    // First lesson version: 6 scenes × 31 s ≈ 190 s (too long); second: 5 × 20 s.
    $this->clipMs = fn (int $call) => $call <= 12 ? 31000 : 20000;

    $lesson = lessonGenRun();

    expect($lesson->status)->toBe(Lesson::STATUS_REVIEW)
        ->and($lesson->scenes()->count())->toBe(5)
        ->and($lesson->generation_meta['durations_seconds'])->toEqual(['en' => 103, 'fr' => 103])
        ->and($lesson->generation_meta['attempts']['length'])->toBe(1)
        ->and($lesson->generation_meta['usage']['image_calls'])->toBe(11)
        ->and(ContentItem::query()->where('lesson_id', $lesson->id)->count())->toBe(6)
        // The first version's media is gone from the disk.
        ->and(count(Storage::disk('media')->allFiles("lessons/{$lesson->uuid}")))->toBe(5 + 1 + 10);

    LessonScriptAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Narration length out of range (en 189.6 s, fr 189.6 s'));
});

it('leaves the lesson as a draft with a clear error when the narration stays out of range', function () {
    lessonGenFakeScripts([lessonGenScript(5), lessonGenScript(5), lessonGenScript(5)]);
    lessonGenFakeGemini();
    $this->clipMs = 2000; // 5 × 2.6 s = 13 s

    $lesson = lessonGenRun();

    expect($lesson->status)->toBe(Lesson::STATUS_DRAFT)
        ->and($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_FAILED)
        ->and($lesson->generation_meta['step'])->toBe('length')
        ->and($lesson->generation_meta['error'])->toContain('Narration length out of range (en 13 s, fr 13 s; allowed 30-180 s per language)')
        ->and($lesson->generation_meta['attempts']['length'])->toBe(2);
});

it('uses the configured length range', function () {
    config(['lessons.generation.min_seconds' => 60, 'lessons.generation.max_seconds' => 90, 'lessons.generation.length_attempts' => 0]);
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();
    $this->clipMs = 9000; // 57.6 s < 60 s

    $lesson = app(LessonGenerator::class)->prepare(lessonGenBrief());
    app(LessonGenerator::class)->run($lesson, ['script', 'pictures', 'audio']);
    $lesson->refresh();

    expect($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_FAILED)
        ->and($lesson->generation_meta['error'])->toContain('allowed 60-90 s');
});

it('does not duplicate a lesson or pay again when a brief is rerun', function () {
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();

    $first = lessonGenRun();
    $second = lessonGenRun(lessonGenBrief(['min_age' => 5]));

    expect($second->id)->toBe($first->id)
        ->and(Lesson::query()->where('slug', 'brushing-teeth')->count())->toBe(1)
        ->and($second->min_age)->toBe(5)
        ->and($second->generation_meta['usage']['script_calls'])->toBe(1)
        ->and($second->generation_meta['state'])->toBe(LessonGenerator::STATE_READY);

    Http::assertSentCount(18);
});

it('resumes a failed run and only generates the missing pictures', function () {
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();
    $this->gemini = fn (Request $request) => str_contains((string) ($request->data()['input'][0]['text'] ?? ''), 'scene 4.')
        ? Http::response(['error' => ['message' => 'Internal error']], 500)
        : null;

    $lesson = lessonGenRun();

    expect($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_FAILED)
        ->and($lesson->generation_meta['step'])->toBe('pictures')
        ->and($lesson->generation_meta['error'])->toContain('Scene 4 picture: Gemini error 500: Internal error')
        ->and($lesson->scenes()->whereNotNull('image_path')->count())->toBe(3);

    $this->gemini = null;
    $lesson = lessonGenRun();

    expect($lesson->status)->toBe(Lesson::STATUS_REVIEW)
        ->and($lesson->generation_meta['usage']['script_calls'])->toBe(1)
        ->and($lesson->generation_meta['usage']['image_calls'])->toBe(6)
        ->and($lesson->generation_meta['usage']['tts_calls'])->toBe(12);
});

it('runs a single step with --only semantics and reports the lesson as incomplete', function () {
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();

    $lesson = lessonGenRun(null, ['script']);

    expect($lesson->status)->toBe(Lesson::STATUS_DRAFT)
        ->and($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_INCOMPLETE)
        ->and($lesson->scenes()->count())->toBe(6);
    Http::assertNothingSent();

    $lesson = lessonGenRun(null, ['pictures']);
    expect($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_INCOMPLETE)
        ->and($lesson->thumbnail_path)->not->toBeNull();

    $lesson = lessonGenRun(null, ['audio']);
    expect($lesson->status)->toBe(Lesson::STATUS_REVIEW)
        ->and($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_READY);
});

it('regenerates one picture and one narration clip', function () {
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();
    $lesson = lessonGenRun();
    $scene = $lesson->scenes()->where('position', 1)->with('lesson')->firstOrFail();
    $oldPicture = $scene->image_path;
    $oldThumb = $lesson->thumbnail_path;
    $oldFr = $scene->audio_paths['fr'];

    // A different picture this time.
    $other = base64_encode(lessonGenPng(1024, 1024));
    $this->gemini = fn (Request $request) => ($request->data()['response_format']['type'] ?? null) === 'image'
        ? Http::response(['steps' => [['content' => [['type' => 'image', 'data' => $other]]]]])
        : Http::response(['steps' => [['content' => [['type' => 'audio', 'data' => base64_encode('RIFFnew-clip')]]]]]);
    $this->clipMs = 7000;

    (new RegenerateLessonMediaJob($scene->id, RegenerateLessonMediaJob::PICTURE))->handle(app(LessonGenerator::class));
    (new RegenerateLessonMediaJob($scene->id, RegenerateLessonMediaJob::NARRATION, 'fr'))->handle(app(LessonGenerator::class));

    $scene->refresh();
    $lesson->refresh();

    expect($scene->image_path)->not->toBe($oldPicture)
        ->and(Storage::disk('media')->exists($oldPicture))->toBeFalse()
        ->and(Storage::disk('media')->exists($scene->image_path))->toBeTrue()
        ->and($lesson->thumbnail_path)->not->toBe($oldThumb)
        ->and($scene->audio_paths['fr'])->not->toBe($oldFr)
        ->and($scene->audio_durations_ms)->toBe(['en' => 9000, 'fr' => 7000])
        ->and($lesson->generation_meta['durations_seconds'])->toBe(['en' => 57.6, 'fr' => 55.6])
        ->and($lesson->generation_meta['last_regenerated']['what'])->toBe('narration')
        ->and($lesson->status)->toBe(Lesson::STATUS_REVIEW);
});

it('records a failed regeneration on the lesson', function () {
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();
    $lesson = lessonGenRun();
    $scene = $lesson->scenes()->where('position', 2)->firstOrFail();
    $this->gemini = fn () => Http::response(['error' => ['message' => 'quota exceeded']], 429);

    (new RegenerateLessonMediaJob($scene->id, RegenerateLessonMediaJob::PICTURE))->handle(app(LessonGenerator::class));

    expect($lesson->refresh()->generation_meta['error'])->toContain('Regenerating scene 2 picture failed')->toContain('quota exceeded')
        ->and($scene->refresh()->image_path)->not->toBeNull();
});

it('redoes the chosen steps with force (reset)', function () {
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();
    $lesson = lessonGenRun();
    $paths = $lesson->scenes()->pluck('image_path')->all();

    app(LessonGenerator::class)->reset($lesson, ['pictures']);
    expect($lesson->scenes()->whereNotNull('image_path')->count())->toBe(0)
        ->and($lesson->refresh()->thumbnail_path)->toBeNull()
        ->and(Storage::disk('media')->exists($paths[0]))->toBeFalse();

    $lesson = lessonGenRun(null, ['pictures']);
    expect($lesson->generation_meta['usage']['image_calls'])->toBe(12)
        ->and($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_READY);
});

it('never touches a published lesson', function () {
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();
    $lesson = lessonGenRun();
    $lesson->forceFill(['status' => Lesson::STATUS_PUBLISHED])->save();

    expect(app(LessonGenerator::class)->run($lesson))->toBe(LessonGenerator::SKIPPED)
        ->and(fn () => app(LessonGenerator::class)->prepare(lessonGenBrief()))->toThrow(ValidationException::class, 'published');
});

it('refuses an unknown lesson category', function () {
    expect(fn () => app(LessonGenerator::class)->prepare(lessonGenBrief(['category' => 'nope'])))
        ->toThrow(ValidationException::class, 'Unknown lesson category [nope]');
});

it('fails clearly when the lesson category has no content category for its questions', function () {
    $this->category->forceFill(['content_category_id' => null])->save();
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();

    $lesson = lessonGenRun();

    expect($lesson->generation_meta['error'])->toContain('has no content category');
});

it('queues one job per lesson and continues a lesson that ran out of time', function () {
    Queue::fake();

    $lesson = app(QueueLessonGeneration::class)->handle(lessonGenBrief());

    expect($lesson->generation_meta['state'])->toBe(LessonGenerator::STATE_QUEUED);
    Queue::assertPushed(GenerateLessonJob::class, fn (GenerateLessonJob $job) => $job->lessonId === $lesson->id
        && $job->connection === 'redis-ai' && $job->queue === 'ai');

    // A job whose budget is already spent after the script pauses and queues itself again.
    lessonGenFakeScripts([lessonGenScript(6)]);
    lessonGenFakeGemini();
    config(['lessons.generation.job_budget_seconds' => 0]);
    (new GenerateLessonJob($lesson->id))->handle(app(LessonGenerator::class));

    expect($lesson->refresh()->generation_meta['state'])->toBe(LessonGenerator::STATE_QUEUED)
        ->and($lesson->scenes()->count())->toBe(6);
    Queue::assertPushed(GenerateLessonJob::class, fn (GenerateLessonJob $job) => $job->round === 2);
});

it('refuses to queue without API keys', function () {
    config(['ai.providers.gemini.key' => null]);

    expect(fn () => app(QueueLessonGeneration::class)->handle(lessonGenBrief()))
        ->toThrow(ValidationException::class, 'not configured');
    expect(GeminiClient::isConfigured())->toBeFalse();
});

it('marks the generation failed when the worker dies', function () {
    $lesson = app(LessonGenerator::class)->prepare(lessonGenBrief());
    app(LessonGenerator::class)->meta($lesson, ['state' => LessonGenerator::STATE_RUNNING]);

    (new GenerateLessonJob($lesson->id))->failed(new RuntimeException('timed out'));

    expect($lesson->refresh()->generation_meta['state'])->toBe(LessonGenerator::STATE_FAILED)
        ->and($lesson->generation_meta['error'])->toBe('Job failed: timed out');
});

it('spaces Gemini calls to stay under the per-minute limit of each model', function () {
    config(['lessons.generation.requests_per_minute' => ['tts' => 6, 'image' => 0]]);
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    Http::fake(['*' => Http::response(['outputs' => [['type' => 'audio', 'mime_type' => 'audio/wav', 'data' => base64_encode('RIFFfake')]]])]);
    $client = app(GeminiClient::class);

    $client->speech('One.', 'Sulafat', 'calm');
    $client->speech('Two.', 'Sulafat', 'calm');
    $client->speech('Three.', 'Sulafat', 'calm');

    // 6 per minute = one call every 10 s: the first goes at once, the next two wait 10 s each.
    Sleep::assertSleptTimes(2);
    Sleep::assertSequence([Sleep::usleep(10_000_000), Sleep::usleep(10_000_000)]);
    Http::assertSentCount(3);
});

it('does not pace Gemini calls when the per-minute setting is off', function () {
    config(['lessons.generation.requests_per_minute' => ['tts' => 0, 'image' => 0]]);
    Sleep::fake();
    Http::fake(['*' => Http::response(['outputs' => [['type' => 'audio', 'mime_type' => 'audio/wav', 'data' => base64_encode('RIFFfake')]]])]);

    app(GeminiClient::class)->speech('One.', 'Sulafat', 'calm');
    app(GeminiClient::class)->speech('Two.', 'Sulafat', 'calm');

    Sleep::assertNeverSlept();
});
