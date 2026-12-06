<?php

namespace App\Multiplayer\Games;

/**
 * Gebeta, the Ethiopian sowing game, in its two-row form.
 *
 * Each player has six pits of four seeds and a store. On your turn you lift
 * all the seeds from one of your pits and sow them one by one, anticlockwise,
 * into the following pits and your own store (never your opponent's store).
 *  - Last seed in your store: you move again.
 *  - Last seed in an empty pit of yours, opposite seeds of your opponent:
 *    you capture those seeds and your own last seed.
 * When one side has no seeds left, the other player keeps what is on their
 * side. Most seeds in the store wins.
 *
 * Board: indices 0-5 are seat 0's pits (left to right from their side), 6 is
 * seat 0's store, 7-12 are seat 1's pits, 13 is seat 1's store.
 */
class Gebeta extends TurnBasedGame
{
    private const PITS = 6;
    private const SEEDS = 4;

    public static function slug(): string
    {
        return 'gebeta';
    }

    protected function turnSeconds(): int
    {
        return 30;
    }

    protected function setup(array $options): array
    {
        $side = array_fill(0, self::PITS, self::SEEDS);

        return ['board' => array_merge($side, [0], $side, [0])];
    }

    protected function legalMoves(array $state, int $seat): array
    {
        $moves = [];
        for ($pit = 0; $pit < self::PITS; $pit++) {
            if ($state['board'][$this->index($seat, $pit)] > 0) {
                $moves[] = ['pit' => $pit];
            }
        }

        return $moves;
    }

    protected function applyMove(array $state, int $seat, array $move): array
    {
        $board = $state['board'];
        $store = $this->store($seat);
        $opponentStore = $this->store(1 - $seat);

        $position = $this->index($seat, (int) $move['pit']);
        $seeds = $board[$position];
        $board[$position] = 0;
        $path = [];

        while ($seeds > 0) {
            $position = ($position + 1) % 14;
            if ($position === $opponentStore) {
                continue;
            }
            $board[$position]++;
            $path[] = $position;
            $seeds--;
        }

        $captured = 0;
        $ownSide = $position >= $this->index($seat, 0) && $position <= $this->index($seat, self::PITS - 1);

        if ($ownSide && $board[$position] === 1) {
            $opposite = 12 - $position;
            if ($board[$opposite] > 0) {
                $captured = $board[$opposite] + 1;
                $board[$store] += $captured;
                $board[$opposite] = 0;
                $board[$position] = 0;
            }
        }

        $extraTurn = $position === $store;

        $state['board'] = $board;
        $state['turn'] = $extraTurn ? $seat : 1 - $seat;
        $state['last_move'] = [
            'pit' => (int) $move['pit'],
            'from' => $this->index($seat, (int) $move['pit']),
            'path' => $path,
            'captured' => $captured,
            'extra_turn' => $extraTurn,
        ];

        return $this->sweepIfOver($state);
    }

    /** When either side is empty, the seeds left on the board go to their owner's store. */
    private function sweepIfOver(array $state): array
    {
        $sides = [array_sum(array_slice($state['board'], 0, 6)), array_sum(array_slice($state['board'], 7, 6))];

        if ($sides[0] > 0 && $sides[1] > 0) {
            return $state;
        }

        foreach ([0, 1] as $seat) {
            $state['board'][$this->store($seat)] += $sides[$seat];
            for ($pit = 0; $pit < self::PITS; $pit++) {
                $state['board'][$this->index($seat, $pit)] = 0;
            }
        }
        $state['swept'] = true;

        return $state;
    }

    protected function outcome(array $state): ?array
    {
        if (empty($state['swept'])) {
            return null;
        }

        [$first, $second] = $this->scores($state);

        return ['winner' => $first === $second ? null : ($first > $second ? 0 : 1)];
    }

    protected function scores(array $state): array
    {
        return [$state['board'][6], $state['board'][13]];
    }

    private function index(int $seat, int $pit): int
    {
        return $seat * 7 + $pit;
    }

    private function store(int $seat): int
    {
        return $seat * 7 + 6;
    }
}
