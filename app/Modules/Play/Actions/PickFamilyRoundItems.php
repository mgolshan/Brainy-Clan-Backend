<?php

namespace App\Modules\Play\Actions;

use App\Modules\ChallengeTypes\ChallengeTypeRegistry;
use App\Modules\Content\Actions\ResolveCategoryAccess;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Content\Support\CategoryTree;
use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Play\Models\MemberItemHistory;
use App\Modules\Policy\PolicyResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Chooses each family-round player's questions (docs/API.md "Family round" → "Items"):
 * `multiple_choice` items only, picked like a normal session — published, the player's age and
 * locale (an English item only without a translation in their locale), categories the player may
 * play (age and tier), inside their difficulty range (the nearest difficulties when it runs dry),
 * least seen first; inside the range, items up to the player's default difficulty come before
 * harder ones.
 *
 * With a category: that category's subtree when the player may play it and it has enough items
 * for them; otherwise (and for Mix) every category the player may play, one item per top-level
 * category where possible so the turns feel varied. Fewer items than turns for a player → 409
 * `round_content_unavailable` with their `member_id` (players in order).
 *
 * A fixed number of queries for any player count: the candidates of every player's locale in one
 * query (slim columns), the players' item history in one, and the picked items in one.
 */
class PickFamilyRoundItems
{
    public const string TYPE = 'multiple_choice';

    public function __construct(
        private readonly PolicyResolver $policy,
        private readonly ResolveCategoryAccess $access,
        private readonly CategoryTree $tree,
        private readonly ChallengeTypeRegistry $registry,
    ) {}

    /**
     * @param  Collection<int, FamilyMember>  $players  in turn order, with `user` and `family`
     * @return array<int, list<ContentItem>> member id => their items, in turn order
     *
     * @throws ApiException
     */
    public function handle(Collection $players, int $turns, ?int $categoryId): array
    {
        if (! $this->registry->isActive(self::TYPE)) {
            throw ApiException::roundContentUnavailable((int) $players->first()?->id);
        }

        $profiles = $players->map(fn (FamilyMember $player): array => [
            'member' => $player,
            'age' => $this->policy->memberAge($player),
            'locale' => (string) $player->user->locale,
            'difficulty' => $this->policy->difficultyForMember($player),
            'playable' => $this->access->playableRoots($player),
        ])->values()->all();

        $candidates = $this->candidates($profiles);
        $seen = $this->timesSeen($players, $candidates);
        $pickedIds = [];

        foreach ($profiles as $profile) {
            $pickedIds[$profile['member']->id] = $this->pickFor($profile, $candidates, $seen[$profile['member']->id] ?? [], $turns, $categoryId);
        }

        $items = ContentItem::query()->whereIn('id', array_values(array_unique(array_merge(...array_values($pickedIds)))))->get()->keyBy('id');
        $picked = [];

        foreach ($pickedIds as $memberId => $ids) {
            $picked[$memberId] = array_values(array_filter(array_map(fn (int $id): ?ContentItem => $items->get($id), $ids)));

            if (count($picked[$memberId]) < $turns) {
                // Only when an item was deleted between the queries.
                throw ApiException::roundContentUnavailable($memberId);
            }
        }

        return $picked;
    }

    /**
     * One player's item ids.
     *
     * @param  array{member: FamilyMember, age: int|null, locale: string, difficulty: array{min: int, max: int, default: int}, playable: array<int, int>}  $profile
     * @param  Collection<int, ContentItem>  $candidates
     * @param  array<int, int>  $seen  content item id => times seen
     * @return list<int>
     */
    private function pickFor(array $profile, Collection $candidates, array $seen, int $turns, ?int $categoryId): array
    {
        $playable = $profile['playable'];
        $mine = $candidates->filter(fn (ContentItem $item): bool => $item->getAttribute('for_locale') === $profile['locale']
            && isset($playable[(int) $item->category_id])
            && $item->allowsAge($profile['age']));

        $pool = $mine;
        $spread = true;

        if ($categoryId !== null && isset($playable[$categoryId])) {
            $subtree = array_flip($this->tree->subtreeIds($categoryId));
            $inCategory = $mine->filter(fn (ContentItem $item): bool => isset($subtree[(int) $item->category_id]));

            if ($inCategory->count() >= $turns) {
                $pool = $inCategory;
                $spread = false;
            }
        }

        if ($pool->count() < $turns) {
            throw ApiException::roundContentUnavailable($profile['member']->id);
        }

        $difficulty = $profile['difficulty'];
        $inRange = [];
        $outside = [];

        foreach ($pool as $item) {
            $level = (int) $item->difficulty;
            $entry = [
                'id' => (int) $item->id,
                'root' => $playable[(int) $item->category_id],
                'key' => [$seen[(int) $item->id] ?? 0, $level > $difficulty['default'] ? 1 : 0, mt_rand()],
            ];

            if ($level >= $difficulty['min'] && $level <= $difficulty['max']) {
                $inRange[] = $entry;
            } else {
                $entry['key'] = [abs($level - $difficulty['default']), ...$entry['key']];
                $outside[] = $entry;
            }
        }

        $picked = $this->take($inRange, $turns, $spread);

        if (count($picked) < $turns) {
            $picked = [...$picked, ...$this->take($outside, $turns - count($picked), $spread)];
        }

        return $picked;
    }

