<?php

use App\Modules\Lessons\Generation\FfmpegNarrationEncoder;
use App\Modules\Lessons\Generation\GeminiClient;
use App\Modules\Lessons\Generation\GeminiQuotaException;
use App\Modules\Lessons\Generation\LessonBrief;
use App\Modules\Lessons\Generation\LessonCast;
use App\Modules\Lessons\Generation\PictureProcessor;
use App\Modules\Lessons\Generation\ScriptPrompts;
use App\Modules\Lessons\Generation\ScriptValidator;
use App\Modules\Lessons\Generation\StarterBriefs;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;

/**
 * Lesson generator building blocks: starter briefs, picture conversion, ffmpeg encoding, the
 * Gemini request formats, and the validator's sentence / word helpers.
 */
it('ships 30 valid starter briefs, 5 per category', function () {
    $briefs = app(StarterBriefs::class)->all('starter');
    $perCategory = collect($briefs)->countBy(fn (LessonBrief $brief) => $brief->category)->all();

    expect($briefs)->toHaveCount(30)
        ->and($perCategory)->toBe(['health-body' => 5, 'animals' => 5, 'science-nature' => 5, 'space' => 5, 'safety' => 5, 'everyday-skills' => 5]);

    foreach ($briefs as $brief) {
        expect(mb_strlen($brief->topic))->toBeGreaterThan(200)
            ->and($brief->minAge)->not->toBeNull();
    }

    expect($briefs['fire-safety']->topic)->toContain('911')
        ->and($briefs['brushing-teeth']->topic)->toContain('pea-sized')->toContain('two minutes');
});

it('ships 18 valid batch-2 briefs, 3 per category, after the starter ones', function () {
    $starter = app(StarterBriefs::class);
    $batch2 = $starter->all('batch2');
    $perCategory = collect($batch2)->countBy(fn (LessonBrief $brief) => $brief->category)->all();

    expect($batch2)->toHaveCount(18)
        ->and($perCategory)->toBe(['health-body' => 3, 'animals' => 3, 'science-nature' => 3, 'space' => 3, 'safety' => 3, 'everyday-skills' => 3])
        ->and($starter->sets())->toBe(['starter', 'batch2', 'batch3']);

    foreach ($batch2 as $brief) {
        expect(mb_strlen($brief->topic))->toBeGreaterThan(200)
            ->and($brief->minAge)->not->toBeNull()
            ->and($brief->sort)->toBeGreaterThan(5);
    }

    expect($batch2['water-safety']->topic)->toContain('911');
});

it('ships 24 valid batch-3 briefs, 4 per category, after the batch-2 ones, with no slug repeated', function () {
    $starter = app(StarterBriefs::class);
    $batch3 = $starter->all('batch3');
    $perCategory = collect($batch3)->countBy(fn (LessonBrief $brief) => $brief->category)->all();
    $slugs = [...array_keys($starter->all('starter')), ...array_keys($starter->all('batch2')), ...array_keys($batch3)];

    expect($batch3)->toHaveCount(24)
        ->and($perCategory)->toBe(['health-body' => 4, 'animals' => 4, 'science-nature' => 4, 'space' => 4, 'safety' => 4, 'everyday-skills' => 4])
        ->and($slugs)->toHaveCount(72)
        ->and(array_unique($slugs))->toHaveCount(72)
        ->and(array_keys($starter->all()))->toBe($slugs);

    foreach ($batch3 as $brief) {
        expect(mb_strlen($brief->topic))->toBeGreaterThan(200)
            ->and($brief->minAge)->not->toBeNull()
            ->and($brief->sort)->toBeGreaterThan(8);
    }

    expect($batch3['electricity-safety']->topic)->toContain('911');
});

it('rejects an unknown brief file and a slug repeated across files', function () {
    expect(fn () => app(StarterBriefs::class)->all('nope'))->toThrow(RuntimeException::class, 'Unknown brief file [nope]');

    config(['lessons.generation.briefs_files' => ['a' => database_path('data/lessons/starter.php'), 'b' => database_path('data/lessons/starter.php')]]);

    expect(fn () => app(StarterBriefs::class)->all())->toThrow(RuntimeException::class, 'Duplicate brief slug [brushing-teeth]');
});

