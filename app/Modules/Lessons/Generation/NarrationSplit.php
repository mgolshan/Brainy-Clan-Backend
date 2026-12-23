<?php

namespace App\Modules\Lessons\Generation;

/**
 * Where to cut a recording of N captions: at the N-1 longest silences inside it, then a sanity
 * check that each part's speaking time matches its caption's share of the words (the speaking rate
 * is taken from the recording itself). Pure logic, used by FfmpegNarrationSplitter.
 */
class NarrationSplit
{
    /** A part may be this much shorter / longer than its share of the words predicts. */
    public const float MIN_RATIO = 0.5;

    public const float MAX_RATIO = 2.0;

    /** Silences closer than this to the start or end of the recording are not between captions. */
    public const float EDGE_SECONDS = 0.15;

    /**
     * @param  list<array{start: float, end: float}>  $silences  detected silences, any order
     * @param  list<int>  $wordCounts
     * @return list<array{start: float, end: float}>|null one segment per caption, or null
     */
    public static function segments(array $silences, float $total, array $wordCounts): ?array
    {
        $count = count($wordCounts);

        if ($count === 0 || $total <= 0) {
            return null;
        }

        if ($count === 1) {
            return [['start' => 0.0, 'end' => $total]];
        }

        $inside = array_values(array_filter($silences, fn (array $s) => $s['start'] > self::EDGE_SECONDS && $s['end'] < $total - self::EDGE_SECONDS && $s['end'] > $s['start']));

        if (count($inside) < $count - 1) {
            return null;
        }

        usort($inside, fn (array $a, array $b) => ($b['end'] - $b['start']) <=> ($a['end'] - $a['start']));
        $cuts = array_slice($inside, 0, $count - 1);
        usort($cuts, fn (array $a, array $b) => $a['start'] <=> $b['start']);

        $segments = [];
        $speech = [];
        $previousEnd = 0.0;
        $previousCut = 0.0;

        foreach ($cuts as $cut) {
            $middle = ($cut['start'] + $cut['end']) / 2;
            $segments[] = ['start' => $previousCut, 'end' => $middle];
            $speech[] = max(0.0, $cut['start'] - $previousEnd);
            $previousCut = $middle;
            $previousEnd = $cut['end'];
        }

        $segments[] = ['start' => $previousCut, 'end' => $total];
        $speech[] = max(0.0, $total - $previousEnd);

        $totalWords = array_sum($wordCounts);
        $totalSpeech = array_sum($speech);

        if ($totalWords <= 0 || $totalSpeech <= 0) {
            return null;
        }

        foreach ($wordCounts as $index => $words) {
            $expected = $totalSpeech * $words / $totalWords;
            $ratio = $expected > 0 ? $speech[$index] / $expected : 0;

            if ($ratio < self::MIN_RATIO || $ratio > self::MAX_RATIO) {
                return null;
            }
        }

        return $segments;
    }

    /**
     * Silences from ffmpeg `silencedetect` output (stderr).
     *
     * @return list<array{start: float, end: float}>
     */
    public static function parseSilences(string $output, float $total): array
    {
        $silences = [];
        $start = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/silence_start:\s*(-?[\d.]+)/', $line, $m) === 1) {
                $start = max(0.0, (float) $m[1]);
            } elseif (preg_match('/silence_end:\s*([\d.]+)/', $line, $m) === 1 && $start !== null) {
                $silences[] = ['start' => $start, 'end' => (float) $m[1]];
                $start = null;
            }
        }

        if ($start !== null) {
            $silences[] = ['start' => $start, 'end' => $total];
        }

        return $silences;
    }
}
