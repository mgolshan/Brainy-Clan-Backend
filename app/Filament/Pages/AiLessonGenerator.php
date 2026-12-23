<?php

namespace App\Filament\Pages;

use App\Filament\Support\StaffAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Lessons\Generation\Jobs\GenerateLessonJob;
use App\Modules\Lessons\Generation\LessonBrief;
use App\Modules\Lessons\Generation\LessonGenerator;
use App\Modules\Lessons\Generation\QueueLessonGeneration;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * AI lesson generator: an admin writes a brief (category, ages, topic with the key facts) and
 * queues it; Claude writes the script and questions (en + fr-CA), Gemini draws the pictures and
 * reads the narration, on Horizon (`ai` queue). The lesson lands in `review` (never published).
 * The table shows every AI lesson with its generation progress; "Resume" continues a failed or
 * incomplete one (only the missing parts are generated).
 *
 * @property-read Schema $form
 */
class AiLessonGenerator extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.ai-lesson-generator';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFilm;

    protected static string|UnitEnum|null $navigationGroup = 'Lessons';

    protected static ?int $navigationSort = 20;

    protected static ?string $title = 'AI lesson generator';

    protected static ?string $slug = 'ai-lesson-generator';

    /** Costs money: admins only. */
    public static function canAccess(): bool
    {
        return StaffAccess::isAdmin();
    }

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(['min_age' => 5, 'max_age' => 12]);
    }

    public function isConfigured(): bool
    {
        return QueueLessonGeneration::isConfigured();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(4)
            ->disabled(fn () => ! $this->isConfigured())
            ->components([
                Select::make('category')->label('Category')
                    ->options(fn () => LessonCategory::query()->ordered()->get(['id', 'slug', 'name'])->mapWithKeys(fn (LessonCategory $c) => [$c->slug => $c->localizedName('en')])->all())
                    ->required()->columnSpan(2),
                TextInput::make('min_age')->label('Min age')->numeric()->minValue(0)->maxValue(120),
                TextInput::make('max_age')->label('Max age')->numeric()->minValue(0)->maxValue(120)->placeholder('no limit'),
                TextInput::make('slug')->label('Slug (optional)')->maxLength(96)->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')
                    ->helperText('Lower-case words with dashes, e.g. "how-bees-make-honey". Empty: made from the topic. An existing draft/review lesson with this slug is regenerated in place.')
                    ->columnSpan(2),
                TextInput::make('sort')->label('Order in category')->numeric()->minValue(0),
                Textarea::make('topic')->label('Topic and key facts (English)')->rows(5)->minLength(20)->maxLength(4000)->required()->columnSpanFull()
                    ->placeholder('e.g. Why we brush our teeth: plaque germs feed on sugar and make acid that causes cavities; brush twice a day for two minutes with a pea-sized amount of fluoride toothpaste; ...'),
            ])
            ->statePath('data');
    }

    public function generate(): void
    {
        $data = $this->form->getState();
        $user = Auth::user();

        try {
            $lesson = app(QueueLessonGeneration::class)->handle(LessonBrief::fromArray($data), creator: $user instanceof User ? $user : null);
        } catch (ValidationException $e) {
            Notification::make()->title('Lesson not started')->body(implode(' ', $e->validator->errors()->all()))->danger()->send();

            return;
        }

        Notification::make()
            ->title("Lesson \"{$lesson->slug}\" queued")
            ->body('It runs in the background (about 3-6 minutes). It appears as "review" in the table below when it is ready.')
            ->success()
            ->send();

        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Lesson::query()->where('source', Lesson::SOURCE_AI)->with('category')->withCount('scenes'))
            ->defaultSort('id', 'desc')
            ->poll('10s')
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('slug')->searchable()->description(fn (Lesson $record) => $record->localizedTitle('en')),
                TextColumn::make('category.slug')->label('Category'),
                TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                    Lesson::STATUS_PUBLISHED => 'success',
                    Lesson::STATUS_REVIEW => 'warning',
                    default => 'gray',
                }),
                TextColumn::make('generation')->label('Generation')->badge()
                    ->state(fn (Lesson $record) => trim(($record->generation_meta['state'] ?? '-').' '.($record->generation_meta['step'] ?? '')))
                    ->color(fn (Lesson $record) => match ($record->generation_meta['state'] ?? null) {
                        LessonGenerator::STATE_READY => 'success',
                        LessonGenerator::STATE_FAILED => 'danger',
                        LessonGenerator::STATE_RUNNING, LessonGenerator::STATE_QUEUED => 'info',
                        default => 'gray',
                    })
                    ->tooltip(fn (Lesson $record) => $record->generation_meta['error'] ?? null),
                TextColumn::make('error')->label('Problem')->wrap()->limit(160)->placeholder('—')
                    ->state(fn (Lesson $record) => $record->generation_meta['error'] ?? null),
                TextColumn::make('scenes_count')->label('Scenes'),
                TextColumn::make('durations')->label('Length en / fr')
                    ->state(fn (Lesson $record) => isset($record->generation_meta['durations_seconds'])
                        ? round((float) $record->generation_meta['durations_seconds']['en']).' s / '.round((float) $record->generation_meta['durations_seconds']['fr']).' s'
                        : '—'),
                TextColumn::make('usage')->label('Calls (script / pictures / clips)')->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (Lesson $record) => ($record->generation_meta['usage']['script_calls'] ?? 0).' / '.($record->generation_meta['usage']['image_calls'] ?? 0).' / '.($record->generation_meta['usage']['tts_calls'] ?? 0)),
                TextColumn::make('updated_at')->dateTime()->sortable(),
            ])
            ->recordActions([
                Action::make('resume')
                    ->label('Resume')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Generates only what is still missing (new model calls for those parts).')
                    ->visible(fn (Lesson $record) => $this->isConfigured()
                        && in_array($record->status, [Lesson::STATUS_DRAFT, Lesson::STATUS_REVIEW], true)
                        && in_array($record->generation_meta['state'] ?? null, [LessonGenerator::STATE_FAILED, LessonGenerator::STATE_INCOMPLETE], true))
                    ->action(function (Lesson $record): void {
                        app(LessonGenerator::class)->meta($record, ['state' => LessonGenerator::STATE_QUEUED, 'error' => null, 'attempts' => [], 'queued_at' => now()->toIso8601String()]);
                        GenerateLessonJob::dispatch($record->id);
                        Notification::make()->title("Lesson \"{$record->slug}\" queued again")->success()->send();
                    }),
            ]);
    }
}
