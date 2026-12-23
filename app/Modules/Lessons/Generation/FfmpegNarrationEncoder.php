<?php

namespace App\Modules\Lessons\Generation;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * NarrationEncoder with ffmpeg / ffprobe (installed in the PHP image, docker/php/Dockerfile):
 * MP3 mono at `lessons.generation.mp3_bitrate`, leading/trailing silence trimmed, duration from
 * ffprobe. Raw PCM (no RIFF header) is read as s16le, 24 kHz, mono.
 */
class FfmpegNarrationEncoder implements NarrationEncoder
{
    public function encode(string $audio, string $mime): array
    {
        $directory = storage_path('app/private/lesson-tmp');

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create {$directory}.");
        }

        $base = $directory.'/'.Str::random(16);
        $isWav = str_starts_with($audio, 'RIFF');
        $input = $base.($isWav ? '.wav' : '.pcm');
        $output = $base.'.mp3';

        try {
            file_put_contents($input, $audio);

            $rate = preg_match('/rate=(\d+)/', $mime, $m) === 1 ? $m[1] : '24000';
            $inputFormat = $isWav ? [] : ['-f', 's16le', '-ar', $rate, '-ac', '1'];

            $encode = Process::timeout(120)->run([
                (string) config('lessons.generation.ffmpeg', 'ffmpeg'), '-y', '-hide_banner', '-loglevel', 'error',
                ...$inputFormat, '-i', $input,
                // Trim silence at the start and the end (reverse, trim, reverse back).
                '-af', 'silenceremove=start_periods=1:start_threshold=-50dB:start_silence=0.05,areverse,silenceremove=start_periods=1:start_threshold=-50dB:start_silence=0.15,areverse',
                '-ac', '1', '-codec:a', 'libmp3lame', '-b:a', (string) config('lessons.generation.mp3_bitrate', '64k'),
                $output,
            ]);

            if ($encode->failed() || ! is_file($output)) {
                throw new RuntimeException('ffmpeg failed: '.mb_strimwidth(trim($encode->errorOutput()), 0, 500, '…'));
            }

            $probe = Process::timeout(30)->run([
                (string) config('lessons.generation.ffprobe', 'ffprobe'), '-v', 'error',
                '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $output,
            ]);

            $seconds = (float) trim($probe->output());

            if ($probe->failed() || $seconds <= 0) {
                throw new RuntimeException('ffprobe could not read the clip duration: '.mb_strimwidth(trim($probe->errorOutput()), 0, 300, '…'));
            }

            return ['mp3' => (string) file_get_contents($output), 'duration_ms' => (int) round($seconds * 1000)];
        } finally {
            @unlink($input);
            @unlink($output);
        }
    }
}
