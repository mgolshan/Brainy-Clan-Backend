<?php

namespace App\Modules\Lessons\Http\Resources;

use App\Modules\Lessons\Models\LessonScene;
use App\Modules\Lessons\Support\LessonEntry;
use App\Modules\Lessons\Support\MediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lesson detail (docs/API.md "Lessons" → "Objects"): the lesson and its scenes in the member's
 * locale, media as CDN URLs. Only for an unlocked lesson.
 *
 * @property LessonEntry $resource
 */
class LessonDetailResource extends JsonResource
{
    /**
     * @return array{lesson: array<string, mixed>, scenes: list<array{position: int, image_url: string|null, image_alt: string|null, caption: string|null, audio_url: string|null, duration_ms: int, motion: string}>}
     */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $locale = $entry->locale;

        return [
            'lesson' => LessonResource::present($entry),
            'scenes' => $entry->lesson->scenes->map(fn (LessonScene $scene): array => [
                'position' => $scene->position,
                'image_url' => MediaUrl::for($scene->image_path),
                'image_alt' => $scene->localizedAlt($locale),
                'caption' => $scene->localizedCaption($locale),
                'audio_url' => MediaUrl::for($scene->audioPathFor($locale)),
                'duration_ms' => $scene->durationMsFor($locale),
                'motion' => in_array($scene->motion, LessonScene::MOTIONS, true) ? $scene->motion : 'still',
            ])->values()->all(),
        ];
    }
}
