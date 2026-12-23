<?php

namespace App\Modules\Lessons\Actions;

use App\Modules\Content\Models\ContentItem;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonScene;
use App\Modules\Lessons\Support\LessonQuestions;

/**
 * The publishing rule (docs/API.md "Lessons" → "Storage and data model"): at least one scene; every
 * scene has a picture and an English and a French caption; at least one published question per
 * locale; and the lesson's length in each locale (narration plus pause, or the reading-time
 * estimate where a clip is missing) within `lessons.min_seconds`..`lessons.max_seconds` (30–180).
 * Two queries at most (scenes and questions, skipped when loaded).
 */
class CheckLessonPublishable
{
    /**
     * @return list<string> human-readable problems; empty when the lesson may be published
     */
    public function errors(Lesson $lesson): array
    {
        $lesson->loadMissing(['scenes', 'questions']);
        $errors = [];
        $scenes = $lesson->scenes;

        if ($scenes->isEmpty()) {
            $errors[] = 'Add at least one scene.';
        }

        foreach ($scenes as $scene) {
            if (blank($scene->image_path)) {
                $errors[] = "Scene {$scene->position} has no picture.";
            }

            foreach (Lesson::LOCALES as $locale) {
                if (blank($scene->caption[$locale] ?? null)) {
                    $errors[] = "Scene {$scene->position} has no ".self::language($locale).' caption.';
                }
            }
        }

        foreach (Lesson::LOCALES as $locale) {
            $published = $lesson->questions->filter(fn (ContentItem $item): bool => $item->locale === $locale
                && $item->status === ContentItem::STATUS_PUBLISHED
                && $item->type_key === LessonQuestions::TYPE);

            if ($published->isEmpty()) {
                $errors[] = 'Add at least one published '.self::language($locale).' question.';
            }
        }

        if ($scenes->isNotEmpty()) {
            $min = (int) config('lessons.min_seconds', 30);
            $max = (int) config('lessons.max_seconds', 180);

            foreach (Lesson::LOCALES as $locale) {
                $seconds = (int) round($scenes->sum(fn (LessonScene $scene): int => $scene->durationMsFor($locale)) / 1000);

                if ($seconds < $min || $seconds > $max) {
                    $errors[] = 'The '.self::language($locale)." version is {$seconds} seconds long; a lesson must be {$min} to {$max} seconds.";
                }
            }
        }

        return $errors;
    }

    private static function language(string $locale): string
    {
        return match ($locale) {
            'fr' => 'French',
            default => 'English',
        };
    }
}
