<?php

namespace App\Modules\Lessons\Support;

/**
 * Turns a stored media path (on the `media` disk) into its public CDN URL
 * (`lessons.media.cdn_url` + path). Never a storage URL: the bucket is only read through the CDN.
 */
class MediaUrl
{
    /**
     * `null` for an empty path. Absolute http(s) URLs are returned unchanged (already public).
     */
    public static function for(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }

        $base = rtrim((string) config('lessons.media.cdn_url'), '/');
        $encoded = implode('/', array_map(rawurlencode(...), explode('/', ltrim($path, '/'))));

        return $base.'/'.$encoded;
    }
}
