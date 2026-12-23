<?php

namespace App\Modules\Lessons\Generation;

use GdImage;
use RuntimeException;

/**
 * Turns a generated picture (PNG / JPEG / WebP bytes) into the lesson formats with GD: a 1280×720
 * WebP scene picture and a 480×270 WebP thumbnail (config `lessons.generation.*`). Pictures that
 * are not exactly 16:9 are scaled to cover the frame and centre-cropped.
 */
class PictureProcessor
{
    /** Upper size goal for a scene picture; quality is lowered step by step above it. */
    public const int MAX_SCENE_BYTES = 150_000;

    public function scene(string $bytes): string
    {
        return $this->webp(
            $bytes,
            (int) config('lessons.generation.image_width', 1280),
            (int) config('lessons.generation.image_height', 720),
            (int) config('lessons.generation.webp_quality', 75),
            self::MAX_SCENE_BYTES,
        );
    }

    public function thumbnail(string $bytes): string
    {
        return $this->webp(
            $bytes,
            (int) config('lessons.generation.thumb_width', 480),
            (int) config('lessons.generation.thumb_height', 270),
            (int) config('lessons.generation.thumb_quality', 72),
            null,
        );
    }

    /**
     * PNG copy of a picture (used as the reference image for the next scenes, and for reviews).
     */
    public function png(string $bytes): string
    {
        $image = $this->open($bytes);
        ob_start();
        imagepng($image, null, 6);

        return (string) ob_get_clean();
    }

    private function webp(string $bytes, int $width, int $height, int $quality, ?int $maxBytes): string
    {
        $source = $this->open($bytes);
        $frame = $this->cover($source, $width, $height);

        do {
            ob_start();
            $ok = imagewebp($frame, null, $quality);
            $webp = (string) ob_get_clean();

            if (! $ok || $webp === '') {
                throw new RuntimeException('Could not encode the picture as WebP.');
            }

            $quality -= 8;
        } while ($maxBytes !== null && strlen($webp) > $maxBytes && $quality >= 40);

        return $webp;
    }

    private function open(string $bytes): GdImage
    {
        $image = @imagecreatefromstring($bytes);

        if (! $image instanceof GdImage) {
            throw new RuntimeException('The picture could not be read (not a PNG, JPEG or WebP image).');
        }

        return $image;
    }

    private function cover(GdImage $source, int $width, int $height): GdImage
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = max($width / $sourceWidth, $height / $sourceHeight);
        $cropWidth = (int) round($width / $scale);
        $cropHeight = (int) round($height / $scale);
        $x = (int) floor(($sourceWidth - $cropWidth) / 2);
        $y = (int) floor(($sourceHeight - $cropHeight) / 2);

        $frame = imagecreatetruecolor($width, $height);
        imagecopyresampled($frame, $source, 0, 0, $x, $y, $width, $height, $cropWidth, $cropHeight);

        return $frame;
    }
}
