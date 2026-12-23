<?php

namespace App\Modules\Lessons\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Lessons\Support\LessonCatalog;
use App\Modules\Lessons\Support\LessonEntry;

/**
 * A member's completed lessons for the family view (docs/API.md `GET /family/members/{member}/lessons`):
 * family admins, or the member themself. Most recent completion first, up to
 * `lessons.family_view_limit` (50). Lessons as the member sees them (age, plan locks), strings in
 * the viewer's language; a completed lesson that is no longer visible to the member (unpublished,
 * age range changed) is left out.
 */
class ListMemberLessons
{
    public function __construct(private readonly LessonCatalog $catalog) {}

    /**
     * @return list<LessonEntry>
     */
    public function handle(FamilyMember $viewer, FamilyMember $member): array
    {
        if (! $viewer->isAdmin() && $viewer->id !== $member->id) {
            throw ApiException::forbidden('Only family admins can see another member\'s videos.');
        }

        $viewer->loadMissing('user');
        $view = $this->catalog->for($member, (string) ($viewer->user->locale ?: 'en'));

        $completed = array_values(array_filter($view->lessons, fn (LessonEntry $entry): bool => $entry->completed()));
        usort($completed, fn (LessonEntry $a, LessonEntry $b): int => [$b->completedAt, $b->lesson->id] <=> [$a->completedAt, $a->lesson->id]);

        return array_slice($completed, 0, max(1, (int) config('lessons.family_view_limit', 50)));
    }
}
