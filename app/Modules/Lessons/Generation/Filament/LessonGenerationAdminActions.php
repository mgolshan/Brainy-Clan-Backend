<?php

namespace App\Modules\Lessons\Generation\Filament;

use App\Filament\Pages\AiLessonGenerator;
use App\Filament\Support\StaffAccess;
use App\Modules\Content\Actions\SaveContentItem;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Lessons\Generation\Jobs\GenerateLessonJob;
use App\Modules\Lessons\Generation\Jobs\RegenerateLessonMediaJob;
use App\Modules\Lessons\Generation\LessonGenerator;
use App\Modules\Lessons\Generation\QueueLessonGeneration;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonScene;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * The lesson generator's admin actions, placed by the Lessons resource through
 * App\Filament\Resources\Lessons\LessonGenerationActions: a link to the generator page, per-lesson
 * "Regenerate all narration" / "Resume generation" / "Approve AI questions", and per-scene
 * "Regenerate picture" / "Regenerate narration" (queued on the `ai` queue; errors land in the
 * lesson's generation status on the AI lesson generator page). Admins only (they cost money).
 */
class LessonGenerationAdminActions
{
    /**
     * @return list<Action>
     */
    public static function listHeaderActions(): array
    {
        return [
            Action::make('aiLessonGenerator')
                ->label('AI lesson generator')
                ->icon(Heroicon::OutlinedSparkles)
                ->color('gray')
                ->visible(fn () => StaffAccess::isAdmin())
                ->url(fn () => AiLessonGenerator::getUrl()),
        ];
    }

    /**
     * @return list<Action>
     */
    public static function editHeaderActions(): array
    {
        return [
            Action::make('approveAiQuestions')
                ->label('Approve AI questions')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Publishes this lesson\'s draft questions (both languages). Players only see them once the lesson itself is published.')
                ->visible(fn (Lesson $record) => StaffAccess::isAdmin()
                    && $record->questions()->where('status', ContentItem::STATUS_DRAFT)->exists())
                ->action(function (Lesson $record): void {
                    $count = self::approveQuestions($record);
                    Notification::make()->title("{$count} question(s) published")->success()->send();
                }),
            Action::make('resumeGeneration')
                ->label('Resume generation')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Generates the missing pictures and narration clips of this lesson (new model calls).')
                ->visible(fn (Lesson $record) => self::canGenerate($record) && ! LessonGenerator::isComplete($record))
                ->action(function (Lesson $record): void {
                    app(LessonGenerator::class)->meta($record, ['state' => LessonGenerator::STATE_QUEUED, 'error' => null, 'attempts' => [], 'queued_at' => now()->toIso8601String()]);
                    GenerateLessonJob::dispatch($record->id);
                    Notification::make()->title('Generation queued')->body('Follow it on the AI lesson generator page.')->success()->send();
                }),
            Action::make('regenerateAllNarration')
                ->label('Regenerate all narration')
                ->icon(Heroicon::OutlinedSpeakerWave)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Reads every caption again (both languages, one voice), e.g. after editing captions. The current clips are replaced.')
                ->visible(fn (Lesson $record) => self::canGenerate($record) && $record->status !== Lesson::STATUS_ARCHIVED)
                ->action(function (Lesson $record): void {
                    $record->loadMissing('scenes');

                    foreach ($record->scenes as $scene) {
                        RegenerateLessonMediaJob::dispatch($scene->id, RegenerateLessonMediaJob::NARRATION);
                    }

                    Notification::make()->title('Narration queued')->body($record->scenes->count().' scene(s), about 10 seconds each. Reload the page to hear them.')->success()->send();
                }),
        ];
    }

    /**
     * @return list<Action>
     */
    public static function sceneActions(): array
    {
        return [
            Action::make('regeneratePicture')
                ->label('Regenerate picture')
                ->icon(Heroicon::OutlinedPhoto)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Draws this scene again from its picture prompt (save the lesson first if you changed the prompt). The current picture is replaced.')
                ->visible(fn () => QueueLessonGeneration::isConfigured() && StaffAccess::isAdmin())
                ->action(function (array $arguments, Repeater $component): void {
                    $scene = self::scene($arguments, $component);

                    if ($scene === null) {
                        Notification::make()->title('Save the lesson first')->warning()->send();

                        return;
                    }

                    RegenerateLessonMediaJob::dispatch($scene->id, RegenerateLessonMediaJob::PICTURE);
                    Notification::make()->title("Scene {$scene->position}: new picture queued")->body('Takes about 20 seconds; reload the page to see it.')->success()->send();
                }),
            Action::make('regenerateNarration')
                ->label('Regenerate narration')
                ->icon(Heroicon::OutlinedSpeakerWave)
                ->color('gray')
                ->schema([
                    Select::make('locale')->label('Language')->options(['both' => 'English and French', 'en' => 'English', 'fr' => 'French'])->default('both')->required(),
                ])
                ->modalDescription('Reads this scene\'s saved caption again with the lesson\'s voice. Save the lesson first if you changed the caption.')
                ->visible(fn () => QueueLessonGeneration::isConfigured() && StaffAccess::isAdmin())
                ->action(function (array $arguments, array $data, Repeater $component): void {
                    $scene = self::scene($arguments, $component);

                    if ($scene === null) {
                        Notification::make()->title('Save the lesson first')->warning()->send();

                        return;
                    }

                    $locale = in_array($data['locale'] ?? null, Lesson::LOCALES, true) ? (string) $data['locale'] : null;
                    RegenerateLessonMediaJob::dispatch($scene->id, RegenerateLessonMediaJob::NARRATION, $locale);
                    Notification::make()->title("Scene {$scene->position}: narration queued")->body('Takes a few seconds; reload the page to hear it.')->success()->send();
                }),
        ];
    }

    /**
     * Publishes the lesson's draft questions; returns how many.
     */
    public static function approveQuestions(Lesson $lesson): int
    {
        $save = app(SaveContentItem::class);
        $items = $lesson->questions()->where('status', ContentItem::STATUS_DRAFT)->get();

        foreach ($items as $item) {
            $save->handle(['status' => ContentItem::STATUS_PUBLISHED, 'reviewed_by' => auth()->id()], $item);
        }

        return $items->count();
    }

    private static function canGenerate(Lesson $lesson): bool
    {
        return StaffAccess::isAdmin() && QueueLessonGeneration::isConfigured() && $lesson->scenes()->exists();
    }

    /**
     * The saved scene of a repeater item (relationship items are keyed "record-{id}"), only if it
     * belongs to the lesson being edited.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function scene(array $arguments, Repeater $component): ?LessonScene
    {
        $key = (string) ($arguments['item'] ?? '');
        $id = null;

        try {
            $id = $component->getItemState($key)['id'] ?? null;
        } catch (\Throwable) {
            // Fall back to the relationship item key below.
        }

        if (! is_numeric($id) && preg_match('/^record-(\d+)$/', $key, $match) === 1) {
            $id = $match[1];
        }

        $record = $component->getRecord();
        $lessonId = $record instanceof Lesson ? $record->id : null;

        return is_numeric($id)
            ? LessonScene::query()->whereKey((int) $id)->when($lessonId !== null, fn ($query) => $query->where('lesson_id', $lessonId))->first()
            : null;
    }
}
