<?php

namespace App\Filament\Resources\Lessons;

use App\Modules\Lessons\Support\AudioDuration;
use App\Modules\Lessons\Support\MediaStorage;
use App\Modules\Lessons\Support\MediaUrl;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * File fields of the lesson form: uploads go to the `media` disk under content-hashed paths
 * (MediaStorage), previews load from the CDN (MediaUrl), never from storage. Removing a file only
 * clears the field: stored files are immutable and may still be cached, so they are kept.
 */
class LessonMediaUpload
{
    /** Picture upload limit in KB. */
    public const int IMAGE_MAX_KB = 4096;

    /** Narration upload limit in KB. */
    public const int AUDIO_MAX_KB = 8192;

    /**
     * @param  string  $field  state path, e.g. `image_path` or `thumbnail_path`
     * @param  string  $name  file name stem, e.g. `scene` or `thumb`
     * @param  string  $uuidPath  relative path of the lesson's `uuid` field from this field's container
     */
    public static function image(string $field, string $name, string $uuidPath): FileUpload
    {
        return self::base($field, $name, $uuidPath)
            ->image()
            ->acceptedFileTypes(['image/webp', 'image/png', 'image/jpeg'])
            ->maxSize(self::IMAGE_MAX_KB)
            ->imagePreviewHeight('160')
            ->helperText('16:9 picture without any text (WebP 1280×720 preferred). Shown from the CDN.');
    }

    /**
     * Narration clip of one locale; measures the clip into `$durationField` when ffprobe is available.
     */
    public static function audio(string $field, string $name, string $uuidPath, string $durationField): FileUpload
    {
        return self::base($field, $name, $uuidPath)
            ->acceptedFileTypes(['audio/mpeg', 'audio/mp3', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/ogg', 'audio/wav', 'audio/x-wav'])
            ->maxSize(self::AUDIO_MAX_KB)
            ->previewable(false)
            ->live()
            ->afterStateUpdated(function (mixed $state, Set $set) use ($durationField): void {
                $file = is_array($state) ? collect($state)->first() : $state;

                if ($file instanceof TemporaryUploadedFile) {
                    $ms = AudioDuration::measure($file->getRealPath());

                    if ($ms !== null) {
                        $set($durationField, $ms);
                    }
                }
            });
    }

    private static function base(string $field, string $name, string $uuidPath): FileUpload
    {
        return FileUpload::make($field)
            ->disk((string) config('lessons.media.disk', 'media'))
            ->fetchFileInformation(false)
            ->getUploadedFileUsing(fn (string $file): array => [
                'name' => basename($file),
                'size' => 0,
                'type' => null,
                'url' => (string) MediaUrl::for($file),
            ])
            ->saveUploadedFileUsing(function (TemporaryUploadedFile $file, Get $get) use ($name, $uuidPath): string {
                $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin');

                return app(MediaStorage::class)->putFile((string) $get($uuidPath), $name, $file->getRealPath(), $extension === 'jpeg' ? 'jpg' : $extension);
            })
            ->deleteUploadedFileUsing(fn (): null => null);
    }
}
