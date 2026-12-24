<?php

namespace App\Modules\Content\Support;

use RuntimeException;

/**
 * A content bundle that cannot be exported or imported (missing media, bad manifest, hash
 * mismatch, unknown reference). Nothing was written when it is thrown during an import.
 */
class ContentBundleException extends RuntimeException
{
    /**
     * @param  list<string>  $problems
     */
    public static function withProblems(string $message, array $problems): self
    {
        $shown = array_slice($problems, 0, 20);
        $more = count($problems) - count($shown);

        return new self($message."\n - ".implode("\n - ", $shown).($more > 0 ? "\n - … and {$more} more" : ''));
    }
}
