<?php

namespace App\Modules\Content\Models;

use App\Modules\Content\Support\ContentAvailability;
use App\Modules\Core\Contracts\InvalidatesReferenceCache;
use App\Modules\Core\Support\ReferenceDataBuilder;
use App\Modules\Identity\Models\User;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use Database\Factories\ContentItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One playable item. `payload` goes to the app; `answer` stays on the server until the
 * member has answered (the server is the referee).
 *
 * @property int $id
 * @property int $category_id
 * @property string $type_key
 * @property string $locale
 * @property string|null $translation_group
 * @property bool $cross_locale
 * @property int $difficulty
 * @property int|null $min_age
 * @property int|null $max_age
 * @property array<string, mixed> $payload
 * @property array<string, mixed> $answer
 * @property string $status
 * @property string $source
 * @property string|null $source_ref
 * @property int|null $content_batch_id
 * @property int|null $reviewed_by
 * @property Carbon|null $published_at
 * @property int|null $lesson_id Watch & Learn: the lesson this question belongs to (never picked by games)
 * @property int|null $lesson_position Watch & Learn: question order inside the lesson
 * @property-read Category $category
 * @property-read Lesson|null $lesson
 */
#[Fillable(['category_id', 'lesson_id', 'lesson_position', 'type_key', 'locale', 'translation_group', 'cross_locale', 'difficulty', 'min_age', 'max_age', 'payload', 'answer', 'status', 'source', 'source_ref', 'content_batch_id', 'reviewed_by', 'published_at'])]
#[UseFactory(ContentItemFactory::class)]
#[UseEloquentBuilder(ReferenceDataBuilder::class)]
class ContentItem extends Model implements InvalidatesReferenceCache
{
    /** @use HasFactory<ContentItemFactory> */
    use HasFactory, LogsActivity;

    public const string STATUS_DRAFT = 'draft';

    public const string STATUS_REVIEW = 'review';

    public const string STATUS_PUBLISHED = 'published';

    public const string STATUS_ARCHIVED = 'archived';

    public const array STATUSES = [self::STATUS_DRAFT, self::STATUS_REVIEW, self::STATUS_PUBLISHED, self::STATUS_ARCHIVED];

    public const array SOURCES = ['manual', 'seed', 'csv', 'ai', 'generated'];

    /**
     * A lesson question without a category is filed under its lesson category's content category
     * (play sessions, point entries and goals need one).
     */
    protected static function booted(): void
    {
        static::saving(function (ContentItem $item): void {
            if ($item->lesson_id !== null && empty($item->category_id)) {
                $categoryId = LessonCategory::query()
                    ->join('lessons', 'lessons.lesson_category_id', '=', 'lesson_categories.id')
                    ->where('lessons.id', $item->lesson_id)
                    ->value('lesson_categories.content_category_id');

                if ($categoryId !== null) {
                    $item->category_id = (int) $categoryId;
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'lesson_id' => 'integer',
            'lesson_position' => 'integer',
            'cross_locale' => 'boolean',
            'difficulty' => 'integer',
            'min_age' => 'integer',
            'max_age' => 'integer',
            'payload' => 'array',
            'answer' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /**
     * Called after every Eloquent write (ReferenceDataBuilder): saves, CSV imports, AI batch
     * reviews, bulk status changes and seeders running under `withoutEvents`.
     */
    public static function flushReferenceCaches(): void
    {
        ContentAvailability::flush();
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /**
     * Items the games may pick: everything but lesson questions (docs/API.md "Lessons": lesson
     * questions are never picked by normal sessions, family rounds or the warm-up game).
     *
     * @template TBuilder of Builder<ContentItem>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereNotLessonQuestion(Builder $query): Builder
    {
        return $query->whereNull('content_items.lesson_id');
    }

    /**
     * @param  Builder<ContentItem>  $query
     */
    public function scopeOutsideLessons(Builder $query): void
    {
        $query->whereNull('content_items.lesson_id');
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * @return BelongsTo<ContentBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ContentBatch::class, 'content_batch_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @param  Builder<ContentItem>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', self::STATUS_PUBLISHED);
    }

    /**
     * Items suitable for this age (null age = no age filter).
     *
     * @param  Builder<ContentItem>  $query
     */
    public function scopeForAge(Builder $query, ?int $age): void
    {
        if ($age !== null) {
            self::whereSuitableForAge($query, $age);
        }
    }

    /**
     * @template TBuilder of Builder<ContentItem>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereSuitableForAge(Builder $query, int $age): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('min_age')->orWhere('min_age', '<=', $age))
            ->where(fn (Builder $q) => $q->whereNull('max_age')->orWhere('max_age', '>=', $age));
    }

    /**
     * Items a member with this locale may play (docs/PLAN.md "Launch question bank and French
     * content"): English members get English items only; members of another locale get their
     * locale's items plus English items that are not language-bound (`cross_locale`) and, when
     * `$dedupe`, have no published translation in that locale (one correlated NOT EXISTS).
     *
     * @template TBuilder of Builder<ContentItem>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function whereAvailableInLocale(Builder $query, string $locale, bool $dedupe = true): Builder
    {
        if ($locale === 'en') {
            return $query->where('content_items.locale', 'en');
        }

        return $query->where(fn (Builder $q) => $q->where('content_items.locale', $locale)
            ->orWhere(function (Builder $english) use ($locale, $dedupe): void {
                $english->where('content_items.locale', 'en')->where('content_items.cross_locale', true);

                if ($dedupe) {
                    $english->where(fn (Builder $g) => $g->whereNull('content_items.translation_group')
                        ->orWhereNotExists(fn (QueryBuilder $sub) => $sub->selectRaw('1')
                            ->from('content_items as translations')
                            ->whereColumn('translations.translation_group', 'content_items.translation_group')
                            ->where('translations.locale', $locale)
                            ->where('translations.status', self::STATUS_PUBLISHED)));
                }
            }));
    }

    public function allowsAge(?int $age): bool
    {
        return $age === null || (($this->min_age === null || $age >= $this->min_age) && ($this->max_age === null || $age <= $this->max_age));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['status', 'difficulty', 'min_age', 'max_age', 'payload', 'answer', 'category_id'])
            ->logOnlyDirty()->useLogName('content');
    }
}