    /**
     * The best $count entries by key; with $spread, one per top-level category per pass (the best
     * of each), so consecutive turns come from different categories where possible.
     *
     * @param  list<array{id: int, root: int, key: list<int>}>  $entries
     * @return list<int>
     */
    private function take(array $entries, int $count, bool $spread): array
    {
        usort($entries, fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        if (! $spread) {
            return array_map(fn (array $entry): int => $entry['id'], array_slice($entries, 0, $count));
        }

        $picked = [];

        while (count($picked) < $count && $entries !== []) {
            $roots = [];
            $rest = [];

            foreach ($entries as $entry) {
                if (count($picked) < $count && ! isset($roots[$entry['root']])) {
                    $roots[$entry['root']] = true;
                    $picked[] = $entry['id'];
                } else {
                    $rest[] = $entry;
                }
            }

            $entries = $rest;
        }

        return $picked;
    }

    /**
     * Published multiple-choice items in a category some player may play, available in some
     * player's locale and inside the players' age span, with the locale they are for
     * (`for_locale`). One query: a UNION ALL over the players' distinct locales.
     *
     * @param  list<array{member: FamilyMember, age: int|null, locale: string, difficulty: array{min: int, max: int, default: int}, playable: array<int, int>}>  $profiles
     * @return Collection<int, ContentItem>
     */
    private function candidates(array $profiles): Collection
    {
        $categoryIds = array_keys(array_replace(...array_map(fn (array $profile): array => $profile['playable'], $profiles)));

        if ($categoryIds === []) {
            return new Collection;
        }

        $ages = array_map(fn (array $profile): ?int => $profile['age'], $profiles);
        $ageSpan = in_array(null, $ages, true) ? null : [min($ages), max($ages)];
        $query = null;

        foreach (array_unique(array_map(fn (array $profile): string => $profile['locale'], $profiles)) as $locale) {
            $part = ContentItem::query()
                ->select(['content_items.id', 'content_items.category_id', 'content_items.difficulty', 'content_items.min_age', 'content_items.max_age'])
                ->selectRaw('? as for_locale', [$locale])
                ->where('content_items.status', ContentItem::STATUS_PUBLISHED)
                ->where('content_items.type_key', self::TYPE)
                ->whereIn('content_items.category_id', $categoryIds);

            ContentItem::whereNotLessonQuestion($part);
            ContentItem::whereAvailableInLocale($part, $locale);

            if ($ageSpan !== null) {
                $part->where(fn (Builder $q) => $q->whereNull('content_items.min_age')->orWhere('content_items.min_age', '<=', $ageSpan[1]))
                    ->where(fn (Builder $q) => $q->whereNull('content_items.max_age')->orWhere('content_items.max_age', '>=', $ageSpan[0]));
            }

            $query = $query === null ? $part : $query->unionAll($part);
        }

        return $query?->get() ?? new Collection;
    }

    /**
     * @param  Collection<int, FamilyMember>  $players
     * @param  Collection<int, ContentItem>  $candidates
     * @return array<int, array<int, int>> member id => content item id => times seen
     */
    private function timesSeen(Collection $players, Collection $candidates): array
    {
        if ($candidates->isEmpty()) {
            return [];
        }

        $seen = [];

        MemberItemHistory::query()
            ->whereIn('member_id', $players->map(fn (FamilyMember $player): int => $player->id)->all())
            ->where('times_seen', '>', 0)
            ->get(['member_id', 'content_item_id', 'times_seen'])
            ->each(function (MemberItemHistory $row) use (&$seen): void {
                $seen[(int) $row->member_id][(int) $row->content_item_id] = (int) $row->times_seen;
            });

        return $seen;
    }
}
