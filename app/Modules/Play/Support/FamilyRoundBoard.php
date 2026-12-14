<?php

namespace App\Modules\Play\Support;

use App\Modules\Play\Models\FamilyRound;
use App\Modules\Play\Models\PlaySession;
use App\Modules\Play\Models\SessionItem;

/**
 * The turn order of a family round (docs/API.md "Family round"), computed from the loaded round:
 * players in the order sent (`round_position`), round-robin — turn 1 is player 1's first item,
 * turn 2 player 2's first item, … `of` = players × `turns_per_player`. The current turn is the
 * first unanswered item in that order (only while the round is active). No queries: the round
 * needs `sessions.items` loaded.
 */
final class FamilyRoundBoard
{
    /** @var list<array{turn: int, session: PlaySession, item: SessionItem}> */
    private array $turns = [];

    public function __construct(public readonly FamilyRound $round)
    {
        $sessions = $round->sessions->sortBy('round_position')->values();
        $count = $sessions->count();

        foreach ($sessions as $index => $session) {
            foreach ($session->items->sortBy('position')->values() as $itemIndex => $item) {
                $this->turns[] = ['turn' => $itemIndex * $count + $index + 1, 'session' => $session, 'item' => $item];
            }
        }

        usort($this->turns, fn (array $a, array $b): int => $a['turn'] <=> $b['turn']);
    }

    /**
     * The players' sessions in turn order.
     *
     * @return list<PlaySession>
     */
    public function sessions(): array
    {
        return $this->round->sessions->sortBy('round_position')->values()->all();
    }

    /**
     * Every round item in turn order.
     *
     * @return list<array{turn: int, session: PlaySession, item: SessionItem}>
     */
    public function turns(): array
    {
        return $this->turns;
    }

    /**
     * `of`: players × turns per player.
     */
    public function turnCount(): int
    {
        return $this->round->sessions->count() * $this->round->turns_per_player;
    }

    /**
     * The turn to play now, or null when the round is not active (or every item is answered).
     *
     * @return array{turn: int, session: PlaySession, item: SessionItem}|null
     */
    public function current(): ?array
    {
        if (! $this->round->isActive()) {
            return null;
        }

        foreach ($this->turns as $turn) {
            if (! $turn['item']->isAnswered()) {
                return $turn;
            }
        }

        return null;
    }

    public function allAnswered(): bool
    {
        foreach ($this->turns as $turn) {
            if (! $turn['item']->isAnswered()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{turn: int, session: PlaySession, item: SessionItem}|null
     */
    public function find(int $sessionItemId): ?array
    {
        foreach ($this->turns as $turn) {
            if ($turn['item']->id === $sessionItemId) {
                return $turn;
            }
        }

        return null;
    }
}
