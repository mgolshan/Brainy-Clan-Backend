<?php

namespace App\Filament\Resources\Lessons;

use App\Filament\Resources\Lessons\Pages\CreateLesson;
use App\Filament\Resources\Lessons\Pages\EditLesson;
use App\Filament\Resources\Lessons\Pages\ListLessons;
use App\Filament\Resources\Lessons\RelationManagers\QuestionsRelationManager;
use App\Filament\Support\ReadOnlyForSupport;
use App\Filament\Support\StaffAccess;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Lessons\Actions\ApproveLessonQuestions;
use App\Modules\Lessons\Actions\ChangeLessonStatus;
use App\Modules\Lessons\Actions\PublishLessonWithQuestions;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Models\LessonScene;
use App\Modules\Lessons\Support\MediaUrl;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Watch & Learn lessons (docs/API.md "Lessons"): title and summary (en + fr), scenes (picture,
 * caption, alt text, picture prompt, motion, narration per locale) and questions (relation manager).
 * Media is uploaded to the `media` disk and always shown from the CDN. Publishing goes through
 * ChangeLessonStatus (the publishing rule). Generator actions plug in via LessonGenerationActions.
 */
class LessonResource extends Resource
{
    use ReadOnlyForSupport;

    protected static ?string $model = Lesson::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFilm;

    protected static string|UnitEnum|null $navigationGroup = 'Lessons';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'slug';

    public const string PUBLISH_WITH_QUESTIONS_LABEL = 'Publish lesson and questions';

