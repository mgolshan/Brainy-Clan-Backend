<?php

namespace App\Modules\Lessons\Models;

use App\Modules\Content\Models\Category;
use Database\Factories\LessonCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A Watch & Learn category (docs/API.md "Lessons"). `name` is per locale ({"en": "...", "fr": "..."}).
 * `content_category_id`: the content category its lesson questions, sessions and point entries are
 * filed under (goals, stats and the ledger need one).
 *
 * @property int $id
 * @property string $slug
 * @property array<string, string> $name
 * @property string|null $icon
 * @property int $sort
 * @property int|null $min_age
 * @property int|null $max_age
 * @property bool $is_active
 * @property int|null $content_category_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Category|null $contentCategory
 */
#[Fillable(['slug', 'name', 'icon', 'sort', 'min_age', 'max_age', 'is_active', 'content_category_id'])]
#[UseFactory(LessonCategoryFactory::class)]
class LessonCategory extends Model
{
    /** @use HasFactory<LessonCategoryFactory> */
    use HasFactory;

    /** Icon keys the app knows how to render (docs/API.md "Lessons"). */
    public const array ICONS = ['heart', 'paw', 'flask', 'rocket', 'shield', 'coins', 'gear', 'leaf', 'globe', 'book'];

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'sort' => 'integer',
            'min_age' => 'integer',
            'max_age' => 'integer',
            'is_active' => 'boolean',
            'content_category_id' => 'integer',
        ];
    }

    /**
     * @return HasMany<Lesson, $this>
     */
    public function lessons(): HasMany
    {
        return $this->hasMany(Lesson::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function contentCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'content_category_id');
    }

    /**
     * @param  Builder<LessonCategory>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * @param  Builder<LessonCategory>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort')->orderBy('id');
    }

    /**
     * Name in the given locale, falling back to English, then to the slug.
     */
    public function localizedName(string $locale = 'en'): string
    {
        return $this->name[$locale] ?? $this->name['en'] ?? $this->slug;
    }

    /** Hidden only from members younger than min_age (max_age is a recommendation, as on lessons). */
    public function allowsAge(?int $age): bool
    {
        return $age === null || $this->min_age === null || $age >= $this->min_age;
    }
}
