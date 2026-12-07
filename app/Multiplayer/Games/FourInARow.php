<?php

namespace App\Multiplayer\Games;

/**
 * Four in a Row: two players take turns dropping a disc into one of seven
 * columns; it falls to the lowest free space. Four of your discs in a line,
 * across, down or diagonally, wins. A full board with no line is a draw.
 *
 * Board: 6 rows by 7 columns, row 0 at the top. Each cell is null (empty) or
 * the seat (0 or 1) whose disc is there.
 *
 * Extra state:
 *   line   the four winning cells [[row, col], ...] once someone has won
 */
class FourInARow extends TurnBasedGame
{
    public const ROWS = 6;
    public const COLUMNS = 7;

    public static function slug(): string
    {
        return 'four-in-a-row';
    }

    protected function turnSeconds(): int
    {
        return 20;
    }

    protected function setup(array $options): array
    {
        return [
            'board' => array_fill(0, self::ROWS, array_fill(0, self::COLUMNS, null)),
            'line' => null,
        ];
    }

    /** Any column with room at the top. */
    protected function legalMoves(array $state, int $seat): array
    {
        $moves = [];
        for ($column = 0; $column < self::COLUMNS; $column++) {
            if ($state['board'][0][$column] === null) {
                $moves[] = ['column' => $column];
            }
        }

        return $moves;
    }

    protected function applyMove(array $state, int $seat, array $move): array
    {
        $column = (int) $move['column'];

        $row = self::ROWS - 1;
        while ($row >= 0 && $state['board'][$row][$column] !== null) {
            $row--;
        }

        $state['board'][$row][$column] = $seat;
        $state['line'] = $this->lineThrough($state['board'], $row, $column, $seat);
        $state['turn'] = 1 - $seat;
        $state['last_move'] = ['column' => $column, 'row' => $row];

        return $state;
    }

    protected function outcome(array $state): ?array
    {
        if ($state['line'] !== null) {
            [$row, $column] = $state['line'][0];

            return ['winner' => $state['board'][$row][$column]];
        }

        // Full board, nobody in a line: a draw.
        return $this->legalMoves($state, 0) === [] ? ['winner' => null] : null;
    }

    /** The winner scores 1. */
    protected function scores(array $state): array
    {
        if ($state['line'] === null) {
            return [0, 0];
        }
        [$row, $column] = $state['line'][0];
        $winner = $state['board'][$row][$column];

        return [$winner === 0 ? 1 : 0, $winner === 1 ? 1 : 0];
    }

    /** Four of this seat's discs in a line through the new disc, or null. */
    private function lineThrough(array $board, int $row, int $column, int $seat): ?array
    {
        foreach ([[0, 1], [1, 0], [1, 1], [1, -1]] as [$dr, $dc]) {
            $cells = [[$row, $column]];

            foreach ([1, -1] as $direction) {
                $r = $row + $dr * $direction;
                $c = $column + $dc * $direction;
                while ($r >= 0 && $r < self::ROWS && $c >= 0 && $c < self::COLUMNS && $board[$r][$c] === $seat) {
                    $cells[] = [$r, $c];
                    $r += $dr * $direction;
                    $c += $dc * $direction;
                }
            }

            if (count($cells) >= 4) {
                // The whole line (it can be longer than four), in order along it.
                usort($cells, fn ($a, $b) => ($a[0] * $dr + $a[1] * $dc) <=> ($b[0] * $dr + $b[1] * $dc));

                return $cells;
            }
        }

        return null;
    }
}
