<?php

namespace App\Modules\Lessons\Support;

use App\Modules\Lessons\Models\Lesson;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Writes lesson media to the `media` disk under content-hashed paths
 * (`lessons/{lesson uuid}/{name}-{hash}.{ext}`, docs/API.md "Lessons"), with long-lived cache
 * headers and the right content type. A changed file gets a new path, so CDN caches never go stale.
 */
class MediaStorage
{
    /** Extension => content type. */
    public const array CONTENT_TYPES = [
        'webp' => 'image/webp',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'aac' => 'audio/aac',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
    ];

    /** Hex characters of the content hash kept in the file name. */
    public const int HASH_LENGTH = 12;

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('lessons.media.disk', 'media'));
    }

    /**
     * `lessons/{uuid}/{name}-{hash}.{ext}`: `name` is slugged (e.g. "s1", "s1-fr", "thumb"), `hash`
     * the first 12 hex characters of the content's sha256.
     */
    public static function hashedPath(string $lessonUuid, string $name, string $contents, string $extension): string
    {
        $extension = strtolower(ltrim($extension, '.'));
        $hash = substr(hash('sha256', $contents), 0, self::HASH_LENGTH);
        $slug = Str::slug($name) ?: 'file';

        return "lessons/{$lessonUuid}/{$slug}-{$hash}.{$extension}";
    }

    /**
     * Stores the bytes under their content-hashed path and returns that path (to save on the
     * lesson / scene). Writing the same bytes twice is harmless (same path).
     */
    public function put(Lesson|string $lesson, string $name, string $contents, string $extension): string
    {
        $uuid = $lesson instanceof Lesson ? $lesson->uuid : $lesson;
        $path = self::hashedPath($uuid, $name, $contents, $extension);

        $this->disk()->put($path, $contents, [
            'CacheControl' => (string) config('lessons.media.cache_control'),
            'ContentType' => self::contentType($extension),
        ]);

        return $path;
    }

    /**
     * Stores a picture of the lesson cast (a persona's reference sheet) under
     * `lessons/cast/{name}-{hash}.{ext}` and returns that path.
     */
    public function putCast(string $name, string $contents, string $extension): string
    {
        return $this->put('cast', $name, $contents, $extension);
    }

    /**
     * Stores a local file (e.g. an admin upload's temporary file).
     */
    public function putFile(Lesson|string $lesson, string $name, string $localPath, ?string $extension = null): string
    {
        $contents = file_get_contents($localPath);

        if ($contents === false) {
            throw new InvalidArgumentException("Cannot read {$localPath}.");
        }

        return $this->put($lesson, $name, $contents, $extension ?? pathinfo($localPath, PATHINFO_EXTENSION));
    }

    public static function contentType(string $extension): string
    {
        $extension = strtolower(ltrim($extension, '.'));

        if (! isset(self::CONTENT_TYPES[$extension])) {
            throw new InvalidArgumentException("Unsupported media extension [{$extension}].");
        }

        return self::CONTENT_TYPES[$extension];
    }
}
