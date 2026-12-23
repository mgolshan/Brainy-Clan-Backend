<?php

namespace App\Modules\Lessons\Generation;

use App\Modules\Content\Actions\SaveContentItem;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Models\LessonScene;
use App\Modules\Lessons\Support\MediaStorage;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;
use Throwable;

/**
 * The lesson generation pipeline (one lesson at a time, resumable):
 * 1. script   - Claude writes title, summary, scenes and 3 questions in en + fr-CA (LessonScriptAgent),
 *               checked by ScriptValidator (schema, length, content rules); up to `script_attempts`
 *               tries with the problems fed back. Saves the scenes and the question content items.
 * 2. pictures - Gemini draws every scene without a picture (house style appended, the reference sheets
 *               of the scene's cast members and the previous scene attached), saved as 1280×720
 *               WebP + a 480×270 thumbnail from scene 1, on the `media` disk (MediaStorage).
 * 3. audio    - Gemini TTS reads the captions without a clip (one voice per lesson): all missing
 *               captions of a locale in ONE request, split at the pauses (NarrationSplitter), or
 *               scene by scene when the split does not match; ffmpeg encodes MP3 and measures it.
 * Then the narration length per locale is checked (`min_seconds`..`max_seconds`): out of range, the
 * script is rewritten with that feedback (up to `length_attempts` times), otherwise the lesson stays
 * `draft` with a clear error. A complete lesson in range becomes `review` (never published here).
 *
 * Progress and errors live in `generation_meta` (state queued|running|ready|failed, step, error,
 * usage counters, model ids, prompt version). Only missing pieces are generated on a rerun, so a
 * failed picture or clip is redone alone; `force` redoes the chosen steps.
 */
class LessonGenerator
{
    public const array STEPS = ['script', 'pictures', 'audio'];

    public const string STATE_QUEUED = 'queued';

    public const string STATE_RUNNING = 'running';

    public const string STATE_READY = 'ready';

    public const string STATE_FAILED = 'failed';

    /** Some steps were left out (`--only`): the lesson still misses pictures or clips. */
    public const string STATE_INCOMPLETE = 'incomplete';

    /** run() outcomes */
    public const string DONE = 'done';

    public const string PARTIAL = 'partial';

    public const string FAILED = 'failed';

    public const string BUSY = 'busy';

    public const string SKIPPED = 'skipped';

    public function __construct(
        private readonly ScriptPrompts $prompts,
        private readonly ScriptValidator $validator,
        private readonly GeminiClient $gemini,
        private readonly PictureProcessor $pictures,
        private readonly NarrationEncoder $encoder,
        private readonly MediaStorage $media,
        private readonly SaveContentItem $saveItem,
        private readonly LessonCast $cast,
        private readonly NarrationSplitter $splitter,
    ) {}

    /** The quota error that stopped the last run(), if any (lessons:generate --wait-for-quota). */
    private ?GeminiQuotaException $lastQuota = null;

    public function lastQuotaException(): ?GeminiQuotaException
    {
        return $this->lastQuota;
    }

    /**
     * Finds the lesson of the brief (by slug) or creates it as an AI `draft`, and stores the brief.
     *
     * @throws ValidationException unknown category, or the lesson is published / archived
     */
    public function prepare(LessonBrief $brief): Lesson
    {
        $category = LessonCategory::query()->where('slug', $brief->category)->first();

        if ($category === null) {
            throw ValidationException::withMessages(['category' => "Unknown lesson category [{$brief->category}]."]);
        }

        $lesson = Lesson::query()->where('slug', $brief->slug)->first();

        if ($lesson !== null && in_array($lesson->status, [Lesson::STATUS_PUBLISHED, Lesson::STATUS_ARCHIVED], true)) {
            throw ValidationException::withMessages(['slug' => "Lesson [{$brief->slug}] is {$lesson->status}; generate a new slug instead of overwriting it."]);
        }

        $lesson ??= new Lesson([
            'slug' => $brief->slug,
            'title' => ['en' => str($brief->slug)->headline()->toString()],
            'status' => Lesson::STATUS_DRAFT,
            'source' => Lesson::SOURCE_AI,
        ]);

        $lesson->fill([
            'lesson_category_id' => $category->id,
            'sort' => $brief->sort ?? $lesson->sort ?? 0,
            'min_age' => $brief->minAge,
            'max_age' => $brief->maxAge,
        ]);
        $lesson->generation_meta = array_merge($lesson->generation_meta ?? [], ['brief' => $brief->toArray()]);
        $lesson->save();

        return $lesson;
    }

