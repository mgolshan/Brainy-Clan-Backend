<?php

namespace App\Modules\Lessons\Generation\Console;

use App\Modules\Lessons\Generation\LessonCastRetagger;
use App\Modules\Lessons\Generation\LessonScriptAgent;
use App\Modules\Lessons\Models\Lesson;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Moves existing lessons to the recurring cast (LessonCastRetagger): tags each scene's characters
 * and rewrites picture prompts with cast tokens; captions and questions never change. Pictures are
 * not redrawn here (use `lessons:generate --only=pictures --force` or "Regenerate picture").
 */
class RetagLessonCastCommand extends Command
{
    protected $signature = 'lessons:cast-retag
        {--lesson=* : Slug of a lesson (repeatable)}
        {--all : Every draft / review lesson}
        {--allow-additions : Let the model add a family member to a picture where it fits the caption}
        {--dry-run : Show the new prompts without saving them}';

    protected $description = 'Tag lesson scenes with cast ids and rewrite their picture prompts to use cast tokens';

    public function handle(LessonCastRetagger $retagger): int
    {
        if (! LessonScriptAgent::isConfigured()) {
            $this->components->error('The script provider is not configured (ANTHROPIC_API_KEY).');

            return self::FAILURE;
        }

        $slugs = array_values(array_filter((array) $this->option('lesson'), 'is_string'));

        if (! $this->option('all') && $slugs === []) {
            $this->components->error('Pass --lesson=slug (repeatable) or --all.');

            return self::FAILURE;
        }

        $lessons = Lesson::query()->with('scenes')
            ->whereIn('status', [Lesson::STATUS_DRAFT, Lesson::STATUS_REVIEW])
            ->when($slugs !== [], fn ($query) => $query->whereIn('slug', $slugs))
            ->orderBy('id')->get();
        $failures = 0;

        foreach ($lessons as $lesson) {
            try {
                $report = $retagger->retag($lesson, (bool) $this->option('allow-additions'), ! $this->option('dry-run'));
            } catch (RuntimeException $e) {
                $failures++;
                $this->components->error("{$lesson->slug}: ".$e->getMessage());

                continue;
            }

            $this->components->info("{$lesson->slug}: {$report['changed']} scene(s) changed".($report['added'] !== [] ? ', added '.json_encode($report['added']) : ''));

            if ($this->output->isVerbose() || $this->option('dry-run')) {
                foreach ($report['scenes'] as $position => $scene) {
                    $this->line("  s{$position} [".implode(',', $scene['characters'])."] {$scene['after']}");
                }
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
