<?php

namespace App\Filament\Resources\Lessons\Pages;

use App\Filament\Resources\Lessons\LessonGenerationActions;
use App\Filament\Resources\Lessons\LessonResource;
use App\Modules\Lessons\Actions\ChangeLessonStatus;
use App\Modules\Lessons\Models\Lesson;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Saves the lesson, then applies the status through ChangeLessonStatus: publishing checks the
 * publishing rule against the saved scenes and questions; a refusal rolls the save back and shows
 * the problems under Status.
 */
class EditLesson extends EditRecord
{
    protected static string $resource = LessonResource::class;

    protected function getHeaderActions(): array
    {
        return [
            LessonResource::publishWithQuestionsAction()->record($this->getRecord())
                ->after(fn () => $this->refreshFormData(['status'])),
            ...LessonGenerationActions::editHeaderActions(),
            LessonResource::previewAction()->record($this->getRecord()),
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Lesson $record */
        $status = (string) ($data['status'] ?? $record->status);
        unset($data['status'], $data['source']);

        $record->fill($data)->save();

        if ($status !== $record->status) {
            try {
                $record->unsetRelation('scenes')->unsetRelation('questions');
                app(ChangeLessonStatus::class)->handle($record, $status);
            } catch (ValidationException $exception) {
                $messages = $exception->validator->errors()->get('status');
                $hint = trim(LessonResource::draftQuestionsHint($record));

                throw ValidationException::withMessages(['data.status' => $hint === '' ? $messages : [...$messages, $hint]]);
            }
        }

        return $record;
    }
}
