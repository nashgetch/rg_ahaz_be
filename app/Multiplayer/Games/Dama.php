<?php

namespace App\Multiplayer\Games;

/**
 * Dama, Ethiopian checkers, on an 8x8 board with twelve pieces each on the
 * dark squares. The host chooses one of two rule sets when creating the room.
 *
 * Tankegna
 *  - Pawns move one square diagonally forward and capture by jumping an
 *    adjacent piece, forwards or backwards.
 *  - Capturing is compulsory for every piece.
 *  - Kings fly: any distance along a diagonal, capturing from a distance and
 *    landing on any empty square beyond the captured piece.
 *
 * Egregna
 *  - Pawns move and capture forwards only, and can capture only pawns,
 *    never a king.
 *  - A pawn that can capture must: the player may not make another move.
 *  - Kings move one square in any direction and capture by a single jump.
 *  - A king may capture a pawn but does not have to; a king that can capture
 *    a king must.
 *
 * Both
 *  - A piece that has made a compulsory capture and can make another carries
 *    on with the same piece.
 *  - A pawn that finishes its move on the far row becomes a king.
 *  - You win when your opponent has no pieces or no legal move. Sixty moves
 *    in a row without a capture is a draw.
 *
 * Board: board[row][col]. '' is empty, 'a'/'A' are seat 0's pawn/king and
 * 'b'/'B' seat 1's. Seat 0 starts on rows 5-7 and moves up towards row 0.
 */
class Dama extends TurnBasedGame
{
    private const SIZE = 8;
    private const DIRECTIONS = [[-1, -1], [-1, 1], [1, -1], [1, 1]];
    private const QUIET_MOVES_FOR_DRAW = 60;
    public const VARIANTS = ['tankegna', 'egregna'];

    public static function slug(): string
    {
        return 'dama';
    }

    protected function turnSeconds(): int
    {
        return 45;
    }

    protected function setup(array $options): array
    {
        $variant = in_array($options['variant'] ?? null, self::VARIANTS, true) ? $options['variant'] : self::VARIANTS[0];

        $board = [];
        for ($row = 0; $row < self::SIZE; $row++) {
            for ($col = 0; $col < self::SIZE; $col++) {
                $dark = ($row + $col) % 2 === 1;
                $board[$row][$col] = !$dark ? '' : ($row <= 2 ? 'b' : ($row >= 5 ? 'a' : ''));
            }
        }

        return ['variant' => $variant, 'board' => $board, 'must_continue' => null, 'quiet_moves' => 0];
    }

    protected function legalMoves(array $state, int $seat): array
    {
        $board = $state['board'];
        $egregna = ($state['variant'] ?? 'tankegna') === 'egregna';
        $compulsory = [];
        $optional = [];

        // Mid-capture: only the piece that just captured may move, and only to capture.
        $only = $state['must_continue'] ?? null;

        for ($row = 0; $row < self::SIZE; $row++) {
            for ($col = 0; $col < self::SIZE; $col++) {
                if ($this->owner($board[$row][$col]) !== $seat || ($only && $only !== [$row, $col])) {
                    continue;
                }

                [$captures, $steps] = $egregna
                    ? $this->egregnaMoves($board, $row, $col, $seat)
                    : $this->tankegnaMoves($board, $row, $col, $seat);

                foreach ($captures as $capture) {
                    if ($this->isCompulsory($board, $capture, $egregna)) {
                        $compulsory[] = $capture;
                    } else {
                        $optional[] = $capture;
                    }
                }
                $optional = array_merge($optional, $steps);
            }
        }

        // A compulsory capture leaves no other choice.
        return $compulsory !== [] || $only ? $compulsory : $optional;
    }

    /**
     * Must this capture be made? In Tankegna every capture is compulsory.
     * In Egregna a pawn must capture, and a king must capture a king, but a
     * king may choose whether to take a pawn.
     */
    private function isCompulsory(array $board, array $capture, bool $egregna): bool
    {
        if (!$egregna) {
            return true;
        }

        $mover = $board[$capture['from'][0]][$capture['from'][1]];
        $taken = $board[$capture['captures'][0]][$capture['captures'][1]];

        return !ctype_upper($mover) || ctype_upper($taken);
    }

    /** @return array{0: array, 1: array} captures and plain moves for one piece */
    private function egregnaMoves(array $board, int $row, int $col, int $seat): array
    {
        $king = ctype_upper($board[$row][$col]);
        $forward = $seat === 0 ? -1 : 1;
        $captures = [];
        $steps = [];

        foreach (self::DIRECTIONS as [$dr, $dc]) {
            // Pawns only ever go forwards, to move or to capture.
            if (!$king && $dr !== $forward) {
                continue;
            }

            $r = $row + $dr;
            $c = $col + $dc;
            if (!$this->inside($r, $c)) {
                continue;
            }

            if ($board[$r][$c] === '') {
                $steps[] = ['from' => [$row, $col], 'to' => [$r, $c], 'captures' => null];
                continue;
            }

            $enemy = $this->owner($board[$r][$c]) === 1 - $seat;
            $pawnTakingKing = !$king && ctype_upper($board[$r][$c]);

            if ($enemy && !$pawnTakingKing && $this->inside($r + $dr, $c + $dc) && $board[$r + $dr][$c + $dc] === '') {
                $captures[] = ['from' => [$row, $col], 'to' => [$r + $dr, $c + $dc], 'captures' => [$r, $c]];
            }
        }

        return [$captures, $steps];
    }

