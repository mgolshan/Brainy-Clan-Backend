<?php

namespace Database\Factories;

use App\Modules\Content\Models\ContentItem;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Models\LessonScene;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A published lesson by default (no scenes or questions: use withScenes() / withQuestions()).
 *
 * @extends Factory<Lesson>
 */
class LessonFactory extends Factory
{
    protected $model = Lesson::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = ucfirst(fake()->unique()->words(3, true));

        return [
            'uuid' => (string) Str::uuid(),
            'lesson_category_id' => LessonCategory::factory(),
            'slug' => str($title)->slug()->append('-'.fake()->unique()->numberBetween(1, 99999))->toString(),
            'sort' => 0,
            'title' => ['en' => $title, 'fr' => $title.' (fr)'],
            'summary' => ['en' => 'A short lesson.', 'fr' => 'Une courte leçon.'],
            'min_age' => null,
            'max_age' => null,
            'status' => Lesson::STATUS_PUBLISHED,
            'thumbnail_path' => null,
            'source' => Lesson::SOURCE_MANUAL,
            'generation_meta' => null,
            'published_at' => now(),
        ];
    }

    public function draft(): static
    {
        return $this->state(fn () => ['status' => Lesson::STATUS_DRAFT, 'published_at' => null]);
    }

    public function inCategory(LessonCategory $category): static
    {
        return $this->state(fn () => ['lesson_category_id' => $category->id]);
    }

    public function withScenes(int $count = 2): static
    {
        return $this->afterCreating(function (Lesson $lesson) use ($count): void {
            for ($position = 1; $position <= $count; $position++) {
                LessonScene::factory()->create(['lesson_id' => $lesson->id, 'position' => $position]);
            }
        });
    }

    /**
     * `$count` published questions in English and in French (one translation group per question).
     */
    public function withQuestions(int $count = 3, bool $french = true): static
    {
        return $this->afterCreating(function (Lesson $lesson) use ($count, $french): void {
            $categoryId = $lesson->category()->value('content_category_id');

            for ($position = 1; $position <= $count; $position++) {
                $group = (string) Str::uuid();

                foreach ($french ? ['en', 'fr'] : ['en'] as $locale) {
                    ContentItem::factory()->create([
                        'category_id' => $categoryId,
                        'lesson_id' => $lesson->id,
                        'lesson_position' => $position,
                        'locale' => $locale,
                        'translation_group' => $group,
                        'cross_locale' => true,
                        'payload' => [
                            'question' => "Question {$position} ({$locale})?",
                            'choices' => [
                                ['id' => 'a', 'text' => 'Right'],
                                ['id' => 'b', 'text' => 'Wrong 1'],
                                ['id' => 'c', 'text' => 'Wrong 2'],
                            ],
                            'image_url' => null,
                        ],
                    ]);
                }
            }
        });
    }
}
