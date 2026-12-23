<?php

namespace App\Modules\Lessons\Models;

use Database\Factories\LessonSceneFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One scene of a lesson: one picture, one caption and one narration clip per locale. Paths are
 * object-storage paths on the `media` disk (content-hashed, see MediaStorage); the API turns them
 * into CDN URLs (MediaUrl).
 *
 * @property int $id
 * @property int $lesson_id
 * @property int $position 1-based
 * @property string|null $image_path
 * @property string|null $image_prompt
 * @property list<string>|null $characters cast ids shown in the picture (LessonCast), e.g. ["mia", "dad"]
 * @property array<string, string>|null $image_alt
 * @property array<string, string>|null $caption
 * @property array<string, string|null>|null $audio_paths {en, fr}
 * @property array<string, int|null>|null $audio_durations_ms {en, fr}
 * @property string $motion
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Lesson $lesson
 */
#[Fillable(['lesson_id', 'position', 'image_path', 'image_prompt', 'characters', 'image_alt', 'caption', 'audio_paths', 'audio_durations_ms', 'motion'])]
#[UseFactory(LessonSceneFactory::class)]
class LessonScene extends Model
{
    /** @use HasFactory<LessonSceneFactory> */
    use HasFactory;

    public const array MOTIONS = ['zoom_in', 'zoom_out', 'pan_left', 'pan_right', 'still'];

    /** Pause added after a narration clip (docs/API.md: "plus a short pause"). */
    public const int NARRATION_PAUSE_MS = 600;

    /** Reading-time estimate without audio: per word, with a floor. */
    public const int READING_MS_PER_WORD = 400;

    public const int READING_MIN_MS = 3000;

    /** @var array<string, mixed> */
    protected $attributes = [
        'motion' => 'still',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'characters' => 'array',
            'image_alt' => 'array',
            'caption' => 'array',
            'audio_paths' => 'array',
            'audio_durations_ms' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    public function localizedCaption(string $locale): ?string
    {
        return self::pick($this->caption, $locale);
    }

    public function localizedAlt(string $locale): ?string
    {
        return self::pick($this->image_alt, $locale);
    }

    /**
     * The narration clip of that locale; English only when the locale has no caption of its own
     * (an English voice under a French caption would not match).
     */
    public function audioPathFor(string $locale): ?string
    {
        $paths = $this->audio_paths ?? [];

        if (filled($paths[$locale] ?? null)) {
            return (string) $paths[$locale];
        }

        if ($locale !== 'en' && ! filled($this->caption[$locale] ?? null) && filled($paths['en'] ?? null)) {
            return (string) $paths['en'];
        }

        return null;
    }

    /**
     * Narration length in that locale plus a short pause, or a reading-time estimate of the caption
     * when there is no clip.
     */
    public function durationMsFor(string $locale): int
    {
        $path = $this->audioPathFor($locale);

        if ($path !== null) {
            $durations = $this->audio_durations_ms ?? [];
            $clipLocale = $path === ($this->audio_paths[$locale] ?? null) ? $locale : 'en';
            $ms = (int) ($durations[$clipLocale] ?? 0);

            if ($ms > 0) {
                return $ms + self::NARRATION_PAUSE_MS;
            }
        }

        $words = count(preg_split('/\s+/u', trim((string) $this->localizedCaption($locale)), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return max(self::READING_MIN_MS, $words * self::READING_MS_PER_WORD);
    }

    /**
     * @param  array<string, string>|null  $values
     */
    private static function pick(?array $values, string $locale): ?string
    {
        $value = $values[$locale] ?? null;

        if (! filled($value)) {
            $value = $values['en'] ?? null;
        }

        return filled($value) ? (string) $value : null;
    }
}
