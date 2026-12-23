<?php

namespace App\Modules\Lessons\Generation;

use App\Modules\Lessons\Generation\Console\GenerateLessonsCommand;
use App\Modules\Lessons\Generation\Console\RetagLessonCastCommand;
use Illuminate\Support\ServiceProvider;

/**
 * Lesson generator wiring (kept apart from LessonsServiceProvider): the narration encoder binding
 * and the `lessons:generate` command.
 */
class LessonGenerationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(NarrationEncoder::class, FfmpegNarrationEncoder::class);
        $this->app->bind(NarrationSplitter::class, FfmpegNarrationSplitter::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([GenerateLessonsCommand::class, RetagLessonCastCommand::class]);
        }
    }
}