it('validates a brief and derives its slug from the topic', function () {
    $brief = LessonBrief::fromArray(['category' => 'animals', 'topic' => 'How octopuses change colour to hide in the sea', 'min_age' => 6, 'max_age' => 12]);

    expect($brief->slug)->toBe('how-octopuses-change-colour-to-hide')
        ->and($brief->ageLabel())->toBe('6–12')
        ->and(LessonBrief::fromArray(['slug' => 'a-b', 'category' => 'x', 'topic' => str_repeat('fact ', 10)])->ageLabel())->toBe('all ages (children, teens and adults together)');

    expect(fn () => LessonBrief::fromArray(['slug' => 'Bad Slug', 'category' => 'x', 'topic' => 'short']))->toThrow(ValidationException::class);
    expect(fn () => LessonBrief::fromArray(['slug' => 'ok', 'category' => 'x', 'topic' => str_repeat('fact ', 10), 'min_age' => 10, 'max_age' => 5]))->toThrow(ValidationException::class);
});

it('converts a generated picture to a 1280x720 WebP and a 480x270 thumbnail', function () {
    $image = imagecreatetruecolor(1024, 1024);
    imagefilledrectangle($image, 0, 0, 1024, 1024, imagecolorallocate($image, 200, 220, 240));
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();

    $processor = new PictureProcessor;
    $scene = getimagesizefromstring($processor->scene($png));
    $thumb = getimagesizefromstring($processor->thumbnail($png));

    expect([$scene[0], $scene[1], $scene['mime']])->toBe([1280, 720, 'image/webp'])
        ->and([$thumb[0], $thumb[1], $thumb['mime']])->toBe([480, 270, 'image/webp'])
        ->and(strlen($processor->scene($png)))->toBeLessThan(PictureProcessor::MAX_SCENE_BYTES)
        ->and(substr($processor->png($png), 1, 3))->toBe('PNG');

    expect(fn () => $processor->scene('not an image'))->toThrow(RuntimeException::class, 'could not be read');
});

it('encodes raw PCM to MP3 with ffmpeg and measures it', function () {
    if (! Process::run(['ffmpeg', '-version'])->successful()) {
        $this->markTestSkipped('ffmpeg is not installed in this environment.');
    }

    // 1.5 s of a 440 Hz tone, 16-bit 24 kHz mono, with 0.5 s of silence before and after.
    $samples = '';
    for ($i = 0; $i < 24000 * 2.5; $i++) {
        $value = ($i >= 12000 && $i < 48000) ? (int) (8000 * sin(2 * M_PI * 440 * $i / 24000)) : 0;
        $samples .= pack('v', $value & 0xFFFF);
    }

    $result = (new FfmpegNarrationEncoder)->encode($samples, 'audio/l16;rate=24000');

    expect(substr($result['mp3'], 0, 3) === 'ID3' || (ord($result['mp3'][0]) === 0xFF))->toBeTrue()
        ->and($result['duration_ms'])->toBeGreaterThan(1300)->toBeLessThan(1900);
});

it('reports ffmpeg failures', function () {
    Process::fake(['*' => Process::result('', 'Invalid data found', 1)]);

    expect(fn () => (new FfmpegNarrationEncoder)->encode('RIFFxxxx', 'audio/wav'))->toThrow(RuntimeException::class, 'ffmpeg failed: Invalid data found');
});

