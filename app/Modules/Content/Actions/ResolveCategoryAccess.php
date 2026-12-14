<?php

namespace App\Modules\Content\Actions;

use App\Modules\Content\Support\CategoryTree;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Policy\PolicyResolver;

/**
 * Which categories a member may see and play: active, age range contains the member's age
 * (for the node and all its ancestors), and — on tiers with a category limit — the root
 * category is among the first `limits.max_categories` visible top-level categories.
 */
class ResolveCategoryAccess
{
    public function __construct(
        private readonly CategoryTree $tree,
        private readonly PolicyResolver $policy,
    ) {}

    /**
     * Ids of visible top-level categories that are locked for this member's tier.
     *
     * @return list<int>
     */
    public function lockedRootIds(FamilyMember $member): array
    {
        $age = $this->policy->memberAge($member);
        $limit = $this->policy->maxCategories($member->family);

        $visibleRoots = $this->tree->childrenOf(null)
            ->filter(fn ($root) => $this->tree->isVisible($root->id, $age))
            ->values();

        return $visibleRoots->slice($limit)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function isVisible(FamilyMember $member, int $categoryId): bool
    {
        return $this->tree->isVisible($categoryId, $this->policy->memberAge($member));
    }

    /**
     * Every category the member may play (the same rule as canPlay()), keyed by id, with its
     * top-level category id. No queries (cached tree and policy).
     *
     * @return array<int, int> category id => root id
     */
    public function playableRoots(FamilyMember $member): array
    {
        $age = $this->policy->memberAge($member);
        $locked = array_flip($this->lockedRootIds($member));
        $playable = [];

        foreach ($this->tree->all() as $category) {
            $root = $this->tree->rootOf($category->id);

            if ($root !== null && ! isset($locked[$root->id]) && $this->tree->isVisible($category->id, $age)) {
                $playable[(int) $category->id] = (int) $root->id;
            }
        }

        return $playable;
    }

    public function canPlay(FamilyMember $member, int $categoryId): bool
    {
        if (! $this->isVisible($member, $categoryId)) {
            return false;
        }

        $root = $this->tree->rootOf($categoryId);

        return $root !== null && ! in_array($root->id, $this->lockedRootIds($member), true);
    }
}
