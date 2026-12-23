<?php

namespace App\Filament\Pages;

use App\Filament\Support\StaffAccess;
use App\Modules\Lessons\Generation\GeminiClient;
use App\Modules\Lessons\Generation\Jobs\RegenerateCastSheetJob;
use App\Modules\Lessons\Generation\LessonCast;
use App\Modules\Lessons\Models\LessonCastMember;
use App\Modules\Lessons\Support\MediaUrl;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Lesson cast: the recurring family of the Watch & Learn pictures (database/data/lessons/cast.php)
 * with each persona's description and approved reference sheet. Staff can look; "Regenerate
 * sheet" (a paid Gemini picture, queued on the `ai` queue) is for admins only. A new sheet changes
 * how the persona looks in every picture drawn afterwards, so check it before drawing more.
 */
class LessonCastPage extends Page
{
    protected string $view = 'filament.pages.lesson-cast';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Lessons';

    protected static ?int $navigationSort = 25;

    protected static ?string $title = 'Lesson cast';

    protected static ?string $slug = 'lesson-cast';

    public static function canAccess(): bool
    {
        return StaffAccess::isStaff();
    }

    public function canRegenerate(): bool
    {
        return StaffAccess::isAdmin() && GeminiClient::isConfigured();
    }

    /**
     * @return list<array{id: string, name: string, name_fr: string, role: string, age: int, look: string, outfits: array<string, string>, personality: string, sheet_url: string|null, meta: array<string, mixed>}>
     */
    public function personas(): array
    {
        $cast = app(LessonCast::class);
        $members = LessonCastMember::query()->get()->keyBy('persona');
        $rows = [];

        foreach ($cast->personas() as $id => $persona) {
            $member = $members->get($id);
            $rows[] = [
                'id' => $id,
                'name' => $persona['name']['en'],
                'name_fr' => $persona['name']['fr'],
                'role' => $persona['role']['en'],
                'age' => $persona['age'],
                'look' => $persona['look'],
                'outfits' => $persona['outfits'],
                'personality' => $persona['personality'],
                'sheet_url' => MediaUrl::for($member?->sheet_path),
                'meta' => $member->sheet_meta ?? [],
            ];
        }

        return $rows;
    }

    public function familyNote(): string
    {
        return app(LessonCast::class)->familyNote();
    }

    /**
     * @return array<string, string>
     */
    public function extras(): array
    {
        return app(LessonCast::class)->extras();
    }

    public function regenerateSheet(string $persona): void
    {
        if (! $this->canRegenerate() || ! app(LessonCast::class)->has($persona)) {
            Notification::make()->title('Not allowed')->danger()->send();

            return;
        }

        RegenerateCastSheetJob::dispatch($persona);
        Notification::make()->title('New sheet queued')->body('Takes about 20 seconds; reload the page to see it.')->success()->send();
    }
}
