<?php

namespace App\Modules\Lessons\Generation;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Gemini REST calls of the lesson generator (Interactions endpoint, `v1beta`), with Laravel's HTTP
 * client so tests use Http::fake():
 * - picture(): image generation (aistudio.google.com/docs/image-generation), 16:9.
 * - speech(): text-to-speech (aistudio.google.com/docs/speech-generation): one prebuilt voice, the
 *   delivery style as `speech_metadata` so it is never read aloud. Returns WAV or raw PCM
 *   (16-bit, 24 kHz, mono); NarrationEncoder turns either into MP3.
 * The API key is config('ai.providers.gemini.key') (GEMINI_API_KEY) and never logged.
 */
class GeminiClient
{
    /** Reference pictures accepted in one image request (Nano Banana: up to 14). */
    public const int MAX_REFERENCES = 14;

    public static function isConfigured(): bool
    {
        return filled(config('ai.providers.gemini.key'));
    }

    /**
     * @param  list<string>|string|null  $references  reference pictures (PNG, JPEG or WebP bytes), in
     *                                                the order the prompt names them (up to 14)
     * @return array{bytes: string, mime: string, usage: array<string, int>}
     */
    public function picture(string $prompt, array|string|null $references = null): array
    {
        $input = [['type' => 'text', 'text' => $prompt]];

        foreach (array_slice(array_values(array_filter((array) $references, fn ($bytes) => is_string($bytes) && $bytes !== '')), 0, self::MAX_REFERENCES) as $bytes) {
            $input[] = ['type' => 'image', 'mime_type' => self::imageMime($bytes), 'data' => base64_encode($bytes)];
        }

        $data = $this->post([
            'model' => (string) config('lessons.generation.image_model'),
            'store' => false,
            'input' => $input,
            'response_format' => [
                'type' => 'image',
                'mime_type' => 'image/png',
                'aspect_ratio' => '16:9',
                'image_size' => (string) config('lessons.generation.image_size', '1K'),
            ],
        ], (int) config('lessons.generation.image_timeout', 150), 'image');

        $block = $this->outputBlock($data, 'image');
        $bytes = base64_decode((string) ($block['data'] ?? ''), true);

        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('Gemini returned no picture'.$this->finishReason($data).'.');
        }

