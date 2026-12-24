<?php

namespace App\Modules\Lessons\Generation;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The lesson brief files (config `lessons.generation.briefs_files`: name => file, e.g. `starter`
 * = database/data/lessons/starter.php, `batch2` = database/data/lessons/batch2.php). Slugs are
 * unique across every file, so a brief always maps to one lesson.
 */
class StarterBriefs
{
    /**
     * @param  string|null  $set  one brief file by name (null = every file, in config order)
     * @return array<string, LessonBrief> slug => brief, in file order
     *
     * @throws RuntimeException when a file is missing, a brief is invalid, a slug repeats or the set is unknown
     */
    public function all(?string $set = null): array
    {
        $files = $this->files();

        if ($set !== null && ! isset($files[$set])) {
            throw new RuntimeException("Unknown brief file [{$set}]. Known: ".implode(', ', array_keys($files)).'.');
        }

        $briefs = [];
        $chosen = [];

        foreach ($files as $name => $file) {
            foreach ($this->load($file) as $brief) {
                if (isset($briefs[$brief->slug])) {
                    throw new RuntimeException("Duplicate brief slug [{$brief->slug}] in {$file}.");
                }

                $briefs[$brief->slug] = $brief;

                if ($set === null || $set === $name) {
                    $chosen[$brief->slug] = $brief;
                }
            }
        }

        return $chosen;
    }

    /**
     * @return list<string> the brief file names, in run order
     */
    public function sets(): array
    {
        return array_keys($this->files());
    }

    public function find(string $slug): ?LessonBrief
    {
        return $this->all()[$slug] ?? null;
    }

    /**
     * @return array<string, string> name => path
     */
    private function files(): array
    {
        $files = config('lessons.generation.briefs_files');

        if (! is_array($files) || $files === []) {
            throw new RuntimeException('No brief files configured (lessons.generation.briefs_files).');
        }

        $paths = [];

        foreach ($files as $name => $path) {
            $paths[(string) $name] = (string) $path;
        }

        return $paths;
    }

    /**
     * @return list<LessonBrief>
     */
    private function load(string $file): array
    {
        if (! is_file($file)) {
            throw new RuntimeException("Briefs file not found: {$file}");
        }

        $rows = require $file;

        if (! is_array($rows)) {
            throw new RuntimeException("Briefs file must return an array: {$file}");
        }

        $briefs = [];

        foreach (array_values($rows) as $index => $row) {
            try {
                $briefs[] = LessonBrief::fromArray(is_array($row) ? $row : []);
            } catch (ValidationException $e) {
                throw new RuntimeException('Brief #'.($index + 1).' in '.basename($file).' is invalid: '.implode(' ', $e->validator->errors()->all()), previous: $e);
            }
        }

        return $briefs;
    }
}
