<?php

namespace App\Modules\Lessons\Support;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * Length of an audio file in milliseconds, measured with ffprobe (installed in the app image;
 * `lessons.generation.ffprobe`). Null when ffprobe is missing or cannot read the file; the admin
 * then types the length.
 */
class AudioDuration
{
    public static function measure(string $path): ?int
    {
        if (! is_file($path)) {
            return null;
        }

        try {
            $process = new Process([
                (string) config('lessons.generation.ffprobe', 'ffprobe'),
                '-v', 'error',
                '-show_entries', 'format=duration',
                '-of', 'default=noprint_wrappers=1:nokey=1',
                $path,
            ]);
            $process->setTimeout(20);
            $process->run();
        } catch (Throwable) {
            return null;
        }

        $seconds = trim($process->getOutput());

        if (! $process->isSuccessful() || ! is_numeric($seconds)) {
            return null;
        }

        return (int) round((float) $seconds * 1000);
    }
}
