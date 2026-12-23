<?php

namespace App\Modules\Lessons\Actions;

use App\Modules\Family\Models\FamilyMember;
use App\Modules\Lessons\Support\LessonCatalog;
use App\Modules\Lessons\Support\LessonEntry;
use Carbon\CarbonImmutable;

/**
 * "Today's video" for Home (docs/API.md `GET /lessons/featured`): an unlocked lesson the member has
 * not completed, else any unlocked lesson; null when there is none. Deterministic per member per
 * UTC day: the candidate with the smallest hash of (salt, member, UTC date, lesson id), so it stays
 * the same all day and changes the next day (or once it is completed).
 */
class PickFeaturedLesson
{
    public function __construct(private readonly LessonCatalog $catalog) {}

    public function handle(FamilyMember $member, ?CarbonImmutable $now = null): ?LessonEntry
    {
        $unlocked = $this->catalog->for($member)->unlocked();

        if ($unlocked === []) {
            return null;
        }

        $fresh = array_values(array_filter($unlocked, fn (LessonEntry $entry): bool => ! $entry->completed()));
        $day = ($now ?? CarbonImmutable::now())->utc()->toDateString();

        return self::pick($fresh !== [] ? $fresh : $unlocked, $member->id, $day);
    }

    /**
     * @param  non-empty-list<LessonEntry>  $candidates
     */
    public static function pick(array $candidates, int $memberId, string $day): LessonEntry
    {
        $salt = (string) config('lessons.featured.salt', 'lessons-featured');
        $best = null;
        $bestHash = null;

        foreach ($candidates as $entry) {
            $hash = hash('sha256', "{$salt}|{$memberId}|{$day}|{$entry->lesson->id}");

            if ($bestHash === null || strcmp($hash, $bestHash) < 0) {
                $best = $entry;
                $bestHash = $hash;
            }
        }

        return $best ?? $candidates[0];
    }
}
