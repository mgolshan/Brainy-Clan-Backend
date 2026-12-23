<?php

namespace App\Filament\Resources\Lessons\Pages;

use App\Filament\Resources\Lessons\LessonResource;
use App\Modules\Lessons\Models\Lesson;
use Filament\Resources\Pages\CreateRecord;

/**
 * A new lesson starts as draft or review (it has no questions yet); publish it from the edit page.
 */
class CreateLesson extends CreateRecord
{
    protected static string $resource = LessonResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! in_array($data['status'] ?? null, [Lesson::STATUS_DRAFT, Lesson::STATUS_REVIEW], true)) {
            $data['status'] = Lesson::STATUS_DRAFT;
        }

        $data['source'] = Lesson::SOURCE_MANUAL;

        return $data;
    }
}
