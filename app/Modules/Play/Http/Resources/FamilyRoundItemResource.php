<?php

namespace App\Modules\Play\Http\Resources;

use App\Modules\ChallengeTypes\ChallengeTypeRegistry;
use App\Modules\Play\Models\SessionItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A RoundItem (docs/API.md "Family round"): a player's question (an item of their hidden
 * session) with its answer stripped (the plugin's forClient(), like a session item), its turn
 * and, once answered, `is_correct`.
 *
 * @property SessionItem $resource
 */
class FamilyRoundItemResource extends JsonResource
{
    public function __construct(SessionItem $resource, private readonly int $turn, private readonly int $memberId)
    {
        parent::__construct($resource);
    }

    /**
     * @return array{id: int, turn: int, member_id: int, category_id: int|null, type: string, points: int, payload: mixed, answered: bool, is_correct: bool|null}
     */
    public function toArray(Request $request): array
    {
        $item = $this->resource;
        $playable = $item->playable();
        $type = $item->typeKey();
        $registry = app(ChallengeTypeRegistry::class);
        $answered = $item->isAnswered();

        return [
            'id' => $item->id,
            /**
             * 1-based place in the round's turn order.
             *
             * @var int
             */
            'turn' => $this->turn,
            /** @var int */
            'member_id' => $this->memberId,
            'category_id' => $playable?->category_id,
            'type' => $type ?? 'unknown',
            /** What a correct answer is worth (1 for multiple choice). */
            'points' => $item->points,
            /**
             * The challenge payload without the answer (docs/API.md "Challenge payloads").
             *
             * @var array<string, mixed>
             */
            'payload' => $playable !== null && $type !== null && $registry->has($type) ? $registry->get($type)->forClient($playable) : (object) [],
            'answered' => $answered,
            /** null until answered. */
            'is_correct' => $answered ? (bool) $item->is_correct : null,
        ];
    }
}
