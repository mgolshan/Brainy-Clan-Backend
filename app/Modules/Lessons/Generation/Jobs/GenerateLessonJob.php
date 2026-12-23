<?php

namespace App\Modules\Lessons\Generation\Jobs;

use App\Modules\Lessons\Generation\LessonGenerator;
use App\Modules\Lessons\Models\Lesson;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Generates one lesson on Horizon (`ai` queue, never retried automatically: a retry would pay for
 * the model calls twice). A lesson takes longer than one job may run, so the job stops starting new
 * pictures / clips after `job_budget_seconds` and queues itself again; the generator only does what
 * is still missing, so nothing is paid twice.
 */
class GenerateLessonJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 420;

    public bool $failOnTimeout = true;

    /**
     * @param  list<string>  $steps
     */
    public function __construct(public readonly int $lessonId, public readonly array $steps = LessonGenerator::STEPS, public readonly int $round = 1)
    {
        $this->onConnection((string) config('lessons.generation.queue_connection', 'redis-ai'));
        $this->onQueue((string) config('lessons.generation.queue', 'ai'));
    }

    public function handle(LessonGenerator $generator): void
    {
        $lesson = Lesson::query()->find($this->lessonId);

        if ($lesson === null) {
            return;
        }

        $deadline = microtime(true) + (int) config('lessons.generation.job_budget_seconds', 240);
        $outcome = $generator->run($lesson, $this->steps, $deadline);

        // Continue where it stopped (bounded, in case something keeps pausing).
        if (($outcome === LessonGenerator::PARTIAL || $outcome === LessonGenerator::BUSY) && $this->round < 40) {
            self::dispatch($this->lessonId, $this->steps, $this->round + 1)
                ->delay($outcome === LessonGenerator::BUSY ? now()->addSeconds(30) : null);
        }
    }

    /**
     * The worker was killed (timeout, crash): mark the generation failed so it does not stay "running".
     */
    public function failed(?Throwable $exception): void
    {
        $lesson = Lesson::query()->find($this->lessonId);

        if ($lesson !== null && in_array($lesson->generation_meta['state'] ?? null, [LessonGenerator::STATE_QUEUED, LessonGenerator::STATE_RUNNING], true)) {
            app(LessonGenerator::class)->meta($lesson, [
                'state' => LessonGenerator::STATE_FAILED,
                'error' => mb_substr('Job failed: '.($exception?->getMessage() ?? 'unknown error'), 0, 2000),
                'finished_at' => now()->toIso8601String(),
            ]);
        }
    }
}