    /** Whether every scene has its picture and both clips (and the lesson its thumbnail). */
    public static function isComplete(Lesson $lesson): bool
    {
        $lesson->loadMissing('scenes');

        if ($lesson->scenes->isEmpty() || blank($lesson->thumbnail_path)) {
            return false;
        }

        return $lesson->scenes->every(fn (LessonScene $scene) => filled($scene->image_path)
            && filled($scene->audio_paths['en'] ?? null) && filled($scene->audio_paths['fr'] ?? null));
    }

    /**
     * Marks the chosen steps to be redone: clears the script (scenes, questions, media) for
     * `script`, the pictures for `pictures`, the clips for `audio`.
     *
     * @param  list<string>  $steps
     */
    public function reset(Lesson $lesson, array $steps): void
    {
        $lesson->load('scenes');

        if (in_array('script', $steps, true)) {
            $this->deleteScript($lesson);

            return;
        }

        foreach ($lesson->scenes as $scene) {
            $paths = [];

            if (in_array('pictures', $steps, true)) {
                $paths[] = $scene->image_path;
                $scene->image_path = null;
            }

            if (in_array('audio', $steps, true)) {
                $paths = [...$paths, ...array_values($scene->audio_paths ?? [])];
                $scene->audio_paths = null;
                $scene->audio_durations_ms = null;
            }

            $scene->save();
            $this->deleteFiles($paths);
        }

        if (in_array('pictures', $steps, true)) {
            $this->deleteFiles([$lesson->thumbnail_path]);
            $lesson->thumbnail_path = null;
            $lesson->save();
        }
    }

    /**
     * Runs the missing parts of the chosen steps. With a deadline (unix time, queued jobs), no new
     * picture or clip is started after it and PARTIAL is returned so the job can continue later.
     *
     * @param  list<string>  $steps
     * @param  (callable(string): void)|null  $progress
     */
    public function run(Lesson $lesson, array $steps = self::STEPS, ?float $deadline = null, ?callable $progress = null): string
    {
        if (in_array($lesson->status, [Lesson::STATUS_PUBLISHED, Lesson::STATUS_ARCHIVED], true)) {
            return self::SKIPPED;
        }

        $lock = Cache::lock('lessons:generate:'.$lesson->id, 900);

        if (! $lock->get()) {
            return self::BUSY;
        }

        $progress ??= fn (string $message) => null;
        $step = 'script';
        $this->lastQuota = null;

        try {
            $this->meta($lesson, [
                'state' => self::STATE_RUNNING,
                'error' => null,
                'started_at' => $lesson->generation_meta['started_at'] ?? now()->toIso8601String(),
                'prompt_version' => ScriptPrompts::PROMPT_VERSION,
            ]);

            while (true) {
                $lesson->load('scenes');

                if (in_array('script', $steps, true) && $lesson->scenes->isEmpty()) {
                    $step = 'script';
                    $this->meta($lesson, ['step' => 'script']);
                    $progress('writing the script');
                    $this->writeScript($lesson, $this->lengthFeedback($lesson));
                    $lesson->load('scenes');
                }

                if ($lesson->scenes->isEmpty()) {
                    throw new RuntimeException('The lesson has no script yet (run the script step first).');
                }

                if (in_array('pictures', $steps, true)) {
                    $step = 'pictures';
                    $this->meta($lesson, ['step' => 'pictures']);

                    if (! $this->drawMissing($lesson, $deadline, $progress)) {
                        return $this->pause($lesson);
                    }
                }

                if (in_array('audio', $steps, true)) {
                    $step = 'audio';
                    $this->meta($lesson, ['step' => 'audio']);

                    if (! $this->narrateMissing($lesson, $deadline, $progress)) {
                        return $this->pause($lesson);
                    }
                }

                $step = 'length';

                if (! self::isComplete($lesson)) {
                    $this->meta($lesson, ['state' => self::STATE_INCOMPLETE, 'step' => null]);

                    return self::DONE;
                }

                $problem = $this->lengthProblem($lesson);

                if ($problem === null) {
                    $this->finish($lesson);
                    $progress('ready for review');

                    return self::DONE;
                }

                $attempts = (int) ($lesson->generation_meta['attempts']['length'] ?? 0);

                if (! in_array('script', $steps, true) || $attempts >= (int) config('lessons.generation.length_attempts', 2)) {
                    throw new RuntimeException($problem.' Rewrite the captions (or regenerate the script) and the narration.');
                }

                $progress($problem.' Rewriting the script.');
                $this->meta($lesson, ['attempts' => array_merge($lesson->generation_meta['attempts'] ?? [], ['length' => $attempts + 1]), 'length_problem' => $problem]);
                $this->deleteScript($lesson);
            }
        } catch (Throwable $e) {
            if ($e instanceof GeminiQuotaException) {
                $this->lastQuota = $e;
            }

            $this->fail($lesson, $step, $e->getMessage());
            $progress('failed: '.$e->getMessage());

            return self::FAILED;
        } finally {
            $lock->release();
        }
    }

