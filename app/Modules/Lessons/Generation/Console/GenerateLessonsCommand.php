<?php

namespace App\Modules\Lessons\Generation\Console;

use App\Modules\Lessons\Generation\LessonBrief;
use App\Modules\Lessons\Generation\LessonGenerator;
use App\Modules\Lessons\Generation\QueueLessonGeneration;
use App\Modules\Lessons\Generation\StarterBriefs;
use App\Modules\Lessons\Models\Lesson;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Generates Watch & Learn lessons from the starter briefs (database/data/lessons/starter.php).
 * Runs in this process by default (progress printed); --queue hands each lesson to Horizon.
 * Only missing parts are generated, so rerunning resumes; --force redoes the chosen steps.
 * Lessons are saved as `review`, never published.
 */
class GenerateLessonsCommand extends Command
{
    protected $signature = 'lessons:generate
        {--brief=* : Slug of a starter brief (repeatable)}
        {--all : Every starter brief}
        {--only= : Only one step: script, pictures or audio}
        {--force : Redo the chosen steps even where they are done (not for published lessons)}
        {--queue : Queue the lessons on Horizon instead of generating them here}
        {--dry-run : Show what would be generated, without any API call}';

    protected $description = 'Generate Watch & Learn lessons (script, pictures, narration) from the starter briefs';

    public function handle(StarterBriefs $starter, LessonGenerator $generator, QueueLessonGeneration $queue): int
    {
        try {
            $briefs = $this->briefs($starter);
            $steps = $this->steps();
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $existing = Lesson::query()->whereIn('slug', array_keys($briefs))->get()->keyBy('slug');

        if ($this->option('dry-run')) {
            $this->table(['Brief', 'Category', 'Ages', 'Lesson', 'Would run'], array_map(function (LessonBrief $brief) use ($existing, $steps) {
                $lesson = $existing->get($brief->slug);

                return [
                    $brief->slug,
                    $brief->category,
                    $brief->ageLabel(),
                    $lesson === null ? 'new' : "#{$lesson->id} {$lesson->status} (".($lesson->generation_meta['state'] ?? '-').')',
                    $lesson !== null && in_array($lesson->status, [Lesson::STATUS_PUBLISHED, Lesson::STATUS_ARCHIVED], true) ? 'skip (published/archived)' : implode(', ', $steps).($this->option('force') ? ' (force)' : ''),
                ];
            }, array_values($briefs)));

            return self::SUCCESS;
        }

        if (! QueueLessonGeneration::isConfigured()) {
            $this->components->error('AI lesson generation is not configured (ANTHROPIC_API_KEY and GEMINI_API_KEY).');

            return self::FAILURE;
        }

        $failures = 0;

        foreach ($briefs as $brief) {
            try {
                if ($this->option('queue')) {
                    $lesson = $queue->handle($brief, $steps, (bool) $this->option('force'));
                    $this->components->info("{$brief->slug}: queued (lesson #{$lesson->id}).");

                    continue;
                }

                $lesson = $generator->prepare($brief);
            } catch (ValidationException $e) {
                $failures++;
                $this->components->error("{$brief->slug}: ".implode(' ', $e->validator->errors()->all()));

                continue;
            }

            if ($this->option('force')) {
                $generator->reset($lesson, $steps);
            }

            $generator->meta($lesson, ['attempts' => [], 'length_problem' => null, 'started_at' => now()->toIso8601String(), 'finished_at' => null]);

            $outcome = $generator->run($lesson, $steps, null, fn (string $message) => $this->line("  {$brief->slug}: {$message}"));
            $lesson->refresh();

            match ($outcome) {
                LessonGenerator::DONE => $this->components->info("{$brief->slug}: {$lesson->status} (".$this->summary($lesson).').'),
                LessonGenerator::BUSY => $this->components->warn("{$brief->slug}: already being generated elsewhere; skipped."),
                LessonGenerator::SKIPPED => $this->components->warn("{$brief->slug}: {$lesson->status}; skipped."),
                default => $this->components->error("{$brief->slug}: failed - ".($lesson->generation_meta['error'] ?? 'unknown error')),
            };

            if ($outcome === LessonGenerator::FAILED) {
                $failures++;
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<string, LessonBrief>
     */
    private function briefs(StarterBriefs $starter): array
    {
        $all = $starter->all();

        if ($this->option('all')) {
            return $all;
        }

        $slugs = array_values(array_filter((array) $this->option('brief'), 'is_string'));

        if ($slugs === []) {
            throw new RuntimeException('Pass --brief=slug (repeatable) or --all.');
        }

        $unknown = array_diff($slugs, array_keys($all));

        if ($unknown !== []) {
            throw new RuntimeException('Unknown brief(s): '.implode(', ', $unknown).'. Known: '.implode(', ', array_keys($all)));
        }

        return array_intersect_key($all, array_flip($slugs));
    }

    /**
     * @return list<string>
     */
    private function steps(): array
    {
        $only = $this->option('only');

        if ($only === null || $only === '') {
            return LessonGenerator::STEPS;
        }

        if (! in_array($only, LessonGenerator::STEPS, true)) {
            throw new RuntimeException('--only must be one of: '.implode(', ', LessonGenerator::STEPS).'.');
        }

        return [(string) $only];
    }

    private function summary(Lesson $lesson): string
    {
        $durations = $lesson->generation_meta['durations_seconds'] ?? null;
        $scenes = $lesson->scenes()->count();

        return "{$scenes} scenes".(is_array($durations) ? ", en {$durations['en']} s, fr {$durations['fr']} s" : '').', state '.($lesson->generation_meta['state'] ?? '-');
    }
}
