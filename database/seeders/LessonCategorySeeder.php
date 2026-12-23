<?php

namespace Database\Seeders;

use App\Modules\Content\Models\Category;
use App\Modules\Lessons\Models\LessonCategory;
use Illuminate\Database\Seeder;

/**
 * The 6 starter Watch & Learn categories (docs/API.md "Lessons"), in this order: the first two
 * (health, animals) are the free plan's. A category is listed in the app once it has a published
 * lesson. Each files its questions and points under a content category (run after
 * CategorySeeder). Matched on slug, so re-running updates names, icons and order; an admin's
 * `is_active` choice is kept.
 */
class LessonCategorySeeder extends Seeder
{
    /** @var array<string, array{name: array{en: string, fr: string}, icon: string, content: string}> */
    public const array CATEGORIES = [
        'health-body' => ['name' => ['en' => 'Health & body', 'fr' => 'Santé et corps'], 'icon' => 'heart', 'content' => 'human-body'],
        'animals' => ['name' => ['en' => 'Animals', 'fr' => 'Animaux'], 'icon' => 'paw', 'content' => 'animals'],
        'science-nature' => ['name' => ['en' => 'Science & nature', 'fr' => 'Sciences et nature'], 'icon' => 'flask', 'content' => 'science-nature'],
        'space' => ['name' => ['en' => 'Space', 'fr' => 'Espace'], 'icon' => 'rocket', 'content' => 'space'],
        'safety' => ['name' => ['en' => 'Staying safe', 'fr' => 'La sécurité'], 'icon' => 'shield', 'content' => 'life-skills'],
        'everyday-skills' => ['name' => ['en' => 'Everyday skills', 'fr' => 'La vie de tous les jours'], 'icon' => 'coins', 'content' => 'life-skills'],
    ];

    public function run(): void
    {
        $contentIds = Category::query()->whereIn('slug', array_column(self::CATEGORIES, 'content'))->pluck('id', 'slug');
        $sort = 0;

        foreach (self::CATEGORIES as $slug => $category) {
            $sort += 10;
            $existing = LessonCategory::query()->where('slug', $slug)->first();

            LessonCategory::query()->updateOrCreate(['slug' => $slug], [
                'name' => $category['name'],
                'icon' => $category['icon'],
                'sort' => $sort,
                'min_age' => null,
                'max_age' => null,
                'is_active' => $existing->is_active ?? true,
                'content_category_id' => $contentIds[$category['content']] ?? $existing?->content_category_id,
            ]);
        }
    }
}
