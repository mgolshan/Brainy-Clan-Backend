<?php

namespace App\Modules\Lessons\Generation;

/**
 * Splits one narration recording of several captions (read in one TTS request with long pauses
 * between them) into one clip per caption. Bound to FfmpegNarrationSplitter; tests bind a fake.
 */
interface NarrationSplitter
{
    /**
     * @param  list<int>  $wordCounts  words of each caption, in reading order
     * @return list<string>|null one WAV clip per caption, or null when the recording cannot be
     *                           split so that the parts match the captions
     */
    public function split(string $audio, string $mime, array $wordCounts): ?array;
}
