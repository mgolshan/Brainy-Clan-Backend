<?php

namespace App\Modules\Lessons\Generation;

use RuntimeException;

/**
 * Gemini answered 429 with a quota that waiting a minute does not fix (daily quota, a limit of 0
 * on the free tier, or still limited after several waits). Not retried; resume the lesson later.
 */
class GeminiQuotaException extends RuntimeException {}
