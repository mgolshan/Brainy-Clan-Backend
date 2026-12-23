<?php

namespace App\Modules\Lessons\Generation;

/**
 * Encodes a narration clip (WAV, or raw 16-bit 24 kHz mono PCM as Gemini TTS returns it) to MP3
 * and measures its length. Bound to FfmpegNarrationEncoder; tests bind a fake.
 */
interface NarrationEncoder
{
    /**
     * @return array{mp3: string, duration_ms: int}
     */
    public function encode(string $audio, string $mime): array;
}
