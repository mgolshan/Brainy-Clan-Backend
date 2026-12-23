<?php

namespace App\Modules\Lessons\Http\Resources;

use App\Modules\Lessons\Support\LessonCategoryEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * LessonCategory (docs/API.md "Lessons" → "Objects").
 *
 * @property LessonCategoryEntry $resource
 */
class LessonCategoryResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, icon: string|null, sort: int, lesson_count: int, completed_count: int, is_locked: bool}
     */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $category = $entry->category;

        return [
            'id' => $category->id,
            'slug' => $category->slug,
            'name' => $category->localizedName($entry->locale),
            'icon' => $category->icon,
            'sort' => $category->sort,
            'lesson_count' => count($entry->lessonIds),
            'completed_count' => $entry->completedCount,
            'is_locked' => $entry->isLocked,
        ];
    }
}
