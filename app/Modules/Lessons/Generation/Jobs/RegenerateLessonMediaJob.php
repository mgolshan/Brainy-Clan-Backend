<?php

namespace App\Modules\Lessons\Generation\Jobs;

use App\Modules\Lessons\Generation\LessonGenerator;
use App\Modules\Lessons\Models\LessonScene;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Admin "Regenerate picture" / "Regenerate narration" of one scene, on the `ai` queue.
 * Errors are recorded in the lesson's `generation_meta.error`.
 */
class RegenerateLessonMediaJob implements ShouldQueue
{
    use Queueable;

    public const string PICTURE = 'picture';

    public const string NARRATION = 'narration';

    public int $tries = 1;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $sceneId, public readonly string $what, public readonly ?string $locale = null)
    {
        $this->onConnection((string) config('lessons.generation.queue_connection', 'redis-ai'));
        $this->onQueue((string) config('lessons.generation.queue', 'ai'));
    }

    public function handle(LessonGenerator $generator): void
    {
        $scene = LessonScene::query()->with('lesson')->find($this->sceneId);

        if ($scene === null) {
            return;
        }

        try {
            if ($this->what === self::PICTURE) {
                $generator->regeneratePicture($scene);
            } else {
                $generator->regenerateNarration($scene, $this->locale);
            }
        } catch (Throwable $e) {
            $generator->meta($scene->lesson, ['error' => mb_substr("Regenerating scene {$scene->position} {$this->what} failed: ".$e->getMessage(), 0, 2000)]);
        }
    }
}
