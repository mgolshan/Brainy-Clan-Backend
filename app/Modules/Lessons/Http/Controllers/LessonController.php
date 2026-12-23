<?php

namespace App\Modules\Lessons\Http\Controllers;

use App\Modules\Core\Docs\ApiErrors;
use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Core\Http\CurrentMember;
use App\Modules\Lessons\Actions\PickFeaturedLesson;
use App\Modules\Lessons\Actions\StartLesson;
use App\Modules\Lessons\Http\Resources\LessonCategoryResource;
use App\Modules\Lessons\Http\Resources\LessonDetailResource;
use App\Modules\Lessons\Http\Resources\LessonResource;
use App\Modules\Lessons\Support\LessonCatalog;
use App\Modules\Play\Http\Resources\SessionPayload;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Lessons', 'Watch & Learn: short illustrated, narrated lessons followed by a few questions.', 5)]
class LessonController
{
    use CurrentMember;

    /**
     * Lesson categories.
     *
     * Active categories with at least one lesson the member can see (published, age fits), in sort
     * order. `is_locked`: beyond the plan's `lessons.max_categories`; locked lessons are counted.
     */
    public function categories(Request $request, LessonCatalog $catalog): AnonymousResourceCollection
    {
        $view = $catalog->for($this->currentMember($request));

        return LessonCategoryResource::collection(array_values($view->categories));
    }

    /**
     * Lessons of a category.
     *
     * Visible lessons in order; `is_locked` past the plan's limits. 404 for an inactive category or
     * one without a visible lesson.
     */
    public function index(Request $request, int $category, LessonCatalog $catalog): AnonymousResourceCollection
    {
        $view = $catalog->for($this->currentMember($request));
        $entry = $view->category($category) ?? throw ApiException::notFound('This category does not exist.');

        return LessonResource::collection($view->lessonsIn($entry));
    }

    /**
     * Today's video.
     *
     * An unlocked lesson the member hasn't completed, picked per member per UTC day; falls back to
     * any unlocked lesson; `data` is `null` when there is none.
     *
     * @response array{data: LessonResource|null}
     */
    public function featured(Request $request, PickFeaturedLesson $pick): JsonResponse
    {
        $entry = $pick->handle($this->currentMember($request));

        return new JsonResponse(['data' => $entry !== null ? LessonResource::present($entry) : null]);
    }

    /**
     * A lesson with its scenes.
     *
     * Scenes in the member's locale, media as CDN URLs. A locked lesson → 403 `lesson_locked` with
     * `lesson` (no scenes) in the body; not visible → 404.
     */
    #[ApiErrors('lesson_locked')]
    public function show(Request $request, int $lesson, LessonCatalog $catalog): LessonDetailResource
    {
        $entry = $catalog->for($this->currentMember($request))->lesson($lesson)
            ?? throw ApiException::notFound('This video does not exist.');

        if ($entry->isLocked) {
            throw ApiException::lessonLocked(LessonResource::present($entry));
        }

        return new LessonDetailResource($entry);
    }

    /**
     * Start the lesson's questions.
     *
     * A play session with `mode: "lesson"`: the questions in the member's locale, answered with
     * `POST /play/sessions/{session}/answers`. Completes after the last answer (no blunder cap, no
     * second chance). Points only on the first completion; later runs are `practice`.
     */
    #[ApiErrors('lesson_locked')]
    public function start(Request $request, int $lesson, StartLesson $start): JsonResponse
    {
        $session = $start->handle($this->currentMember($request), $lesson);

        return (new SessionPayload($session))->response()->setStatusCode(201);
    }
}