    /**
     * Draws one scene's picture again (from its stored `image_prompt`), and the thumbnail for scene 1.
     */
    public function regeneratePicture(LessonScene $scene): void
    {
        $lesson = $scene->lesson;
        $this->drawScene($lesson, $scene);
        $this->meta($lesson, ['last_regenerated' => ['scene' => $scene->position, 'what' => 'picture', 'at' => now()->toIso8601String()]]);
    }

    /**
     * Reads one scene's caption again (one locale, or both), then re-checks the lesson length.
     */
    public function regenerateNarration(LessonScene $scene, ?string $locale = null): void
    {
        $lesson = $scene->lesson;

        foreach ($locale !== null ? [$locale] : Lesson::LOCALES as $code) {
            $this->narrateScene($lesson, $scene, $code);
        }

        $lesson->load('scenes');
        $problem = self::isComplete($lesson) ? $this->lengthProblem($lesson) : null;
        $this->meta($lesson, [
            'durations_seconds' => $this->durations($lesson),
            'last_regenerated' => ['scene' => $scene->position, 'what' => 'narration', 'at' => now()->toIso8601String()],
            'error' => $problem,
        ]);
    }

    /**
     * @return array{en: float, fr: float} total narration seconds per locale (clips + pauses)
     */
    public function durations(Lesson $lesson): array
    {
        $lesson->loadMissing('scenes');
        $result = [];

        foreach (Lesson::LOCALES as $locale) {
            $result[$locale] = round($lesson->scenes->sum(fn (LessonScene $scene) => $scene->durationMsFor($locale)) / 1000, 1);
        }

        return $result;
    }

    /**
     * Records the state change and merges values into `generation_meta`.
     *
     * @param  array<string, mixed>  $values
     */
    public function meta(Lesson $lesson, array $values): void
    {
        $lesson->generation_meta = array_merge($lesson->generation_meta ?? [], $values, ['updated_at' => now()->toIso8601String()]);
        $lesson->save();
    }

    /**
     * @param  list<string>  $lengthFeedback
     */
    private function writeScript(Lesson $lesson, array $lengthFeedback): void
    {
        $brief = LessonBrief::fromArray((array) ($lesson->generation_meta['brief'] ?? []));
        $lesson->loadMissing('category');
        $minScenes = (int) config('lessons.generation.min_scenes', 5);
        $maxScenes = (int) config('lessons.generation.max_scenes', 8);
        $minSeconds = (int) config('lessons.generation.min_seconds', 30);
        $maxSeconds = (int) config('lessons.generation.max_seconds', 180);
        [$lowEstimate, $highEstimate] = (array) config('lessons.generation.estimate_window', [45, 150]);
        $instructions = $this->prompts->instructions();
        $feedback = $lengthFeedback;
        $attempts = max(1, (int) config('lessons.generation.script_attempts', 3));
        $errors = [];

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $prompt = $this->prompts->prompt($brief, $lesson->category->localizedName('en'), $minScenes, $maxScenes, $minSeconds, $maxSeconds, $feedback);

            try {
                $response = (new LessonScriptAgent($instructions))->prompt($prompt);
            } catch (Throwable $e) {
                throw new RuntimeException('Script provider error: '.$e->getMessage(), previous: $e);
            }

            $this->addUsage($lesson, [
                'script_calls' => 1,
                'script_input_tokens' => (int) $response->usage->inputTokens,
                'script_output_tokens' => (int) $response->usage->outputTokens,
            ]);
            $this->meta($lesson, ['models' => array_merge($lesson->generation_meta['models'] ?? [], ['script' => $response->meta->model ?? config('lessons.generation.script_model')])]);

            $raw = $response instanceof StructuredAgentResponse ? $response->structured : null;

            if (! is_array($raw) || $raw === []) {
                $errors = ['The model did not return the expected JSON (title, summary, scenes, questions).'];
                $feedback = $errors;

                continue;
            }

            $result = $this->validator->validate($raw, $minScenes, $maxScenes);
            $errors = $result['errors'];

            if ($result['script'] !== null) {
                $estimate = $this->validator->estimatedSeconds($result['script']);

                foreach ($estimate as $locale => $seconds) {
                    if ($seconds > $highEstimate) {
                        $errors[] = "The {$locale} narration is too long (about {$seconds} s; it must stay well under {$maxSeconds} s). Use fewer or shorter captions.";
                    } elseif ($seconds < $lowEstimate) {
                        $errors[] = "The {$locale} narration is too short (about {$seconds} s; it must be at least {$minSeconds} s). Add a little more detail.";
                    }
                }

                if ($errors === []) {
                    $this->saveScript($lesson, $result['script'], $estimate, $attempt);

                    return;
                }
            }

            $feedback = [...$lengthFeedback, ...$errors];
            $this->meta($lesson, ['script_rejections' => array_slice([...(array) ($lesson->generation_meta['script_rejections'] ?? []), ['attempt' => $attempt, 'errors' => array_slice($errors, 0, 10)]], -6)]);
        }

