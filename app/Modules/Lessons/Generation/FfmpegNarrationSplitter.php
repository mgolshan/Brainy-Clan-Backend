<?php

namespace App\Modules\Lessons\Generation;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * NarrationSplitter with ffmpeg: `silencedetect` finds the pauses (config `split_noise_db`,
 * `split_min_silence`), NarrationSplit picks the cuts and checks them against the captions, and
 * each part is written as a 16-bit mono WAV (NarrationEncoder trims and encodes it afterwards).
 * Raw PCM (no RIFF header) is read as s16le, 24 kHz, mono.
 */
class FfmpegNarrationSplitter implements NarrationSplitter
{
    public function split(string $audio, string $mime, array $wordCounts): ?array
    {
        $directory = storage_path('app/private/lesson-tmp');

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create {$directory}.");
        }

        $base = $directory.'/'.Str::random(16);
        $isWav = str_starts_with($audio, 'RIFF');
        $input = $base.($isWav ? '.wav' : '.pcm');
        $rate = preg_match('/rate=(\d+)/', $mime, $m) === 1 ? $m[1] : '24000';
        $inputFormat = $isWav ? [] : ['-f', 's16le', '-ar', $rate, '-ac', '1'];
        $ffmpeg = (string) config('lessons.generation.ffmpeg', 'ffmpeg');
        $outputs = [];

        try {
            file_put_contents($input, $audio);

            $total = $isWav ? $this->wavSeconds($input) : strlen($audio) / (2 * (int) $rate);

            if ($total <= 0) {
                return null;
            }

            $detect = Process::timeout(120)->run([
                $ffmpeg, '-hide_banner', '-nostats', ...$inputFormat, '-i', $input,
                '-af', 'silencedetect=noise='.(int) config('lessons.generation.split_noise_db', -40).'dB:d='.(float) config('lessons.generation.split_min_silence', 0.45),
                '-f', 'null', '-',
            ]);

            if ($detect->failed()) {
                throw new RuntimeException('ffmpeg silencedetect failed: '.mb_strimwidth(trim($detect->errorOutput()), 0, 500, '…'));
            }

            $segments = NarrationSplit::segments(NarrationSplit::parseSilences($detect->errorOutput().$detect->output(), $total), $total, $wordCounts);

            if ($segments === null) {
                return null;
            }

            $parts = [];

            foreach ($segments as $index => $segment) {
                $output = "{$base}-{$index}.wav";
                $outputs[] = $output;
                $cut = Process::timeout(120)->run([
                    $ffmpeg, '-y', '-hide_banner', '-loglevel', 'error', ...$inputFormat, '-i', $input,
                    '-ss', sprintf('%.3f', $segment['start']), '-to', sprintf('%.3f', $segment['end']),
                    '-ac', '1', '-c:a', 'pcm_s16le', $output,
                ]);

                if ($cut->failed() || ! is_file($output)) {
                    throw new RuntimeException('ffmpeg could not cut the narration: '.mb_strimwidth(trim($cut->errorOutput()), 0, 500, '…'));
                }

                $parts[] = (string) file_get_contents($output);
            }

            return $parts;
        } finally {
            @unlink($input);

            foreach ($outputs as $output) {
                @unlink($output);
            }
        }
    }

    private function wavSeconds(string $path): float
    {
        $probe = Process::timeout(30)->run([
            (string) config('lessons.generation.ffprobe', 'ffprobe'), '-v', 'error',
            '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $path,
        ]);

        return $probe->failed() ? 0.0 : (float) trim($probe->output());
    }
}
