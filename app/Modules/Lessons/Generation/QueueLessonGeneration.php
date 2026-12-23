<?php

namespace App\Modules\Lessons\Generation;

use App\Modules\Identity\Models\User;
use App\Modules\Lessons\Generation\Jobs\GenerateLessonJob;
use App\Modules\Lessons\Models\Lesson;
use Illuminate\Validation\ValidationException;

/**
 * Records a lesson generation request (finds the lesson by slug or creates a `draft`, state
 * `queued`) and dispatches GenerateLessonJob. Used by the admin page and `lessons:generate --queue`.
 */
class QueueLessonGeneration
{
    public function __construct(private readonly LessonGenerator $generator) {}

    /**
     * @param  list<string>  $steps
     *
     * @throws ValidationException
     */
    public function handle(LessonBrief $brief, array $steps = LessonGenerator::STEPS, bool $force = false, ?User $creator = null): Lesson
    {
        self::assertConfigured();

        $lesson = $this->generator->prepare($brief);

        if (($lesson->generation_meta['state'] ?? null) === LessonGenerator::STATE_RUNNING && ! $force) {
            throw ValidationException::withMessages(['slug' => "Lesson [{$lesson->slug}] is being generated right now."]);
        }

        if ($force) {
            $this->generator->reset($lesson, $steps);
        }

        $this->generator->meta($lesson, [
            'state' => LessonGenerator::STATE_QUEUED,
            'step' => null,
            'error' => null,
            'queued_at' => now()->toIso8601String(),
            'started_at' => null,
            'finished_at' => null,
            'attempts' => [],
            'length_problem' => null,
            'created_by' => $lesson->generation_meta['created_by'] ?? $creator?->id,
        ]);

        GenerateLessonJob::dispatch($lesson->id, $steps);

        return $lesson;
    }

    /**
     * @throws ValidationException
     */
    public static function assertConfigured(): void
    {
        if (! LessonScriptAgent::isConfigured() || ! GeminiClient::isConfigured()) {
            throw ValidationException::withMessages(['topic' => 'AI lesson generation is not configured (ANTHROPIC_API_KEY and GEMINI_API_KEY).']);
        }
    }

    public static function isConfigured(): bool
    {
        return LessonScriptAgent::isConfigured() && GeminiClient::isConfigured();
    }
}
