<?php

namespace App\Filament\Resources\Lessons;

use App\Modules\Lessons\Generation\Filament\LessonGenerationAdminActions;
use Filament\Actions\Action;

/**
 * Where the AI lesson generator (app/Modules/Lessons/Generation) plugs its admin actions into the
 * Lessons resource. Each method returns Filament actions; the resource places them:
 *
 * - listHeaderActions(): on the Lessons list header (e.g. "Generate lesson").
 * - editHeaderActions(): on a lesson's edit page header, before Preview / Delete (e.g.
 *   "Regenerate all narration"). The action's record is the Lesson.
 * - sceneActions(): on each scene of the scenes repeater (e.g. "Regenerate picture",
 *   "Regenerate narration"). These are repeater item actions: the closure gets
 *   `array $arguments` (`$arguments['item']` = the repeater item key), `Repeater $component` and
 *   the page's `$livewire` (`$livewire->getRecord()` is the Lesson; the scene is
 *   `$component->getItemState($arguments['item'])`, with its `id` when saved). After changing a
 *   scene, call `$livewire->refreshFormData(['scenes'])` or redirect to the edit page.
 *
 * Filled by the generator: App\Modules\Lessons\Generation\Filament\LessonGenerationAdminActions.
 */
class LessonGenerationActions
{
    /**
     * @return list<Action>
     */
    public static function listHeaderActions(): array
    {
        return LessonGenerationAdminActions::listHeaderActions();
    }

    /**
     * @return list<Action>
     */
    public static function editHeaderActions(): array
    {
        return LessonGenerationAdminActions::editHeaderActions();
    }

    /**
     * @return list<Action>
     */
    public static function sceneActions(): array
    {
        return LessonGenerationAdminActions::sceneActions();
    }
}
