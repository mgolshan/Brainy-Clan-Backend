<?php

namespace Database\Factories;

use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonScene;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A complete scene: picture, en + fr caption and alt text, en + fr narration.
 *
 * @extends Factory<LessonScene>
 */
class LessonSceneFactory extends Factory
{
    protected $model = LessonScene::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $hash = substr(md5((string) fake()->unique()->numberBetween(1, 999999)), 0, 12);

        return [
            'lesson_id' => Lesson::factory(),
            'position' => 1,
            'image_path' => "lessons/test/scene-{$hash}.webp",
            'image_prompt' => 'A friendly cartoon scene.',
            'image_alt' => ['en' => 'A picture', 'fr' => 'Une image'],
            'caption' => ['en' => 'This is a scene.', 'fr' => 'Voici une scène.'],
            'audio_paths' => ['en' => "lessons/test/scene-en-{$hash}.mp3", 'fr' => "lessons/test/scene-fr-{$hash}.mp3"],
            'audio_durations_ms' => ['en' => 4000, 'fr' => 4500],
            'motion' => 'zoom_in',
        ];
    }

    public function withoutAudio(): static
    {
        return $this->state(fn () => ['audio_paths' => null, 'audio_durations_ms' => null]);
    }
}