    public const array MOTION_LABELS = [
        'zoom_in' => 'Zoom in',
        'zoom_out' => 'Zoom out',
        'pan_left' => 'Pan left',
        'pan_right' => 'Pan right',
        'still' => 'Still',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Hidden::make('uuid')->default(fn (): string => (string) Str::uuid()),
            Section::make('Lesson')->columns(4)->schema([
                Select::make('lesson_category_id')->label('Category')
                    ->options(fn (): array => LessonCategory::query()->ordered()->get()
                        ->mapWithKeys(fn (LessonCategory $category): array => [$category->id => $category->localizedName()])->all())
                    ->required()->columnSpan(2),
                TextInput::make('slug')->required()->maxLength(96)->unique(ignoreRecord: true)->alphaDash()->columnSpan(2),
                TextInput::make('title.en')->label('Title (English)')->required()->maxLength(120)->columnSpan(2)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn ($state, callable $set, ?Lesson $record) => $record === null ? $set('slug', Str::slug((string) $state)) : null),
                TextInput::make('title.fr')->label('Title (French)')->required()->maxLength(120)->columnSpan(2),
                Textarea::make('summary.en')->label('Summary (English)')->rows(2)->maxLength(255)->columnSpan(2),
                Textarea::make('summary.fr')->label('Summary (French)')->rows(2)->maxLength(255)->columnSpan(2),
                TextInput::make('sort')->numeric()->integer()->minValue(0)->default(0),
                TextInput::make('min_age')->numeric()->integer()->minValue(0)->maxValue(120),
                TextInput::make('max_age')->numeric()->integer()->minValue(0)->maxValue(120),
                Select::make('status')
                    ->options(fn (string $operation): array => $operation === 'create'
                        ? [Lesson::STATUS_DRAFT => 'draft', Lesson::STATUS_REVIEW => 'review']
                        : array_combine(Lesson::STATUSES, Lesson::STATUSES))
                    ->default(Lesson::STATUS_DRAFT)->required()
                    ->helperText(fn (): string => 'Publishing needs a picture and an English and French caption on every scene, a published question in each language, and '.config('lessons.min_seconds').'–'.config('lessons.max_seconds').' seconds per language.'),
                LessonMediaUpload::image('thumbnail_path', 'thumb', 'uuid')->label('Thumbnail (optional)')->columnSpan(2)
                    ->helperText('Leave empty to use the first scene\'s picture.'),
                TextInput::make('source')->disabled()->dehydrated(false)->placeholder('manual'),
            ]),
            Section::make('Scenes')->description('Played in order: the picture with a slow pan or zoom, the caption and the narration.')->schema([
                Repeater::make('scenes')->hiddenLabel()
                    ->relationship('scenes')
                    ->orderColumn('position')
                    ->collapsible()
                    ->defaultItems(0)
                    ->addActionLabel('Add scene')
                    ->itemLabel(fn (array $state): string => 'Scene: '.Str::limit((string) ($state['caption']['en'] ?? 'new'), 60))
                    ->extraItemActions(LessonGenerationActions::sceneActions())
                    ->schema([
                        Grid::make(2)->schema([
                            LessonMediaUpload::image('image_path', 'scene', '../../uuid')->label('Picture'),
                            Grid::make(1)->schema([
                                Textarea::make('caption.en')->label('Caption (English)')->rows(3)->maxLength(500),
                                Textarea::make('caption.fr')->label('Caption (French)')->rows(3)->maxLength(500),
                            ]),
                            TextInput::make('image_alt.en')->label('Alt text (English)')->maxLength(200),
                            TextInput::make('image_alt.fr')->label('Alt text (French)')->maxLength(200),
                            Textarea::make('image_prompt')->label('Picture prompt')->rows(2)->maxLength(2000),
                            Select::make('motion')->options(self::MOTION_LABELS)->default('still')->required(),
                        ]),
                        Grid::make(2)->schema([
                            Html::make(fn (Get $get): HtmlString => self::audioPlayer($get('audio_paths.en'), 'English narration')),
                            Html::make(fn (Get $get): HtmlString => self::audioPlayer($get('audio_paths.fr'), 'French narration')),
                            LessonMediaUpload::audio('audio_paths.en', 'scene-en', '../../uuid', 'audio_durations_ms.en')->label('Upload English narration'),
                            LessonMediaUpload::audio('audio_paths.fr', 'scene-fr', '../../uuid', 'audio_durations_ms.fr')->label('Upload French narration'),
                            TextInput::make('audio_durations_ms.en')->label('English clip length (ms)')->numeric()->integer()->minValue(0),
                            TextInput::make('audio_durations_ms.fr')->label('French clip length (ms)')->numeric()->integer()->minValue(0),
                        ]),
                    ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('category')->withCount(['scenes', 'questions']))
            ->columns([
                TextColumn::make('title.en')->label('Title')->description(fn (Lesson $record): string => (string) ($record->title['fr'] ?? ''))->searchable(query: fn (Builder $query, string $search) => $query->where('slug', 'like', "%{$search}%")->orWhere('title', 'like', "%{$search}%")),
                TextColumn::make('category.slug')->label('Category')->formatStateUsing(fn (Lesson $record): string => $record->category->localizedName())->badge()->color('gray'),
                TextColumn::make('sort')->sortable(),
                TextColumn::make('min_age')->label('Ages')->state(fn (Lesson $record) => ($record->min_age ?? 0).'–'.($record->max_age ?? '∞')),
                TextColumn::make('scenes_count')->label('Scenes'),
                TextColumn::make('questions_count')->label('Questions')->tooltip('All languages and statuses'),
                TextColumn::make('status')->badge()->color(fn (string $state): string => match ($state) {
                    Lesson::STATUS_PUBLISHED => 'success',
                    Lesson::STATUS_REVIEW => 'warning',
                    Lesson::STATUS_ARCHIVED => 'gray',
                    default => 'info',
                }),
                TextColumn::make('source')->badge()->color('gray')->toggleable(),
                TextColumn::make('published_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('lesson_category_id')->label('Category')->relationship('category', 'slug'),
                SelectFilter::make('status')->options(array_combine(Lesson::STATUSES, Lesson::STATUSES)),
                SelectFilter::make('source')->options(array_combine(Lesson::SOURCES, Lesson::SOURCES)),
            ])
            ->recordActions([
                self::previewAction(),
                Action::make('publish')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Lesson $record): bool => $record->status !== Lesson::STATUS_PUBLISHED)
                    ->authorize(fn (): bool => StaffAccess::isAdmin())
                    ->action(fn (Lesson $record) => self::publish($record)),
                self::publishWithQuestionsAction(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('publishWithQuestions')
                        ->label('Publish lessons and questions')
                        ->icon(Heroicon::OutlinedCheckBadge)
                        ->color('success')
                        ->authorize(fn (): bool => StaffAccess::isAdmin())
                        ->requiresConfirmation()
                        ->modalDescription(fn (Collection $records): string => 'Publishes each selected lesson together with its draft questions ('
                            .ContentItem::query()->whereIn('lesson_id', $records->modelKeys())->where('status', ContentItem::STATUS_DRAFT)->count()
                            .' draft question(s) in all). A lesson that cannot be published (e.g. a scene without a picture) is left unchanged, questions included.')
                        ->action(fn (Collection $records) => self::publishManyWithQuestions($records))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * "Preview": the scenes in order (picture from the CDN, captions, narration players).
     */
    public static function previewAction(): Action
    {
        return Action::make('preview')
            ->icon(Heroicon::OutlinedPlayCircle)
            ->color('gray')
            ->modalHeading(fn (Lesson $record): string => 'Preview: '.$record->localizedTitle('en'))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(function (Lesson $record) {
                $record->loadMissing('scenes');

                return view('filament.lessons.preview', [
                    'lesson' => $record,
                    'scenes' => $record->scenes->map(fn (LessonScene $scene): array => [
                        'position' => $scene->position,
                        'image_url' => MediaUrl::for($scene->image_path),
                        'caption_en' => $scene->caption['en'] ?? null,
                        'caption_fr' => $scene->caption['fr'] ?? null,
                        'alt_en' => $scene->image_alt['en'] ?? null,
                        'motion' => $scene->motion,
                        'audio_en' => MediaUrl::for($scene->audio_paths['en'] ?? null),
                        'audio_fr' => MediaUrl::for($scene->audio_paths['fr'] ?? null),
                        'seconds_en' => round($scene->durationMsFor('en') / 1000, 1),
                        'seconds_fr' => round($scene->durationMsFor('fr') / 1000, 1),
                    ])->all(),
                ]);
            });
    }

    /**
     * Publishes through the publishing rule; a refusal becomes a danger notification listing the
     * problems (with a pointer to "Publish lesson and questions" when draft questions are waiting).
     */
    public static function publish(Lesson $lesson): bool
    {
        try {
            app(ChangeLessonStatus::class)->handle($lesson, Lesson::STATUS_PUBLISHED);
        } catch (ValidationException $exception) {
            Notification::make()->title('Not published')->body(implode(' ', $exception->validator->errors()->all()).self::draftQuestionsHint($lesson))->danger()->persistent()->send();

            return false;
        }

        Notification::make()->title('Published')->success()->send();

        return true;
    }

    /**
     * " Tip: ..." when the lesson has draft questions, else "".
     */
    public static function draftQuestionsHint(Lesson $lesson): string
    {
        $drafts = app(ApproveLessonQuestions::class)->draftCount($lesson);

        return $drafts > 0
            ? " Tip: this lesson has {$drafts} draft question(s); use \"".self::PUBLISH_WITH_QUESTIONS_LABEL.'" to publish them and the lesson in one step.'
            : '';
    }

    /**
     * "Publish lesson and questions" (lesson row and edit page): publishes the draft questions and
     * the lesson in one transaction (PublishLessonWithQuestions). Admins only.
     */
    public static function publishWithQuestionsAction(): Action
    {
        return Action::make('publishWithQuestions')
            ->label(self::PUBLISH_WITH_QUESTIONS_LABEL)
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription(fn (Lesson $record): string => 'Publishes '.app(ApproveLessonQuestions::class)->draftCount($record)
                .' draft question(s) (English and French) and then the lesson. If the lesson cannot be published (e.g. a scene without a picture), nothing changes, questions included.')
            ->visible(fn (Lesson $record): bool => $record->status !== Lesson::STATUS_PUBLISHED)
            ->authorize(fn (): bool => StaffAccess::isAdmin())
            ->action(fn (Lesson $record) => self::publishWithQuestions($record));
    }

    public static function publishWithQuestions(Lesson $lesson): bool
    {
        try {
            $count = app(PublishLessonWithQuestions::class)->handle($lesson, StaffAccess::user()?->id);
        } catch (ValidationException $exception) {
            Notification::make()->title('Not published')->body(implode(' ', $exception->validator->errors()->all()).' Nothing was changed.')->danger()->persistent()->send();

            return false;
        }

        Notification::make()->title('Published')->body("The lesson and {$count} question(s) are published.")->success()->send();

        return true;
    }

    /**
     * @param  Collection<int, covariant Model>  $records
     */
    public static function publishManyWithQuestions(Collection $records): void
    {
        $publish = app(PublishLessonWithQuestions::class);
        $reviewer = StaffAccess::user()?->id;
        $published = 0;
        $questions = 0;
        $failed = [];

        foreach ($records as $lesson) {
            if (! $lesson instanceof Lesson || $lesson->status === Lesson::STATUS_PUBLISHED) {
                continue;
            }

            try {
                $questions += $publish->handle($lesson, $reviewer);
                $published++;
            } catch (ValidationException $exception) {
                $failed[] = $lesson->slug.': '.implode(' ', $exception->validator->errors()->all());
            }
        }

        $notification = Notification::make()->title("{$published} lesson(s) and {$questions} question(s) published");

        if ($failed === []) {
            $notification->success()->send();

            return;
        }

        $notification->body(count($failed).' not published (left unchanged): '.implode(' | ', $failed))->warning()->persistent()->send();
    }

    public static function audioPlayer(mixed $path, string $label): HtmlString
    {
        if (is_array($path)) {
            // A file field's raw state is a list keyed by upload id; a fresh upload is not stored yet.
            $path = collect($path)->first(fn (mixed $file): bool => is_string($file));
        }

        $url = is_string($path) ? MediaUrl::for($path) : null;

        if ($url === null) {
            return new HtmlString('<div class="text-sm text-gray-500">'.e($label).': none yet</div>');
        }

        return new HtmlString('<div class="text-sm"><div class="mb-1 font-medium">'.e($label).'</div><audio controls preload="none" src="'.e($url).'" style="width:100%"></audio></div>');
    }

    public static function getRelations(): array
    {
        return [
            QuestionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLessons::route('/'),
            'create' => CreateLesson::route('/create'),
            'edit' => EditLesson::route('/{record}/edit'),
        ];
    }
}
