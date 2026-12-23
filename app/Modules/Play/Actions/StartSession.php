<?php

namespace App\Modules\Play\Actions;

use App\Modules\Content\Actions\ResolveCategoryAccess;
use App\Modules\Content\Models\Category;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Content\Support\CategoryTree;
use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Identity\Models\OnboardingProgress;
use App\Modules\Play\Models\PlaySession;
use App\Modules\Policy\PolicyResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Starts a session in a category: target and blunder cap from the policy, and an initial batch
 * of target + cap items without answers. Abandons the member's previous unfinished sessions.
 *
 * warmup() starts the FTUE warm-up game instead (docs/API.md "Warm-up game"): a few easy
 * multiple-choice items in a server-picked category, only while the member's first game is not
 * done; it completes after its last answer.
 */
class StartSession
{
    public function __construct(
        private readonly ResolveCategoryAccess $access,
        private readonly PolicyResolver $policy,
        private readonly AddSessionItems $addItems,
        private readonly AbandonSession $abandon,
        private readonly PickContentItems $pick,
        private readonly CategoryTree $tree,
    ) {}

    public function handle(FamilyMember $member, int $categoryId): PlaySession
    {
        if (! $this->access->canPlay($member, $categoryId)) {
            throw ApiException::categoryNotAllowed();
        }

        $rules = $this->policy->playRules($member);

        return DB::transaction(function () use ($member, $categoryId, $rules): PlaySession {
            $session = $this->create($member, $categoryId, PlaySession::MODE_NORMAL, $rules['target_points'], $rules['blunder_cap']);

            $added = $this->addItems->handle($session, $rules['target_points'] + $rules['blunder_cap'], isNew: true);

            if ($added->isEmpty()) {
                throw ApiException::validation('category_id', 'There is no playable content in this category yet.');
            }

            return $session;
        });
    }

    /**
     * The warm-up game: exactly `play.warmup_items` easy items, target = blunder cap = that count.
     */
    public function warmup(FamilyMember $member): PlaySession
    {
        if ($this->firstGameDone($member)) {
            throw ApiException::warmupUnavailable();
        }

        $rules = $this->policy->warmupRules($member);
        [$categoryId, $items] = $this->warmupContent($member, $rules);

        return DB::transaction(function () use ($member, $categoryId, $items, $rules): PlaySession {
            $session = $this->create($member, $categoryId, PlaySession::MODE_WARMUP, $rules['items'], $rules['items']);
            $this->addItems->addContent($session, $items);

            return $session;
        });
    }

    /**
     * Same rule as the derived onboarding step `first_game`: stored for the user, or the member
     * has a completed or failed session.
     */
    private function firstGameDone(FamilyMember $member): bool
    {
        $stored = OnboardingProgress::query()->where('user_id', $member->user_id)->value('steps');

        if (is_array($stored) && isset($stored['first_game'])) {
            return true;
        }

        return PlaySession::query()
            ->where('member_id', $member->id)
            ->whereIn('status', [PlaySession::STATUS_COMPLETED, PlaySession::STATUS_FAILED])
            ->exists();
    }

    /**
     * The first configured category the member may play (age, tier lock) that has enough easy
     * items for them. At most one query per configured slug.
     *
     * @param  array{items: int, max_difficulty: int, category_slugs: list<string>}  $rules
     * @return array{0: int, 1: Collection<int, ContentItem>}
     */
    private function warmupContent(FamilyMember $member, array $rules): array
    {
        $bySlug = $this->tree->all()->keyBy(fn (Category $category) => $category->slug);

        foreach ($rules['category_slugs'] as $slug) {
            $category = $bySlug->get($slug);

            if ($category === null || ! $category->is_active || ! $this->access->canPlay($member, $category->id)) {
                continue;
            }

            $items = $this->pick->warmup($member, $category->id, $rules['items'], $rules['max_difficulty']);

            if ($items->count() >= $rules['items']) {
                return [$category->id, $items];
            }
        }

        throw ApiException::warmupUnavailable('There is no warm-up game for you yet. Pick a category to play.');
    }

    /**
     * One game at a time: a new game abandons the member's older unfinished ones. Family-round and
     * lesson sessions are left alone (they end with their round / lesson).
     */
    private function create(FamilyMember $member, int $categoryId, string $mode, int $target, int $blunderCap): PlaySession
    {
        $unfinished = PlaySession::query()
            ->where('member_id', $member->id)
            ->games()
            ->whereIn('status', PlaySession::UNFINISHED_STATUSES)
            ->get();

        foreach ($unfinished as $previous) {
            $this->abandon->handle($previous);
        }

        $session = PlaySession::query()->create([
            'family_id' => $member->family_id,
            'member_id' => $member->id,
            'category_id' => $categoryId,
            'mode' => $mode,
            'target_points' => $target,
            'blunder_cap' => $blunderCap,
            'mistakes' => 0,
            'points' => 0,
            'second_chances_used' => 0,
            'redemption_failed' => false,
            'status' => PlaySession::STATUS_ACTIVE,
            'started_at' => now(),
        ]);
        $session->setRelation('member', $member);

        return $session;
    }
}
