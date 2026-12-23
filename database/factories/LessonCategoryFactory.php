<?php

namespace Database\Factories;

use App\Modules\Content\Models\Category;
use App\Modules\Lessons\Models\LessonCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LessonCategory>
 */
class LessonCategoryFactory extends Factory
{
    protected $model = LessonCategory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = ucfirst(fake()->unique()->words(2, true));

        return [
            'slug' => str($name)->slug()->append('-'.fake()->unique()->numberBetween(1, 99999))->toString(),
            'name' => ['en' => $name, 'fr' => $name.' (fr)'],
            'icon' => fake()->randomElement(LessonCategory::ICONS),
            'sort' => 0,
            'min_age' => null,
            'max_age' => null,
            'is_active' => true,
            'content_category_id' => Category::factory(),
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
