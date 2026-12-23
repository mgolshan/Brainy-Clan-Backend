<?php

namespace App\Modules\Lessons\Generation\Jobs;

use App\Modules\Lessons\Generation\LessonCastSheets;
use App\Modules\Lessons\Models\LessonCastMember;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Admin "Regenerate sheet" on the Lesson cast page: draws a persona's reference sheet again, on
 * the `ai` queue. A failure is recorded in the persona's `sheet_meta.error`.
 */
class RegenerateCastSheetJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $persona)
    {
        $this->onConnection((string) config('lessons.generation.queue_connection', 'redis-ai'));
        $this->onQueue((string) config('lessons.generation.queue', 'ai'));
    }

    public function handle(LessonCastSheets $sheets): void
    {
        try {
            $sheets->generate($this->persona);
        } catch (Throwable $e) {
            $member = LessonCastMember::query()->firstOrNew(['persona' => $this->persona]);
            $member->sheet_meta = array_merge($member->sheet_meta ?? [], ['error' => mb_substr($e->getMessage(), 0, 1000), 'failed_at' => now()->toIso8601String()]);
            $member->save();
        }
    }
}
