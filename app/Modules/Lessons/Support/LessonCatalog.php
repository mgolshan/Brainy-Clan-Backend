<?php

namespace App\Modules\Lessons\Support;

use App\Modules\Content\Models\ContentItem;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Play\Models\PlaySession;
use App\Modules\Policy\PolicyResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What one member sees of Watch & Learn (docs/API.md "Lessons"): the visible categories and lessons,
 * their locks (tier `lessons.*` limits), question counts in the member's locale and the member's
 * completions. A fixed number of queries whatever the catalog size: categories, lessons, their
 * scenes, question counts and the member's completed runs.
 *
 * Visible: category active and its age range fits; lesson `published` and its age range fits.
 * A category is listed when it has at least one visible lesson; the first
 * `lessons.max_categories` listed categories (sort order) are open, and inside an open category
 * the first `lessons.max_lessons_per_category` visible lessons.
 */
class LessonCatalog
{
    public function __construct(private readonly PolicyResolver $policy) {}

    /**
     * @param  FamilyMember  $member  whose age, plan and completions decide (needs `user` and `family`)
     * @param  string|null  $locale  language of the strings (default: the member's)
     */
    public function for(FamilyMember $member, ?string $locale = null): LessonCatalogView
    {
        $member->loadMissing('user', 'family');
        $age = $this->policy->memberAge($member);
        $locale ??= (string) ($member->user->locale ?: 'en');
        $limits = $this->policy->lessonLimitsFor($member->family->tier);

        $categories = LessonCategory::query()->active()->ordered()->get()
            ->filter(fn (LessonCategory $category): bool => $category->allowsAge($age))
            ->values();

        /** @var Collection<int, Lesson> $lessons */
        $lessons = $categories->isEmpty() ? new Collection : Lesson::query()
            ->with('scenes')
            ->whereIn('lesson_category_id', $categories->modelKeys())
            ->published()
            ->forAge($age)
            ->ordered()
            ->get();

        $questionCounts = $this->questionCounts($lessons->modelKeys(), $locale);
        $completions = $this->completions($member);

        $byCategory = $lessons->groupBy('lesson_category_id');
        $categoryEntries = [];
        $lessonEntries = [];
        $openIndex = 0;

        foreach ($categories as $category) {
            /** @var Collection<int, Lesson>|null $inCategory */
            $inCategory = $byCategory->get($category->id);

            if ($inCategory === null || $inCategory->isEmpty()) {
                continue;
            }

            $categoryLocked = $limits['max_categories'] !== null && $openIndex >= $limits['max_categories'];
            $openIndex++;
            $completedCount = 0;
            $ids = [];

            foreach ($inCategory->values() as $index => $lesson) {
                $completion = $completions[$lesson->id] ?? null;
                $locked = $categoryLocked || ($limits['max_lessons_per_category'] !== null && $index >= $limits['max_lessons_per_category']);
                $lesson->setRelation('category', $category);

                $lessonEntries[$lesson->id] = new LessonEntry(
                    lesson: $lesson,
                    locale: $locale,
                    isLocked: $locked,
                    questionCount: $questionCounts[$lesson->id] ?? 0,
                    completedAt: $completion['completed_at'] ?? null,
                    bestScore: $completion['best_score'] ?? null,
                );
                $ids[] = $lesson->id;

                if ($completion !== null) {
                    $completedCount++;
                }
            }

            $categoryEntries[$category->id] = new LessonCategoryEntry($category, $locale, $categoryLocked, $ids, $completedCount);
        }

        return new LessonCatalogView($member, $locale, $categoryEntries, $lessonEntries);
    }

    /**
     * Questions a member of this locale gets per lesson: one per `lesson_position` that has a
     * published multiple-choice item in the locale or, without one, in English.
     *
     * @param  list<int>  $lessonIds
     * @return array<int, int> lesson id => count
     */
    private function questionCounts(array $lessonIds, string $locale): array
    {
        if ($lessonIds === []) {
            return [];
        }

        return ContentItem::query()
            ->toBase()
            ->whereIn('lesson_id', $lessonIds)
            ->where('status', ContentItem::STATUS_PUBLISHED)
            ->where('type_key', LessonQuestions::TYPE)
            ->whereIn('locale', array_values(array_unique([$locale, 'en'])))
            ->groupBy('lesson_id')
            ->selectRaw('lesson_id, COUNT(DISTINCT lesson_position) as total')
            ->pluck('total', 'lesson_id')
            ->mapWithKeys(fn ($total, $lessonId): array => [(int) $lessonId => (int) $total])
            ->all();
    }

    /**
     * The member's completed lesson runs, per lesson: the latest completion and the most correct
     * answers in one run.
     *
     * @return array<int, array{completed_at: CarbonImmutable, best_score: int}>
     */
    public function completions(FamilyMember $member): array
    {
        $rows = PlaySession::query()
            ->toBase()
            ->where('member_id', $member->id)
            ->where('mode', PlaySession::MODE_LESSON)
            ->where('status', PlaySession::STATUS_COMPLETED)
            ->whereNotNull('lesson_id')
            ->select(['id', 'lesson_id', 'completed_at'])
            ->selectSub(fn ($q) => $q->from('session_items')
                ->selectRaw('COUNT(*)')
                ->whereColumn('session_items.play_session_id', 'play_sessions.id')
                ->where('session_items.is_correct', true), 'correct')
            ->get();

        $completions = [];

        foreach ($rows as $row) {
            $lessonId = (int) $row->lesson_id;
            $at = CarbonImmutable::parse((string) $row->completed_at, 'UTC');
            $correct = (int) $row->correct;
            $current = $completions[$lessonId] ?? null;

            $completions[$lessonId] = [
                'completed_at' => $current === null || $at->greaterThan($current['completed_at']) ? $at : $current['completed_at'],
                'best_score' => max($correct, $current['best_score'] ?? 0),
            ];
        }

        return $completions;
    }

    /**
     * Whether the member completed this lesson before (decides `practice`). One query.
     */
    public static function hasCompleted(FamilyMember $member, int $lessonId): bool
    {
        return DB::table('play_sessions')
            ->where('member_id', $member->id)
            ->where('mode', PlaySession::MODE_LESSON)
            ->where('lesson_id', $lessonId)
            ->where('status', PlaySession::STATUS_COMPLETED)
            ->exists();
    }
}