    /** @return array{0: array, 1: array} captures and plain moves for one piece */
    private function tankegnaMoves(array $board, int $row, int $col, int $seat): array
    {
        $king = ctype_upper($board[$row][$col]);
        $forward = $seat === 0 ? -1 : 1;
        $captures = [];
        $steps = [];

        foreach (self::DIRECTIONS as [$dr, $dc]) {
            $r = $row + $dr;
            $c = $col + $dc;

            if (!$king) {
                if ($this->inside($r, $c) && $board[$r][$c] === '' && $dr === $forward) {
                    $steps[] = ['from' => [$row, $col], 'to' => [$r, $c], 'captures' => null];
                }
                if ($this->inside($r, $c) && $this->owner($board[$r][$c]) === 1 - $seat
                    && $this->inside($r + $dr, $c + $dc) && $board[$r + $dr][$c + $dc] === '') {
                    $captures[] = ['from' => [$row, $col], 'to' => [$r + $dr, $c + $dc], 'captures' => [$r, $c]];
                }

                continue;
            }

            // King: slide over empty squares, then at most one enemy piece.
            $jumped = null;
            while ($this->inside($r, $c)) {
                $square = $board[$r][$c];

                if ($square === '') {
                    if ($jumped === null) {
                        $steps[] = ['from' => [$row, $col], 'to' => [$r, $c], 'captures' => null];
                    } else {
                        $captures[] = ['from' => [$row, $col], 'to' => [$r, $c], 'captures' => $jumped];
                    }
                } elseif ($this->owner($square) === $seat || $jumped !== null) {
                    break; // own piece, or a second piece in the way
                } else {
                    $jumped = [$r, $c];
                }

                $r += $dr;
                $c += $dc;
            }
        }

        return [$captures, $steps];
    }

    protected function applyMove(array $state, int $seat, array $move): array
    {
        $board = $state['board'];
        [$fromRow, $fromCol] = $move['from'];
        [$toRow, $toCol] = $move['to'];

        $piece = $board[$fromRow][$fromCol];
        $board[$fromRow][$fromCol] = '';
        $board[$toRow][$toCol] = $piece;

        $captured = $move['captures'] ?? null;
        if ($captured) {
            $board[$captured[0]][$captured[1]] = '';
        }

        // Another compulsory capture with the same piece? Then the turn is not
        // over. Only a compulsory first capture starts such a chain.
        $egregna = ($state['variant'] ?? 'tankegna') === 'egregna';
        $continues = false;
        if ($captured && $this->isCompulsory($state['board'], $move, $egregna)) {
            [$further] = $egregna
                ? $this->egregnaMoves($board, $toRow, $toCol, $seat)
                : $this->tankegnaMoves($board, $toRow, $toCol, $seat);
            $continues = array_filter($further, fn ($capture) => $this->isCompulsory($board, $capture, $egregna)) !== [];
        }

        $promoted = false;
        if (!$continues && !ctype_upper($piece) && $toRow === ($seat === 0 ? 0 : self::SIZE - 1)) {
            $board[$toRow][$toCol] = strtoupper($piece);
            $promoted = true;
        }

        $state['board'] = $board;
        $state['must_continue'] = $continues ? [$toRow, $toCol] : null;
        $state['turn'] = $continues ? $seat : 1 - $seat;
        $state['quiet_moves'] = $captured ? 0 : $state['quiet_moves'] + 1;
        // The whole turn so far, for the other player to see what happened:
        // a chain of captures is several moves by the same piece in one turn.
        $previous = $state['last_move'] ?? null;
        $chain = $previous && ($previous['continues'] ?? false) && ($previous['seat'] ?? null) === $seat ? $previous : null;

        $state['last_move'] = [
            'from' => [$fromRow, $fromCol],
            'to' => [$toRow, $toCol],
            'captured' => $captured,
            'promoted' => $promoted,
            'continues' => $continues,
            // Every square the piece stood on this turn, first to last.
            'path' => $chain ? [...($chain['path'] ?? [$chain['from'], $chain['to']]), [$toRow, $toCol]] : [[$fromRow, $fromCol], [$toRow, $toCol]],
            // Every square a piece was taken from this turn.
            'taken' => array_values(array_filter([...($chain['taken'] ?? []), $captured])),
        ];

        return $state;
    }

    protected function outcome(array $state): ?array
    {
        $toMove = $state['turn'];

        if ($this->legalMoves($state, $toMove) === []) {
            return ['winner' => 1 - $toMove]; // no pieces, or completely blocked
        }

        if ($state['quiet_moves'] >= self::QUIET_MOVES_FOR_DRAW) {
            return ['winner' => null];
        }

        return null;
    }

    /** Pieces left: a king counts double, so the table reflects who was ahead. */
    protected function scores(array $state): array
    {
        $scores = [0, 0];
        foreach ($state['board'] as $row) {
            foreach ($row as $square) {
                if ($square !== '') {
                    $scores[$this->owner($square)] += ctype_upper($square) ? 2 : 1;
                }
            }
        }

        return $scores;
    }

    private function owner(string $square): ?int
    {
        return $square === '' ? null : (strtolower($square) === 'a' ? 0 : 1);
    }

    private function inside(int $row, int $col): bool
    {
        return $row >= 0 && $row < self::SIZE && $col >= 0 && $col < self::SIZE;
    }
}
