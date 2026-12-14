<?php

namespace App\Modules\Play\Http\Requests;

use App\Modules\Policy\PolicyResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartFamilyRoundRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $policy = app(PolicyResolver::class);

        return [
            /** The players in turn order: 2 to `family_round.max_players` (6) distinct active members of my family (I may or may not play). */
            'players' => ['required', 'array', 'list', 'min:'.PolicyResolver::FAMILY_ROUND_MIN_PLAYERS, 'max:'.$policy->familyRoundMaxPlayers()],
            'players.*' => ['required', 'array'],
            'players.*.member_id' => ['required', 'integer', 'distinct'],
            /** That player's own PIN, when they need one to join (see docs/API.md "Family round" → "Who may join"). */
            'players.*.pin' => ['nullable', 'string', 'max:20'],
            /** @default 3 */
            'turns_per_player' => ['sometimes', 'nullable', 'integer', Rule::in(PolicyResolver::FAMILY_ROUND_TURNS)],
            /** null or absent = Mix. */
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
        ];
    }

    /**
     * @return list<array{member_id: int, pin: string|null}>
     */
    public function players(): array
    {
        /** @var list<array{member_id: int|string, pin?: string|null}> $players */
        $players = $this->validated('players');

        return array_map(fn (array $player): array => [
            'member_id' => (int) $player['member_id'],
            'pin' => isset($player['pin']) && is_string($player['pin']) ? $player['pin'] : null,
        ], $players);
    }

    public function turnsPerPlayer(): int
    {
        return $this->filled('turns_per_player') ? $this->integer('turns_per_player') : PolicyResolver::FAMILY_ROUND_TURNS[0];
    }

    public function categoryId(): ?int
    {
        return $this->filled('category_id') ? $this->integer('category_id') : null;
    }
}
