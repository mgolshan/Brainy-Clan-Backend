<?php

use App\Filament\Resources\Lessons\LessonResource;
use App\Filament\Resources\Lessons\Pages\EditLesson;
use App\Filament\Resources\Lessons\Pages\ListLessons;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Identity\Models\User;
use App\Modules\Lessons\Actions\PublishLessonWithQuestions;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonScene;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * "Publish lesson and questions": the draft questions and the lesson are published in one
 * transaction; when the lesson fails the publishing rule nothing changes.
 */

/**
 * A draft lesson that passes the publishing rule except that its 2 questions per locale are drafts.
 */
function pwqLesson(): Lesson
{
    $lesson = Lesson::factory()->draft()->withQuestions(2)->create();
    ContentItem::query()->where('lesson_id', $lesson->id)->update(['status' => ContentItem::STATUS_DRAFT, 'published_at' => null]);

    for ($position = 1; $position <= 4; $position++) {
        LessonScene::factory()->create([
            'lesson_id' => $lesson->id,
            'position' => $position,
            'audio_durations_ms' => ['en' => 9000, 'fr' => 9500],
        ]);
    }

    return $lesson;
}

function pwqPublishedQuestions(Lesson $lesson): int
{
    return ContentItem::query()->where('lesson_id', $lesson->id)->where('status', ContentItem::STATUS_PUBLISHED)->count();
}

it('publishes the draft questions and the lesson in one step', function () {
    $admin = User::factory()->staff()->create();
    $lesson = pwqLesson();

    $count = app(PublishLessonWithQuestions::class)->handle($lesson, $admin->id);

    expect($count)->toBe(4)
        ->and($lesson->refresh()->status)->toBe(Lesson::STATUS_PUBLISHED)
        ->and($lesson->published_at)->not->toBeNull()
        ->and(pwqPublishedQuestions($lesson))->toBe(4)
        ->and(ContentItem::query()->where('lesson_id', $lesson->id)->where('reviewed_by', $admin->id)->whereNotNull('published_at')->count())->toBe(4);
});

it('changes nothing, questions included, when the lesson cannot be published', function () {
    $lesson = pwqLesson();
    LessonScene::query()->where('lesson_id', $lesson->id)->where('position', 2)->update(['image_path' => null]);

    expect(fn () => app(PublishLessonWithQuestions::class)->handle($lesson))
        ->toThrow(ValidationException::class, 'Scene 2 has no picture.');

    expect($lesson->refresh()->status)->toBe(Lesson::STATUS_DRAFT)
        ->and($lesson->published_at)->toBeNull()
        ->and(pwqPublishedQuestions($lesson))->toBe(0);
});

it('offers the action on the list and the edit page, shows the draft count and rolls back on failure', function () {
    $this->actingAs(User::factory()->staff()->create());
    $broken = pwqLesson();
    LessonScene::query()->where('lesson_id', $broken->id)->where('position', 1)->update(['image_path' => null]);

    Livewire::test(ListLessons::class)
        ->mountTableAction('publishWithQuestions', $broken)
        ->assertMountedActionModalSee('Publishes 4 draft question(s)')
        ->callMountedTableAction()
        ->assertNotified('Not published');

    expect($broken->refresh()->status)->toBe(Lesson::STATUS_DRAFT)->and(pwqPublishedQuestions($broken))->toBe(0);

    $lesson = pwqLesson();

    Livewire::test(EditLesson::class, ['record' => $lesson->getRouteKey()])
        ->callAction('publishWithQuestions')
        ->assertNotified('Published');

    expect($lesson->refresh()->status)->toBe(Lesson::STATUS_PUBLISHED)->and(pwqPublishedQuestions($lesson))->toBe(4);
});

it('points the plain Publish button to the new action when questions are drafts', function () {
    $this->actingAs(User::factory()->staff()->create());
    $lesson = pwqLesson();

    Livewire::test(ListLessons::class)
        ->callTableAction('publish', $lesson)
        ->assertNotified('Not published');

    expect($lesson->refresh()->status)->toBe(Lesson::STATUS_DRAFT)
        ->and(LessonResource::draftQuestionsHint($lesson))->toContain('4 draft question(s)')->toContain('"Publish lesson and questions"');

    Livewire::test(EditLesson::class, ['record' => $lesson->getRouteKey()])
        ->fillForm(['status' => Lesson::STATUS_PUBLISHED])
        ->call('save')
        ->assertHasErrors(['data.status'])
        ->assertSee('Publish lesson and questions');

    ContentItem::query()->where('lesson_id', $lesson->id)->update(['status' => ContentItem::STATUS_PUBLISHED]);
    expect(LessonResource::draftQuestionsHint($lesson))->toBe('');
});

it('publishes several lessons with the bulk action and leaves failing ones unchanged', function () {
    $this->actingAs(User::factory()->staff()->create());
    $first = pwqLesson();
    $second = pwqLesson();
    $broken = pwqLesson();
    LessonScene::query()->where('lesson_id', $broken->id)->where('position', 3)->update(['image_path' => null]);

    Livewire::test(ListLessons::class)
        ->callTableBulkAction('publishWithQuestions', [$first, $second, $broken])
        ->assertNotified('2 lesson(s) and 8 question(s) published');

    expect($first->refresh()->status)->toBe(Lesson::STATUS_PUBLISHED)
        ->and($second->refresh()->status)->toBe(Lesson::STATUS_PUBLISHED)
        ->and(pwqPublishedQuestions($first))->toBe(4)
        ->and($broken->refresh()->status)->toBe(Lesson::STATUS_DRAFT)
        ->and(pwqPublishedQuestions($broken))->toBe(0);
});

it('is for admins only', function () {
    $this->actingAs(User::factory()->support()->create());
    $lesson = pwqLesson();

    Livewire::test(ListLessons::class)->assertOk()->assertTableBulkActionHidden('publishWithQuestions');
    Livewire::test(ListLessons::class)->assertOk()->assertTableActionHidden('publishWithQuestions', $lesson);

    // Support staff cannot open the edit page, and the action refuses them anyway.
    $this->get(LessonResource::getUrl('edit', ['record' => $lesson]))->assertForbidden();
    expect(LessonResource::publishWithQuestionsAction()->record($lesson)->isAuthorized())->toBeFalse();

    expect($lesson->refresh()->status)->toBe(Lesson::STATUS_DRAFT)->and(pwqPublishedQuestions($lesson))->toBe(0);
});
