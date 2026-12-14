<?php

namespace App\Modules\Play\Http\Resources;

use App\Modules\Play\Models\FamilyRound;
use App\Modules\Play\Support\FamilyRoundBoard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `{ round, items }` — the round and every round item (answered ones included) in turn order.
 * Needs the round loaded by FindFamilyRound (no item queries here).
 *
 * @property FamilyRound $resource
 */
class FamilyRoundPayload extends JsonResource
{
    /**
     * @return array{round: array<string, mixed>, items: list<array<string, mixed>>}
     */
    public function toArray(Request $request): array
    {
        $board = new FamilyRoundBoard($this->resource);

        return [
            /** @var FamilyRoundResource */
            'round' => (new FamilyRoundResource($this->resource))->resolve($request),
            /** @var list<FamilyRoundItemResource> */
            'items' => array_map(fn (array $turn): array => (new FamilyRoundItemResource($turn['item'], $turn['turn'], $turn['session']->member_id))->resolve($request), $board->turns()),
        ];
    }
}