        return ['bytes' => $bytes, 'mime' => (string) ($block['mime_type'] ?? 'image/png'), 'usage' => $this->usage($data)];
    }

    /**
     * @return array{bytes: string, mime: string, usage: array<string, int>}
     */
    public function speech(string $text, string $voice, string $style): array
    {
        $data = $this->post([
            'model' => (string) config('lessons.generation.tts_model'),
            'store' => false,
            'input' => [[
                'type' => 'user_input',
                'content' => [[
                    'type' => 'text',
                    'text' => $text,
                    'annotations' => [['type' => 'speech_metadata', 'style' => $style]],
                ]],
            ]],
            'response_format' => ['type' => 'audio'],
            'generation_config' => ['speech_config' => [['voice' => $voice]]],
        ], (int) config('lessons.generation.tts_timeout', 90), 'tts');

        $block = $this->outputBlock($data, 'audio');
        $bytes = base64_decode((string) ($block['data'] ?? ''), true);

        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('Gemini returned no audio'.$this->finishReason($data).'.');
        }

        return ['bytes' => $bytes, 'mime' => (string) ($block['mime_type'] ?? 'audio/wav'), 'usage' => $this->usage($data)];
    }

    /**
     * Waits until this kind of request ('tts' or 'image') may go out under
     * config('lessons.generation.requests_per_minute'): calls are spaced 60 / rpm seconds apart.
     * The next free slot lives in the cache (shared by the CLI run and Horizon jobs); a short lock
     * hands out slots one at a time, the wait itself happens outside the lock.
     */
    private function pace(string $kind): void
    {
        $rpm = (int) config("lessons.generation.requests_per_minute.{$kind}", 0);

        if ($rpm <= 0) {
            return;
        }

        $interval = 60 / $rpm;
        $key = "lessons:gemini-pace:{$kind}";

        $wait = Cache::lock("{$key}:lock", 10)->block(10, function () use ($key, $interval): float {
            $now = now()->getPreciseTimestamp() / 1_000_000;
            $slot = max($now, (float) Cache::get($key, 0));
            Cache::put($key, $slot + $interval, 300);

            return $slot - $now;
        });

        if ($wait > 0) {
            Sleep::usleep((int) ceil($wait * 1_000_000));
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  'tts'|'image'  $kind  request kind for pacing
     * @return array<string, mixed>
     */
    private function post(array $body, int $timeout, string $kind): array
    {
        if (! self::isConfigured()) {
            throw new RuntimeException('Gemini is not configured (GEMINI_API_KEY).');
        }

        $waits = 0;

        while (true) {
            $this->pace($kind);

            try {
                $response = $this->client($timeout)->post('interactions', $body);
            } catch (ConnectionException $e) {
                throw new RuntimeException('Gemini connection error: '.$e->getMessage(), previous: $e);
            }

            if ($response->status() !== 429) {
                break;
            }

            // Rate limited: a per-minute limit is waited out (the delay Gemini suggests, with a floor
            // and a cap), a limit of zero or a daily quota is reported at once (resume later).
            $message = $this->errorMessage($response);
            $maxWaits = (int) config('lessons.generation.rate_limit_waits', 4);

            $daily = preg_match('/per[ _]?day|daily|limit: 0\b/i', $message.' '.$response->body()) === 1;

            if ($waits >= $maxWaits || $daily) {
                throw new GeminiQuotaException('Gemini quota reached (429): '.$message, self::suggestedRetrySeconds($response), $daily);
            }

            $waits++;
            Sleep::for($this->retryDelaySeconds($response, $waits))->seconds();
        }

        if ($response->status() === 402) {
            throw new GeminiQuotaException('Gemini prepaid credits are used up (402): '.$this->errorMessage($response), billing: true);
        }

        if ($response->failed()) {
            throw new RuntimeException('Gemini error '.$response->status().': '.$this->errorMessage($response));
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException('Gemini returned an unreadable answer.');
        }

        return $data;
    }

    public static function imageMime(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8") => 'image/jpeg',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            default => 'image/png',
        };
    }

    private function client(int $timeout): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('lessons.generation.gemini_url'), '/'))
            ->withHeaders(['x-goog-api-key' => (string) config('ai.providers.gemini.key')])
            ->acceptJson()
            ->asJson()
            ->connectTimeout(15)
            ->timeout($timeout)
            ->retry(2, 3000, fn ($exception) => $exception instanceof ConnectionException
                || ($exception instanceof RequestException && in_array($exception->response->status(), [500, 502, 503, 504], true)), throw: false);
    }

    /**
     * Gemini's own suggested wait in seconds (RetryInfo `retryDelay` such as "41525s", or "retry in
     * 11h32m5.2s" / "retry in 37.5s" in the message), uncapped; null when it gave none.
     */
    public static function suggestedRetrySeconds(Response $response): ?int
    {
        foreach ((array) $response->json('error.details', []) as $detail) {
            if (is_array($detail) && is_string($detail['retryDelay'] ?? null) && preg_match('/^(\d+(?:\.\d+)?)s$/', $detail['retryDelay'], $m) === 1) {
                return (int) ceil((float) $m[1]);
            }
        }

        $message = (string) $response->json('error.message', '');

        if (preg_match('/retry in ((?:\d+h)?(?:\d+m)?(?:\d+(?:\.\d+)?s)?)/i', $message, $m) === 1 && $m[1] !== '') {
            preg_match('/(?:(\d+)h)?(?:(\d+)m)?(?:(\d+(?:\.\d+)?)s)?/', $m[1], $parts);

            return (int) ceil(((int) ($parts[1] ?? 0)) * 3600 + ((int) ($parts[2] ?? 0)) * 60 + (float) ($parts[3] ?? 0));
        }

        return null;
    }

    /**
     * Seconds to wait after a 429: Gemini's RetryInfo `retryDelay` ("37s") when given, else a growing
     * backoff; at least 5 s and at most 90 s.
     */
    private function retryDelaySeconds(Response $response, int $attempt): int
    {
        foreach ((array) $response->json('error.details', []) as $detail) {
            if (is_array($detail) && is_string($detail['retryDelay'] ?? null) && preg_match('/^(\d+(?:\.\d+)?)s$/', $detail['retryDelay'], $m) === 1) {
                return (int) min(90, max(5, ceil((float) $m[1]) + 1));
            }
        }

        return min(90, 15 * $attempt);
    }

    /**
     * The first content block of that type in the interaction's output steps.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function outputBlock(array $data, string $type): array
    {
        foreach ((array) ($data['steps'] ?? []) as $step) {
            foreach ((array) (is_array($step) ? ($step['content'] ?? []) : []) as $block) {
                if (is_array($block) && ($block['type'] ?? null) === $type && filled($block['data'] ?? null)) {
                    return $block;
                }
            }
        }

        foreach ((array) ($data['outputs'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? null) === $type && filled($block['data'] ?? null)) {
                return $block;
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, int>
     */
    private function usage(array $data): array
    {
        $usage = (array) ($data['usage'] ?? []);

        return array_filter([
            'input_tokens' => (int) ($usage['total_input_tokens'] ?? 0),
            'output_tokens' => (int) ($usage['total_output_tokens'] ?? 0),
            'thought_tokens' => (int) ($usage['total_thought_tokens'] ?? 0),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function finishReason(array $data): string
    {
        $text = '';

        foreach ((array) ($data['steps'] ?? []) as $step) {
            foreach ((array) (is_array($step) ? ($step['content'] ?? []) : []) as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                    $text .= ' '.$block['text'];
                }
            }
        }

        $status = is_string($data['status'] ?? null) ? $data['status'] : null;

        return ($status !== null ? " (status {$status})" : '').($text !== '' ? ': '.mb_strimwidth(trim($text), 0, 300, '…') : '');
    }

    private function errorMessage(Response $response): string
    {
        $message = $response->json('error.message');

        return is_string($message) ? mb_strimwidth($message, 0, 500, '…') : mb_strimwidth($response->body(), 0, 300, '…');
    }
}
