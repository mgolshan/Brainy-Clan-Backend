<?php

namespace App\Modules\Content\Console;

use App\Modules\Content\Actions\ExportContentBundle;
use App\Modules\Content\Support\ContentBundle;
use App\Modules\Content\Support\ContentBundleException;
use Illuminate\Console\Command;
use Illuminate\Support\Number;

/**
 * Writes the dev-only content (lessons with media, admin-made content items) to a bundle for
 * `content:import` on another environment (docs/DEPLOY.md "Shipping content from dev").
 */
class ExportContentCommand extends Command
{
    protected $signature = 'content:export
        {path? : Bundle directory (new or empty) or a path ending in .zip; default storage/app/content-bundles/content-<time>}
        {--lessons : Export lessons, lesson categories, the cast and their media}
        {--questions : Export admin-made content items (not in the seed files)}
        {--status=published,review : Lesson and admin item statuses to export (comma-separated: draft, review, published, archived)}';

    protected $description = 'Export lessons, the lesson cast, media and admin-made content items to a content bundle';

    public function handle(ExportContentBundle $export): int
    {
        $lessons = (bool) $this->option('lessons');
        $questions = (bool) $this->option('questions');

        if (! $lessons && ! $questions) {
            $lessons = $questions = true;
        }

        $statuses = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('status')))));
        $path = (string) ($this->argument('path') ?: storage_path('app/content-bundles/content-'.now()->format('Ymd-His')));

        try {
            $result = $export->handle($path, $lessons, $questions, $statuses ?: ContentBundle::DEFAULT_STATUSES);
        } catch (ContentBundleException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Data', 'Rows'], collect($result['counts'])->map(fn (int $count, string $set): array => [$set, $count])->values()->all());

        if ($result['refs_assigned'] > 0) {
            $this->line("Gave {$result['refs_assigned']} item(s) without a source_ref a permanent admin: ref.");
        }

        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        $this->info("Bundle written to {$result['path']} ({$result['files']} files, ".Number::fileSize($result['bytes'], 1).').');

        return self::SUCCESS;
    }
}
