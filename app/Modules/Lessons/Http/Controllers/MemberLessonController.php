<?php

namespace App\Modules\Lessons\Http\Controllers;

use App\Modules\Core\Docs\ApiErrors;
use App\Modules\Core\Http\CurrentMember;
use App\Modules\Core\Support\Iso;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Lessons\Actions\ListMemberLessons;
use App\Modules\Lessons\Http\Resources\LessonResource;
use App\Modules\Lessons\Support\LessonEntry;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Lessons')]
class MemberLessonController
{
    use CurrentMember;

    /**
     * A member's completed lessons.
     *
     * Family admins, or the member themself. Most recent first, up to 50.
     *
     * @response array{data: list<array{lesson: LessonResource, completed_at: string, best_score: int, question_count: int}>}
     */
    #[ApiErrors('forbidden')]
    public function index(Request $request, int $member, ListMemberLessons $list): JsonResponse
    {
        $viewer = $this->currentMember($request);

        /** @var FamilyMember $target */
        $target = $viewer->family->members()->with(['user', 'family'])->findOrFail($member);

        return new JsonResponse(['data' => array_map(fn (LessonEntry $entry): array => [
            'lesson' => LessonResource::present($entry),
            'completed_at' => Iso::format($entry->completedAt),
            'best_score' => $entry->bestScore,
            'question_count' => $entry->questionCount,
        ], $list->handle($viewer, $target))]);
    }
}
