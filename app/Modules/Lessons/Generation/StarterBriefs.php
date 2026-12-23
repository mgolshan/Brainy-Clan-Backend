<?php

namespace App\Modules\Lessons\Generation;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The starter briefs (config `lessons.generation.briefs_file`, database/data/lessons/starter.php).
 */
class StarterBriefs
{
    /**
     * @return array<string, LessonBrief> slug => brief, in file order
     *
     * @throws RuntimeException when the file is missing or a brief is invalid
     */
    public function all(): array
    {
        $file = (string) config('lessons.generation.briefs_file');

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
                $brief = LessonBrief::fromArray(is_array($row) ? $row : []);
            } catch (ValidationException $e) {
                throw new RuntimeException('Brief #'.($index + 1).' is invalid: '.implode(' ', $e->validator->errors()->all()), previous: $e);
            }

            if (isset($briefs[$brief->slug])) {
                throw new RuntimeException("Duplicate brief slug [{$brief->slug}].");
            }

            $briefs[$brief->slug] = $brief;
        }

        return $briefs;
    }

    public function find(string $slug): ?LessonBrief
    {
        return $this->all()[$slug] ?? null;
    }
}
