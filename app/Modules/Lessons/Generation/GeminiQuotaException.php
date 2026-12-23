<?php

namespace App\Modules\Lessons\Generation;

use Illuminate\Support\Carbon;
use RuntimeException;
use Throwable;

/**
 * Gemini answered 429 with a quota that waiting a minute does not fix (daily quota, a limit of 0
 * on the free tier, or still limited after several waits). Not retried; resume the lesson later.
 * `retryAfterSeconds` is Gemini's suggested wait (RetryInfo `retryDelay` or "retry in 11h2m3s"
 * in the message) when it gave one; `daily` tells a per-day quota; `billing` an empty prepaid
 * balance (HTTP 402: nothing works until someone adds credits).
 */
class GeminiQuotaException extends RuntimeException
{
    /** How long to wait before trying again after an empty prepaid balance. */
    public const int BILLING_RETRY_SECONDS = 3600;

    public function __construct(string $message, public readonly ?int $retryAfterSeconds = null, public readonly bool $daily = false, ?Throwable $previous = null, public readonly bool $billing = false)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * When the quota is expected back: Gemini's suggested wait, else (daily quota) the next
     * midnight Pacific time, when Gemini resets daily quotas; an hour for an empty balance (to
     * check again whether credits were added); null when unknown.
     */
    public function retryAt(): ?Carbon
    {
        if ($this->billing) {
            return now()->addSeconds(self::BILLING_RETRY_SECONDS);
        }

        if ($this->retryAfterSeconds !== null) {
            return now()->addSeconds($this->retryAfterSeconds);
        }

        return $this->daily ? now('America/Los_Angeles')->addDay()->startOfDay()->setTimezone(config('app.timezone', 'UTC')) : null;
    }
}