it('sends the documented Gemini request formats and reads the answers', function () {
    config(['ai.providers.gemini.key' => 'k-123']);
    Http::fake(['generativelanguage.googleapis.com/v1beta/interactions' => Http::sequence()
        ->push(['steps' => [['type' => 'thought', 'content' => []], ['type' => 'model_output', 'content' => [['type' => 'image', 'data' => base64_encode('PNGDATA'), 'mime_type' => 'image/png']]]], 'usage' => ['total_input_tokens' => 10, 'total_output_tokens' => 1100]])
        ->push(['steps' => [['type' => 'model_output', 'content' => [['type' => 'audio', 'data' => base64_encode('PCM')]]]]])
        ->push(['status' => 'completed', 'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'I cannot draw that.']]]]]),
    ]);

    $client = new GeminiClient;
    $picture = $client->picture('A cat on a mat.', 'REF');
    $speech = $client->speech('Bonjour!', 'Sulafat', 'warm');

    expect($picture)->toBe(['bytes' => 'PNGDATA', 'mime' => 'image/png', 'usage' => ['input_tokens' => 10, 'output_tokens' => 1100]])
        ->and($speech['bytes'])->toBe('PCM')
        ->and(fn () => $client->picture('x'))->toThrow(RuntimeException::class, 'Gemini returned no picture (status completed): I cannot draw that.');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://generativelanguage.googleapis.com/v1beta/interactions'
        && $request->header('x-goog-api-key') === ['k-123']
        && $request['model'] === config('lessons.generation.image_model')
        && $request['response_format'] === ['type' => 'image', 'mime_type' => 'image/png', 'aspect_ratio' => '16:9', 'image_size' => '1K']
        && ($request['input'][1] ?? null) === ['type' => 'image', 'mime_type' => 'image/png', 'data' => base64_encode('REF')]);
    Http::assertSent(fn (Request $request) => $request['model'] === config('lessons.generation.tts_model')
        && $request['input'][0]['content'][0] === ['type' => 'text', 'text' => 'Bonjour!', 'annotations' => [['type' => 'speech_metadata', 'style' => 'warm']]]
        && $request['generation_config'] === ['speech_config' => [['voice' => 'Sulafat']]]
        && $request['response_format'] === ['type' => 'audio']);
});

it('turns Gemini HTTP errors into readable messages without the key', function () {
    Sleep::fake();
    config(['ai.providers.gemini.key' => 'secret-key-value']);
    Http::fake(['*' => Http::response(['error' => ['message' => 'API key not valid.']], 400)]);

    try {
        (new GeminiClient)->speech('Hi', 'Sulafat', 'warm');
        $this->fail('No exception.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('Gemini error 400: API key not valid.')->not->toContain('secret-key-value');
    }
});

it('counts sentences and words like the narrator reads them', function () {
    expect(ScriptValidator::sentenceCount('Brush at 7 a.m. and before bed. That is twice a day!'))->toBe(2)
        ->and(ScriptValidator::sentenceCount('Un. Deux. Trois.'))->toBe(3)
        ->and(ScriptValidator::sentenceCount('« Bonjour! » Comment ça va?'))->toBe(2)
        ->and(ScriptValidator::wordCount("  Deux  minutes,\nmatin et soir. "))->toBe(5);
});

it('accepts a clean script, including 911 and ordinary words', function () {
    $scene = fn (int $i) => [
        'caption' => ['en' => "If there is a fire, get out and call 911 from outside. Scene {$i}.", 'fr' => "S'il y a un feu, sors dehors et appelle le 911. Scène {$i}."],
        'picture_prompt' => '[mia], [mom] and [dad] at their meeting place outside the house, under a tree, everyone smiling.',
        'characters' => ['mia', 'mom', 'dad'],
        'alt' => ['en' => 'A family outside.', 'fr' => 'Une famille dehors.'],
        'motion' => 'zoom_in',
    ];
    $question = [
        'question' => ['en' => 'Which number do you call?', 'fr' => 'Quel numéro appelles-tu?'],
        'choices_en' => ['911', '411', '311', '211'], 'choices_fr' => ['911', '411', '311', '211'],
        'correct' => 'a', 'explanation' => ['en' => '911 is for emergencies.', 'fr' => 'Le 911 sert aux urgences.'], 'taught_in_scene' => 1,
    ];

    $result = app(ScriptValidator::class)->validate([
        'title' => ['en' => 'Fire safety', 'fr' => 'La sécurité incendie'],
        'summary' => ['en' => 'Get out, stay out.', 'fr' => 'Sors et reste dehors.'],
        'scenes' => array_map($scene, range(1, 5)),
        'questions' => [$question, $question, $question],
    ], 5, 8);

    expect($result['errors'])->toBe([])
        ->and($result['script']['questions'][0]['choices']['en'])->toBe(['911', '411', '311', '211'])
        ->and(ScriptPrompts::HOUSE_STYLE)->toContain('no letters, no words, no numbers');
});

/**
 * A clean 5-scene script whose scene 2 picture prompt (and optionally English alt text) is given.
 *
 * @return array<string, mixed>
 */
function lessonToolsScript(string $picturePrompt, ?string $altEn = null): array
{
    $scene = fn (int $i) => [
        'caption' => ['en' => "Look both ways before you walk. Scene {$i}.", 'fr' => "Regarde des deux côtés avant de marcher. Scène {$i}."],
        'picture_prompt' => $i === 2 ? $picturePrompt : 'A smiling boy of about eight in a blue t-shirt standing on a sidewalk.',
        'characters' => $i === 2 ? array_values(array_unique(array_column(app(LessonCast::class)->tokens($picturePrompt), 'id'))) : [],
        'alt' => ['en' => $i === 2 && $altEn !== null ? $altEn : 'A boy on a sidewalk.', 'fr' => 'Un garçon sur le trottoir.'],
        'motion' => 'still',
    ];
    $question = [
        'question' => ['en' => 'What do you do first?', 'fr' => 'Que fais-tu en premier?'],
        'choices_en' => ['Look both ways', 'Run', 'Close your eyes', 'Jump'], 'choices_fr' => ['Regarder des deux côtés', 'Courir', 'Fermer les yeux', 'Sauter'],
        'correct' => 'a', 'explanation' => ['en' => 'Looking keeps you safe.', 'fr' => 'Regarder te garde en sécurité.'], 'taught_in_scene' => 1,
    ];

    return [
        'title' => ['en' => 'Crossing the street', 'fr' => 'Traverser la rue'],
        'summary' => ['en' => 'Stop, look and listen.', 'fr' => 'Arrête, regarde et écoute.'],
        'scenes' => array_map($scene, range(1, 5)),
        'questions' => [$question, $question, $question],
    ];
}

it('rejects picture prompts that break the picture and people rules', function (string $prompt, string $reason, ?string $alt = null) {
    $result = app(ScriptValidator::class)->validate(lessonToolsScript($prompt, $alt), 5, 8);

    expect($result['script'])->toBeNull()
        ->and(implode(' ', $result['errors']))->toContain($reason);
})->with([
    'hijab' => ['A smiling girl in a hijab reading a blank book at a table.', 'head covering'],
    'veil' => ['A woman wearing a veil walking in a park.', 'head covering'],
    'turban' => ['A man in a turban crossing a quiet street.', 'head covering'],
    'church' => ['[mia] and [dad] walking past a church on a sunny morning.', 'religio'],
    'temple' => ['Children visiting a temple on a sunny morning.', 'religious, cult'],
    'praying' => ['A boy praying before he eats his lunch at the table.', 'religious, cult'],
    'a cross' => ['A bedroom wall with a cross above a tidy bed.', 'religious, cult'],
    'traditional clothes' => ['A neighbour in traditional clothes cooking soup.', 'ethnic or traditional clothing'],
    'kimono' => ['A girl in a kimono watering plants in a garden.', 'ethnic or traditional clothing'],
    'big beard' => ['A man with a big beard helping a boy tie his shoes.', 'facial hair'],
    'stubble' => ['[dad] with light stubble helping [leo] tie his shoes.', 'facial hair'],
    'family member without a token' => ['A girl and her father walking to school.', 'family member in words'],
    'heroine described instead of token' => ['A cheerful girl with curly dark hair reading on a sofa.', "heroine's look"],
    'bare cast name' => ['Mia reading a plain blank book on a sofa.', 'without its token'],
    'unknown cast id' => ['[auntie] reading a plain blank book on a sofa.', 'unknown cast id'],
    'unknown outfit' => ['[mia:swimsuit] reading a plain blank book on a sofa.', 'unknown outfit'],
    'aggressive face' => ['A man with an aggressive face shouting at a dog.', 'aggressive face'],
    'pride flag' => ['A house with a pride flag in the window, sunny day.', 'sexuality or LGBTQ+'],
    'mixed-race family' => ['A mixed-race group having a picnic on the grass.', 'mixed-ethnicity family'],
    'alt text' => ['[mia] and [mom] walking in a park on a sunny day.', 'head covering', 'A girl and her mother in a headscarf.'],
]);

it('allows ordinary picture prompts, including crossing the street', function (string $prompt) {
    $result = app(ScriptValidator::class)->validate(lessonToolsScript($prompt), 5, 8);

    expect($result['errors'])->toBe([]);
})->with([
    '[mia:hoodie] waiting to cross the street at a crosswalk with [dad].',
    'Children sitting cross-legged on a classroom rug, smiling.',
    '[mia] and [dad] getting ready to cross with the green light, holding hands.',
    'A praying mantis on a green leaf in a sunny garden.',
    '[mia:winter] building a snowman with [mom] and [leo:winter].',
    'A clean-shaven crossing guard in a yellow vest, no beard, helping children at a crosswalk.',
    '[grandpa:outdoor] and [mia] riding bikes with helmets in a park.',
    'Kids looking at a rainbow in the sky after the rain.',
]);

it('puts the picture and people rules in every picture prompt and in the script instructions', function () {
    expect((new ScriptPrompts)->picturePrompt('A girl watering plants.'))
        ->toContain('ordinary modern casual clothes')
        ->toContain('no head coverings except weather or safety gear')
        ->toContain('always clean-shaven with a smooth face - no beard, no stubble, no moustache')
        ->toContain('all members of one family share the same ethnicity and skin tone')
        ->toContain('never angry or aggressive faces');

    expect((new ScriptPrompts)->instructions())
        ->toContain('No religious, cult or ideological content or symbols at all')
        ->toContain('hijab, veil, turban');
});

it('waits out a per-minute Gemini rate limit, using the suggested delay', function () {
    Sleep::fake();
    config(['ai.providers.gemini.key' => 'k']);
    Http::fake(['*' => Http::sequence()
        ->push(['error' => ['message' => 'Resource exhausted: requests per minute.', 'details' => [['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '37s']]]], 429)
        ->push(['error' => ['message' => 'Resource exhausted: requests per minute.']], 429)
        ->push(['steps' => [['content' => [['type' => 'audio', 'data' => base64_encode('PCM')]]]]]),
    ]);

    expect((new GeminiClient)->speech('Hi', 'Sulafat', 'warm')['bytes'])->toBe('PCM');

    Sleep::assertSequence([Sleep::for(38)->seconds(), Sleep::for(30)->seconds()]);
});

it('stops at once on a daily or zero quota, and after too many waits', function () {
    Sleep::fake();
    config(['ai.providers.gemini.key' => 'k', 'lessons.generation.rate_limit_waits' => 2]);
    Http::fake(['*' => Http::sequence()
        ->push(['error' => ['message' => 'Rate limit exceeded for model x (limit: 0 requests per day on Free Tier).']], 429)
        ->push(['error' => ['message' => 'per minute']], 429)
        ->push(['error' => ['message' => 'per minute']], 429)
        ->push(['error' => ['message' => 'per minute']], 429),
    ]);

    expect(fn () => (new GeminiClient)->picture('x'))->toThrow(GeminiQuotaException::class, 'limit: 0 requests per day');
    Sleep::assertNeverSlept();

    expect(fn () => (new GeminiClient)->picture('x'))->toThrow(GeminiQuotaException::class, 'per minute');
    Sleep::assertSleptTimes(2);
});
