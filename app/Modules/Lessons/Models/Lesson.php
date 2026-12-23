<?php

namespace App\Modules\Lessons\Models;

use App\Modules\Content\Models\ContentItem;
use Database\Factories\LessonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A short illustrated, narrated lesson (docs/API.md "Lessons"): scenes, then a few questions.
 * Questions are ordinary multiple-choice content items with `lesson_id` set (ordered by
 * `lesson_position`, one row per locale sharing a `translation_group`); their `category_id` is
 * filled from the lesson category's `content_category_id` when left empty (ContentItem saving hook).
 * Media paths live under `lessons/{uuid}/` on the `media` disk (MediaStorage).
 *
 * @property int $id
 * @property string $uuid
 * @property int $lesson_category_id
 * @property string $slug
 * @property int $sort
 * @property array<string, string> $title
 * @property array<string, string>|null $summary
 * @property int|null $min_age
 * @property int|null $max_age
 * @property string $status
 * @property string|null $thumbnail_path
 * @property string $source
 * @property array<string, mixed>|null $generation_meta
 * @property Carbon|null $published_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read LessonCategory $category
 * @property-read Collection<int, LessonScene> $scenes
 * @property-read Collection<int, ContentItem> $questions
 */
#[Fillable(['uuid', 'lesson_category_id', 'slug', 'sort', 'title', 'summary', 'min_age', 'max_age', 'status', 'thumbnail_path', 'source', 'generation_meta', 'published_at'])]
#[UseFactory(LessonFactory::class)]
class Lesson extends Model
{
    /** @use HasFactory<LessonFactory> */
    use HasFactory;

    public const string STATUS_DRAFT = 'draft';

    public const string STATUS_REVIEW = 'review';

    public const string STATUS_PUBLISHED = 'published';

    public const string STATUS_ARCHIVED = 'archived';

    public const array STATUSES = [self::STATUS_DRAFT, self::STATUS_REVIEW, self::STATUS_PUBLISHED, self::STATUS_ARCHIVED];

    public const string SOURCE_AI = 'ai';

    public const string SOURCE_MANUAL = 'manual';

    public const array SOURCES = [self::SOURCE_AI, self::SOURCE_MANUAL];

    /** Locales a lesson is written in (captions and questions). */
    public const array LOCALES = ['en', 'fr'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'source' => self::SOURCE_MANUAL,
    ];

    protected static function booted(): void
    {
        static::creating(function (Lesson $lesson): void {
            if (blank($lesson->uuid)) {
                $lesson->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'lesson_category_id' => 'integer',
            'sort' => 'integer',
            'title' => 'array',
            'summary' => 'array',
            'min_age' => 'integer',
            'max_age' => 'integer',
            'generation_meta' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LessonCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(LessonCategory::class, 'lesson_category_id');
    }

    /**
     * @return HasMany<LessonScene, $this>
     */
    public function scenes(): HasMany
    {
        return $this->hasMany(LessonScene::class)->orderBy('position');
    }

    /**
     * Every question row (all locales and statuses), in question order.
     *
     * @return HasMany<ContentItem, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(ContentItem::class)->orderBy('lesson_position')->orderBy('id');
    }

    /**
     * @param  Builder<Lesson>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('lessons.status', self::STATUS_PUBLISHED);
    }

    /**
     * Lessons that fit this age (null bounds = no limit; null age = no filter).
     *
     * @param  Builder<Lesson>  $query
     */
    public function scopeForAge(Builder $query, ?int $age): void
    {
        if ($age !== null) {
            $query->where(fn (Builder $q) => $q->whereNull('lessons.min_age')->orWhere('lessons.min_age', '<=', $age))
                ->where(fn (Builder $q) => $q->whereNull('lessons.max_age')->orWhere('lessons.max_age', '>=', $age));
        }
    }

    /**
     * @param  Builder<Lesson>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('lessons.sort')->orderBy('lessons.id');
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function allowsAge(?int $age): bool
    {
        return $age === null || (($this->min_age === null || $age >= $this->min_age) && ($this->max_age === null || $age <= $this->max_age));
    }

    public function localizedTitle(string $locale): string
    {
        return $this->title[$locale] ?? $this->title['en'] ?? $this->slug;
    }

    public function localizedSummary(string $locale): ?string
    {
        $value = $this->summary[$locale] ?? null;

        if (! filled($value)) {
            $value = $this->summary['en'] ?? null;
        }

        return filled($value) ? (string) $value : null;
    }

    /**
     * The folder of this lesson's media on the `media` disk.
     */
    public function mediaDirectory(): string
    {
        return 'lessons/'.$this->uuid;
    }
}
