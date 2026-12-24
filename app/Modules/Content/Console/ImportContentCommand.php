<?php

namespace App\Modules\Content\Console;

use App\Modules\Content\Actions\ImportContentBundle;
use App\Modules\Content\Support\ContentBundleException;
use Illuminate\Console\Command;

/**
 * Imports a `content:export` bundle: checks it, uploads missing media, upserts rows by stable keys
 * in one transaction. Never deletes; idempotent (docs/DEPLOY.md "Shipping content from dev").
 */
class ImportContentCommand extends Command
{
    protected $signature = 'content:import
        {path : Bundle directory or .zip written by content:export}
        {--dry-run : Check the bundle and report what would change, without writing anything}';

    protected $description = 'Import a content bundle (lessons, cast, media, admin content items) without deleting anything';

    public function handle(ImportContentBundle $import): int
    {
        $dryRun = (bool) $this->option('dry-run');

        try {
            $result = $import->handle((string) $this->argument('path'), $dryRun);
        } catch (ContentBundleException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $manifest = $result['manifest'];
        $this->line(sprintf('Bundle from %s (app %s, %s).', $manifest['created_at'] ?? '?', $manifest['app_version'] ?? '?', $manifest['app_env'] ?? '?'));

        $this->table(['Data', 'Created', 'Updated', 'Unchanged'], collect($result['counts'])
            ->map(fn (array $count, string $set): array => [$set, $count['created'], $count['updated'], $count['unchanged']])->values()->all());
        $this->line("Media: {$result['media']['uploaded']} ".($dryRun ? 'to upload' : 'uploaded').", {$result['media']['present']} already present.");

        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        if ($result['changes'] === 0) {
            $this->info(($dryRun ? '[dry run] ' : '').'Nothing to change.');
        } else {
            $this->info($dryRun ? "[dry run] {$result['changes']} change(s) would be made; nothing was written." : "Imported: {$result['changes']} change(s).");
        }

        return self::SUCCESS;
    }
}
