<?php

namespace App\Filament\Resources\LessonCategories;

use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\LessonCategories\Pages\CreateLessonCategory;
use App\Filament\Resources\LessonCategories\Pages\EditLessonCategory;
use App\Filament\Resources\LessonCategories\Pages\ListLessonCategories;
use App\Filament\Support\ReadOnlyForSupport;
use App\Filament\Support\StaffAccess;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Watch & Learn categories (docs/API.md "Lessons"): per-locale names, an icon, an age range, an
 * active flag and the content category their questions and points are filed under. Drag rows to
 * reorder: the first `lessons.max_categories` (free plan: 2) listed categories are open.
 */
class LessonCategoryResource extends Resource
{
    use ReadOnlyForSupport;

    protected static ?string $model = LessonCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Lessons';

    protected static ?string $navigationLabel = 'Lesson categories';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'slug';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Category')->columns(2)->schema([
                TextInput::make('name.en')->label('Name (English)')->required()->maxLength(80)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn ($state, callable $set, ?LessonCategory $record) => $record === null ? $set('slug', Str::slug((string) $state)) : null),
                TextInput::make('name.fr')->label('Name (French)')->required()->maxLength(80),
                TextInput::make('slug')->required()->maxLength(64)->unique(ignoreRecord: true)->alphaDash(),
                Select::make('icon')->options(array_combine(LessonCategory::ICONS, LessonCategory::ICONS))->required()->helperText('Key the app maps to an icon'),
                TextInput::make('sort')->numeric()->integer()->minValue(0)->default(0),
                Select::make('content_category_id')->label('Questions filed under')
                    ->options(fn () => CategoryResource::parentOptions())->searchable()->required()
                    ->helperText('The content category of the lesson questions, sessions and points (goals and stats use it).'),
            ]),
            Section::make('Visibility')->columns(3)->schema([
                TextInput::make('min_age')->numeric()->integer()->minValue(0)->maxValue(120),
                TextInput::make('max_age')->numeric()->integer()->minValue(0)->maxValue(120),
                Toggle::make('is_active')->default(true)->helperText('Listed in the app once it has a published lesson.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->reorderable('sort', fn (): bool => StaffAccess::isAdmin())
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount([
                'lessons',
                'lessons as published_lessons_count' => fn (Builder $q) => $q->where('status', Lesson::STATUS_PUBLISHED),
            ]))
            ->columns([
                TextColumn::make('name.en')->label('Name')->description(fn (LessonCategory $record): string => (string) ($record->name['fr'] ?? '')),
                TextColumn::make('slug')->fontFamily('mono')->toggleable(),
                TextColumn::make('icon')->badge(),
                TextColumn::make('min_age')->label('Ages')->state(fn (LessonCategory $record) => ($record->min_age ?? 0).'–'.($record->max_age ?? '∞')),
                TextColumn::make('published_lessons_count')->label('Published'),
                TextColumn::make('lessons_count')->label('Lessons'),
                ToggleColumn::make('is_active')->label('Active')->disabled(fn (): bool => ! StaffAccess::isAdmin()),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLessonCategories::route('/'),
            'create' => CreateLessonCategory::route('/create'),
            'edit' => EditLessonCategory::route('/{record}/edit'),
        ];
    }
}