        throw new RuntimeException('The script was rejected after '.$attempts.' attempt(s): '.implode(' ', array_slice($errors, 0, 8)));
    }

    /**
     * @param  array<string, mixed>  $script
     * @param  array{en: float, fr: float}  $estimate
     */
    private function saveScript(Lesson $lesson, array $script, array $estimate, int $attempt): void
    {
        $contentCategoryId = $lesson->category->content_category_id;

        if ($contentCategoryId === null) {
            throw new RuntimeException("Lesson category [{$lesson->category->slug}] has no content category for its questions.");
        }

        DB::transaction(function () use ($lesson, $script, $contentCategoryId): void {
            $this->deleteScript($lesson);

            $lesson->fill(['title' => $script['title'], 'summary' => $script['summary']])->save();

            foreach ($script['scenes'] as $index => $scene) {
                LessonScene::query()->create([
                    'lesson_id' => $lesson->id,
                    'position' => $index + 1,
                    'image_prompt' => $scene['picture_prompt'],
                    'characters' => $scene['characters'] ?? [],
                    'image_alt' => $scene['alt'],
                    'caption' => $scene['caption'],
                    'motion' => $scene['motion'],
                ]);
            }

            $difficulty = match (true) {
                ($lesson->min_age ?? 8) <= 6 => 2,
                ($lesson->min_age ?? 8) <= 9 => 3,
                default => 4,
            };

            foreach ($script['questions'] as $index => $question) {
                $position = $index + 1;
                $group = "lesson-{$lesson->uuid}-q{$position}";

                foreach (Lesson::LOCALES as $locale) {
                    $choices = [];

                    foreach ($question['choices'][$locale] as $choiceIndex => $text) {
                        $choices[] = ['id' => ScriptValidator::LETTERS[$choiceIndex], 'text' => $text];
                    }

                    $this->saveItem->handle([
                        'category_id' => $contentCategoryId,
                        'lesson_id' => $lesson->id,
                        'lesson_position' => $position,
                        'type_key' => 'multiple_choice',
                        'locale' => $locale,
                        'translation_group' => $group,
                        'cross_locale' => true,
                        'difficulty' => $difficulty,
                        'min_age' => $lesson->min_age,
                        'max_age' => $lesson->max_age,
                        'payload' => ['question' => $question['question'][$locale], 'choices' => $choices, 'image_url' => null],
                        'answer' => ['choice_id' => $question['correct'], 'explanation' => $question['explanation'][$locale]],
                        'status' => (string) config('lessons.generation.question_status', ContentItem::STATUS_DRAFT),
                        'source' => 'ai',
                        'source_ref' => "lesson:{$lesson->uuid}:q{$position}:{$locale}",
                    ]);
                }
            }
        });

        $lesson->unsetRelation('scenes');
        $this->meta($lesson, [
            'estimated_seconds' => $estimate,
            'attempts' => array_merge($lesson->generation_meta['attempts'] ?? [], ['script' => $attempt]),
            'taught_in_scene' => array_map(fn (array $q) => $q['taught_in_scene'], $script['questions']),
            'script_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param  (callable(string): void)  $progress
     * @return bool false when the deadline stopped it before every picture was drawn
     */
    private function drawMissing(Lesson $lesson, ?float $deadline, callable $progress): bool
    {
        foreach ($lesson->scenes as $scene) {
            if (filled($scene->image_path) && ($scene->position !== 1 || filled($lesson->thumbnail_path))) {
                continue;
            }

            if ($deadline !== null && microtime(true) >= $deadline) {
                return false;
            }

            $progress("drawing scene {$scene->position}");
            $this->drawScene($lesson, $scene);
        }

        return true;
    }

    private function drawScene(Lesson $lesson, LessonScene $scene): void
    {
        if (blank($scene->image_prompt)) {
            throw new RuntimeException("Scene {$scene->position} has no picture prompt.");
        }

        $characters = array_values(array_filter((array) ($scene->characters ?? []), fn ($id) => is_string($id) && $this->cast->has($id)));
        $references = [];
        $withSheets = [];

        foreach ($characters as $id) {
            $sheet = $this->cast->sheet($id);

            if ($sheet !== null) {
                $references[] = $sheet;
                $withSheets[] = $id;
            }
        }

        $previous = $this->previousPicture($lesson, $scene);

        if ($previous !== null) {
            $references[] = $previous;
        }

        $prompt = $this->prompts->picturePrompt((string) $scene->image_prompt, $characters, $withSheets, $previous !== null);

        $generated = null;
        $lastError = null;

        for ($try = 1; $try <= 2 && $generated === null; $try++) {
            try {
                $generated = $this->gemini->picture($prompt, $references);
            } catch (GeminiQuotaException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                $lastError = $e;
            }
        }

        if ($generated === null) {
            throw new RuntimeException("Scene {$scene->position} picture: ".$lastError->getMessage(), previous: $lastError);
        }

        $this->addUsage($lesson, [
            'image_calls' => 1,
            'image_input_tokens' => $generated['usage']['input_tokens'] ?? 0,
            'image_output_tokens' => $generated['usage']['output_tokens'] ?? 0,
        ]);

        $webp = $this->pictures->scene($generated['bytes']);
        $old = $scene->image_path;
        $scene->image_path = $this->media->put($lesson, "s{$scene->position}", $webp, 'webp');
        $scene->save();

        if ($old !== null && $old !== $scene->image_path) {
            $this->deleteFiles([$old]);
        }

        if ($scene->position === 1) {
            $oldThumb = $lesson->thumbnail_path;
            $lesson->thumbnail_path = $this->media->put($lesson, 'thumb', $this->pictures->thumbnail($generated['bytes']), 'webp');
            $lesson->save();

            if ($oldThumb !== null && $oldThumb !== $lesson->thumbnail_path) {
                $this->deleteFiles([$oldThumb]);
            }
        }

        $this->meta($lesson, ['models' => array_merge($lesson->generation_meta['models'] ?? [], ['image' => (string) config('lessons.generation.image_model')])]);
    }

    /**
     * The previous scene's picture as PNG, for continuity of setting and style (config
     * `image_reference`); null for scene 1 or when it has no picture yet.
     */
    private function previousPicture(Lesson $lesson, LessonScene $scene): ?string
    {
        if (! config('lessons.generation.image_reference', false) || $scene->position <= 1) {
            return null;
        }

        $path = LessonScene::query()->where('lesson_id', $lesson->id)->where('position', '<', $scene->position)
            ->whereNotNull('image_path')->orderByDesc('position')->value('image_path');

        if (! is_string($path) || ! $this->media->disk()->exists($path)) {
            return null;
        }

        return $this->pictures->png((string) $this->media->disk()->get($path));
    }

    /**
     * @param  (callable(string): void)  $progress
     * @return bool false when the deadline stopped it before every clip was read
     */
    private function narrateMissing(Lesson $lesson, ?float $deadline, callable $progress): bool
    {
        foreach (Lesson::LOCALES as $locale) {
            $missing = $lesson->scenes->filter(fn (LessonScene $scene) => blank($scene->audio_paths[$locale] ?? null))->values();

            if ($missing->count() >= 2 && config('lessons.generation.tts_batch', true)) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return false;
                }

                $progress("reading {$missing->count()} scenes ({$locale}) in one request");

                if ($this->narrateBatch($lesson, $missing->all(), $locale)) {
                    continue;
                }

                $progress("the {$locale} recording could not be split by scene; reading each scene on its own");
            }

            foreach ($lesson->scenes as $scene) {
                if (filled($scene->audio_paths[$locale] ?? null)) {
                    continue;
                }

                if ($deadline !== null && microtime(true) >= $deadline) {
                    return false;
                }

                $progress("reading scene {$scene->position} ({$locale})");
                $this->narrateScene($lesson, $scene, $locale);
            }
        }

        return true;
    }

    /**
     * Reads the captions of several scenes in ONE TTS request (long pauses between them) and splits
     * the recording into one clip per scene (NarrationSplitter). Returns false, saving nothing, when
     * the recording cannot be split to match the captions (the caller then reads scene by scene).
     *
     * @param  list<LessonScene>  $scenes
     */
    private function narrateBatch(Lesson $lesson, array $scenes, string $locale): bool
    {
        $texts = [];

        foreach ($scenes as $scene) {
            $text = trim((string) ($scene->caption[$locale] ?? ''));

            if ($text === '') {
                throw new RuntimeException("Scene {$scene->position} has no {$locale} caption to read.");
            }

            $texts[] = $text;
        }

        $pause = (string) config('lessons.generation.tts_batch_pause', '<long pause> <long pause>');
        $clip = $this->speak($lesson, implode("\n\n{$pause}\n\n", $texts), $locale, "Narration ({$locale}, ".count($texts).' scenes)');

        $this->addUsage($lesson, [
            'tts_calls' => 1,
            'tts_batch_calls' => 1,
            'tts_characters' => mb_strlen(implode(' ', $texts)),
            'tts_output_tokens' => $clip['usage']['output_tokens'] ?? 0,
        ]);

        $parts = $this->splitter->split($clip['bytes'], $clip['mime'], array_map(fn (string $text) => ScriptValidator::wordCount($text), $texts));

        if ($parts === null || count($parts) !== count($scenes)) {
            $this->meta($lesson, ['tts_batch_fallbacks' => array_merge((array) ($lesson->generation_meta['tts_batch_fallbacks'] ?? []), [$locale => now()->toIso8601String()])]);

            return false;
        }

        foreach ($scenes as $index => $scene) {
            $this->storeClip($lesson, $scene, $locale, $this->encoder->encode($parts[$index], 'audio/wav'));
        }

        return true;
    }

    /**
     * One TTS call with the lesson's voice and the locale's style (two tries; a quota error is
     * passed on at once).
     *
     * @return array{bytes: string, mime: string, usage: array<string, int>}
     */
    private function speak(Lesson $lesson, string $text, string $locale, string $what): array
    {
        $voice = (string) ($lesson->generation_meta['voice'] ?? config('lessons.generation.tts_voice'));
        $styles = (array) config('lessons.generation.tts_styles', []);
        $style = (string) ($styles[$locale] ?? config('lessons.generation.tts_style'));
        $lastError = null;

        for ($try = 1; $try <= 2; $try++) {
            try {
                return $this->gemini->speech($text, $voice, $style);
            } catch (GeminiQuotaException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                $lastError = $e;
            }
        }

        throw new RuntimeException("{$what}: ".$lastError->getMessage(), previous: $lastError);
    }

    private function narrateScene(Lesson $lesson, LessonScene $scene, string $locale): void
    {
        $text = trim((string) ($scene->caption[$locale] ?? ''));

        if ($text === '') {
            throw new RuntimeException("Scene {$scene->position} has no {$locale} caption to read.");
        }

        $clip = $this->speak($lesson, $text, $locale, "Scene {$scene->position} narration ({$locale})");
        $encoded = $this->encoder->encode($clip['bytes'], $clip['mime']);

        $this->addUsage($lesson, [
            'tts_calls' => 1,
            'tts_characters' => mb_strlen($text),
            'tts_output_tokens' => $clip['usage']['output_tokens'] ?? 0,
        ]);

        $this->storeClip($lesson, $scene, $locale, $encoded);
    }

    /**
     * Saves an encoded clip as the scene's narration in that locale (replacing the old file).
     *
     * @param  array{mp3: string, duration_ms: int}  $encoded
     */
    private function storeClip(Lesson $lesson, LessonScene $scene, string $locale, array $encoded): void
    {
        $voice = (string) ($lesson->generation_meta['voice'] ?? config('lessons.generation.tts_voice'));
        $paths = $scene->audio_paths ?? [];
        $durations = $scene->audio_durations_ms ?? [];
        $old = $paths[$locale] ?? null;
        $paths[$locale] = $this->media->put($lesson, "s{$scene->position}-{$locale}", $encoded['mp3'], 'mp3');
        $durations[$locale] = $encoded['duration_ms'];
        $scene->audio_paths = $paths;
        $scene->audio_durations_ms = $durations;
        $scene->save();

        if ($old !== null && $old !== $paths[$locale]) {
            $this->deleteFiles([$old]);
        }

        $this->meta($lesson, [
            'voice' => $voice,
            'models' => array_merge($lesson->generation_meta['models'] ?? [], ['tts' => (string) config('lessons.generation.tts_model')]),
        ]);
    }

    private function lengthProblem(Lesson $lesson): ?string
    {
        $min = (int) config('lessons.generation.min_seconds', 30);
        $max = (int) config('lessons.generation.max_seconds', 180);
        $problems = [];

        foreach ($this->durations($lesson) as $locale => $seconds) {
            if ($seconds < $min || $seconds > $max) {
                $problems[] = "{$locale} {$seconds} s";
            }
        }

        return $problems === [] ? null : 'Narration length out of range ('.implode(', ', $problems)."; allowed {$min}-{$max} s per language).";
    }

    /**
     * Feedback for a script rewritten because the narration was out of range.
     *
     * @return list<string>
     */
    private function lengthFeedback(Lesson $lesson): array
    {
        $problem = $lesson->generation_meta['length_problem'] ?? null;

        return is_string($problem) ? ['The narration of your last version was measured: '.$problem.' Adjust the amount of text accordingly.'] : [];
    }

    private function finish(Lesson $lesson): void
    {
        if ($lesson->status === Lesson::STATUS_DRAFT) {
            $lesson->status = Lesson::STATUS_REVIEW;
        }

        $this->meta($lesson, [
            'state' => self::STATE_READY,
            'step' => null,
            'error' => null,
            'length_problem' => null,
            'durations_seconds' => $this->durations($lesson),
            'finished_at' => now()->toIso8601String(),
        ]);
    }

    private function pause(Lesson $lesson): string
    {
        $this->meta($lesson, ['state' => self::STATE_QUEUED]);

        return self::PARTIAL;
    }

    private function fail(Lesson $lesson, string $step, string $message): void
    {
        $lesson->refresh();

        $this->meta($lesson, [
            'state' => self::STATE_FAILED,
            'step' => $step,
            'error' => mb_substr($message, 0, 2000),
            'finished_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function addUsage(Lesson $lesson, array $counts): void
    {
        $usage = (array) ($lesson->generation_meta['usage'] ?? []);

        foreach ($counts as $key => $value) {
            $usage[$key] = (int) ($usage[$key] ?? 0) + $value;
        }

        $this->meta($lesson, ['usage' => $usage]);
    }

    /**
     * Removes the scenes (and their media), the question items and the thumbnail.
     */
    private function deleteScript(Lesson $lesson): void
    {
        $scenes = LessonScene::query()->where('lesson_id', $lesson->id)->get();
        $paths = [$lesson->thumbnail_path];

        foreach ($scenes as $scene) {
            $paths = [...$paths, $scene->image_path, ...array_values($scene->audio_paths ?? [])];
        }

        ContentItem::query()->where('lesson_id', $lesson->id)->get()->each->delete();
        LessonScene::query()->where('lesson_id', $lesson->id)->delete();

        if ($lesson->thumbnail_path !== null) {
            $lesson->thumbnail_path = null;
            $lesson->save();
        }

        $lesson->unsetRelation('scenes');
        $this->deleteFiles($paths);
    }

    /**
     * @param  array<int, mixed>  $paths
     */
    private function deleteFiles(array $paths): void
    {
        $paths = array_values(array_filter(Arr::flatten($paths), fn ($path) => is_string($path) && $path !== ''));

        if ($paths === []) {
            return;
        }

        try {
            $this->media->disk()->delete($paths);
        } catch (Throwable) {
            // An orphaned file costs nothing; never fail a generation for it.
        }
    }
}
