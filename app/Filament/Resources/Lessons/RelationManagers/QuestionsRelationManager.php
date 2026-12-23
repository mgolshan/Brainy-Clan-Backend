<?php

namespace App\Filament\Resources\Lessons\RelationManagers;

use App\Filament\Resources\ContentItems\ContentItemResource;
use App\Filament\Support\StaffAccess;
use App\Modules\Content\Actions\SaveContentItem;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Support\LessonQuestions;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A lesson's questions (docs/API.md "Lessons"): ordinary multiple-choice content items with
 * `lesson_id`, one row per language. The English and French versions of one question share its
 * `lesson_position` (and a translation group). Saved through SaveContentItem (payload checks);
 * the content category comes from the lesson category.
 */
class QuestionsRelationManager extends RelationManager
{
    protected static string $relationship = 'questions';

    protected static ?string $title = 'Questions';

    public function isReadOnly(): bool
    {
        return ! StaffAccess::isAdmin();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(4)->components([
            TextInput::make('lesson_position')->label('Question #')->numeric()->integer()->minValue(1)->maxValue(50)->required()
                ->default(fn (): int => ((int) ContentItem::query()->where('lesson_id', $this->getOwnerRecord()->getKey())->max('lesson_position')) + 1)
                ->helperText('Same number for the English and French version.'),
            Select::make('locale')->options(['en' => 'English', 'fr' => 'French'])->default('en')->required(),
            Select::make('status')->options(array_combine(ContentItem::STATUSES, ContentItem::STATUSES))->default(ContentItem::STATUS_PUBLISHED)->required(),
            TextInput::make('difficulty')->numeric()->integer()->minValue(1)->maxValue(10)->default(2)->required(),
            Textarea::make('payload.question')->label('Question')->required()->maxLength(300)->rows(2)->columnSpanFull(),
            Repeater::make('payload.choices')->label('Choices')->required()->minItems(2)->maxItems(6)
                ->default([['id' => 'a', 'text' => ''], ['id' => 'b', 'text' => ''], ['id' => 'c', 'text' => '']])
                ->columns(6)->columnSpanFull()->live()
                ->schema([
                    TextInput::make('id')->required()->maxLength(4)->alphaDash()->columnSpan(1),
                    TextInput::make('text')->required()->maxLength(160)->columnSpan(5),
                ]),
            Select::make('answer.choice_id')->label('Right answer')->required()->columnSpan(2)
                ->options(fn (Get $get): array => collect((array) $get('payload.choices'))
                    ->filter(fn (mixed $choice): bool => is_array($choice) && filled($choice['id'] ?? null))
                    ->mapWithKeys(fn (array $choice): array => [(string) $choice['id'] => $choice['id'].': '.($choice['text'] ?? '')])
                    ->all()),
            Textarea::make('answer.explanation')->label('Explanation (shown after answering)')->maxLength(400)->rows(2)->columnSpan(2),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->defaultSort('lesson_position')
            ->columns([
                TextColumn::make('lesson_position')->label('#')->sortable(),
                TextColumn::make('locale')->badge()->color('gray'),
                TextColumn::make('question')->label('Question')->state(fn (ContentItem $record): string => ContentItemResource::summary($record))->limit(80)->wrap(),
                TextColumn::make('answer.choice_id')->label('Answer')->badge(),
                TextColumn::make('status')->badge()->color(fn (string $state): string => $state === ContentItem::STATUS_PUBLISHED ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('locale')->options(['en' => 'English', 'fr' => 'French']),
            ])
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn (): bool => StaffAccess::isAdmin())
                    ->using(fn (array $data): Model => $this->saveQuestion($data)),
            ])
            ->recordActions([
                EditAction::make()
                    ->authorize(fn (): bool => StaffAccess::isAdmin())
                    ->using(fn (ContentItem $record, array $data): Model => $this->saveQuestion($data, $record)),
                DeleteAction::make()->authorize(fn (): bool => StaffAccess::isAdmin()),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->orderBy('locale'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveQuestion(array $data, ?ContentItem $item = null): ContentItem
    {
        /** @var Lesson $lesson */
        $lesson = $this->getOwnerRecord();
        $lesson->loadMissing('category');
        $position = (int) $data['lesson_position'];
        $payload = (array) ($data['payload'] ?? []);
        $payload['choices'] = array_values((array) ($payload['choices'] ?? []));
        $payload['image_url'] ??= null;
        $answer = (array) ($data['answer'] ?? []);
        $answer['explanation'] = filled($answer['explanation'] ?? null) ? (string) $answer['explanation'] : null;

        return app(SaveContentItem::class)->handle([
            'lesson_id' => $lesson->id,
            'lesson_position' => $position,
            'category_id' => $item !== null ? $item->category_id : $lesson->category->content_category_id,
            'type_key' => LessonQuestions::TYPE,
            'locale' => (string) $data['locale'],
            'translation_group' => "lesson:{$lesson->uuid}:{$position}",
            'cross_locale' => true,
            'difficulty' => (int) $data['difficulty'],
            'min_age' => $lesson->min_age,
            'max_age' => $lesson->max_age,
            'payload' => $payload,
            'answer' => $answer,
            'status' => (string) $data['status'],
            'source' => $item !== null ? $item->source : 'manual',
        ], $item);
    }
}
