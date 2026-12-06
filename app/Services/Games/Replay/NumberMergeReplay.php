<?php

namespace App\Services\Games\Replay;

/**
 * Number Merge 2048, scored by replay.
 *
 * The server deals a number to seed the shared generator with. The app draws
 * every tile from that generator and logs only what the player did: one letter
 * per swipe (L, R, U, D), Z for undo, S for shuffle. Here the same moves are
 * played on the same board with the same generator, and the points of the
 * merges are added up. The score is that sum; there is no time bonus.
 *
 * The board rules are a twin of rg_ahaz_fe/utils/numberMerge.ts. Keep the two
 * in step: any change here must be made there too. The order the generator is
 * drawn from is the whole contract:
 *  - a new tile: one int(number of empty cells) to choose the cell, counting
 *    empty cells row by row from the top left; then one next(), below 0.9 is a
 *    2, otherwise a 4;
 *  - the start: that, once per starting tile;
 *  - a swipe that changes the board: one new tile. A swipe that changes
 *    nothing draws nothing and is not a move (the app does not log it; if one
 *    arrives anyway it is passed over, since it cannot change anything);
 *  - a shuffle: the tiles read row by row, mixed last to first with one
 *    int(i + 1) each, then laid back row by row from the top left;
 *  - an undo: the generator goes back to where it stood before the action
 *    undone, so playing on spawns the same tile again.
 */
class NumberMergeReplay implements ReplayedGame
{
    private const SIZE = 4;
    private const START_TILES = 2;

    /** Shuffle unlocks after this many moves. */
    private const SHUFFLE_AFTER = 10;

    /**
     * The log is a few strings of letters, so a long game stays far below the
     * 6000 entries a submission may carry. The app cuts a new string every 250
     * letters; 200 strings is 50,000 actions, several times what the clock allows.
     */
    private const MAX_CHUNKS = 200;
    private const MAX_CHUNK_LENGTH = 250;

    /**
     * Nobody swipes faster than this for a whole round. Two thumbs hammering
     * two directions reach perhaps 12 to 14 a second in bursts.
     */
    private const MAX_ACTIONS_PER_SECOND = 20;

    /** Seconds allowed on top of the clock, for a timer tick that lands late. */
    private const SLACK_SECONDS = 5;

    public static function slug(): string
    {
        return 'number-merge-2048';
    }

    public function deal(string $seed, array $config): array
    {
        // The board is always 4 by 4: the app's layout is built for that, whatever the config says.
        return [
            'seed' => SeededRandom::seedFrom($seed),
            'size' => self::SIZE,
            'start' => self::START_TILES,
        ];
    }

    public function score(array $deal, array $log, int $elapsedSeconds, array $config): int
    {
        return $this->play($deal, $log, $elapsedSeconds, $config)['score'];
    }

    /**
     * Replay the log and return how the game stands at the end: the score and
     * the board, row by row. The board is there so the app's rules and these
     * can be compared cell for cell.
     *
     * @return array{score: int, moves: int, board: array<int, int>}
     *
     * @throws ReplayRejected
     */
    public function play(array $deal, array $log, int $elapsedSeconds, array $config): array
    {
        $actions = $this->actions($log);

        // The log carries no times, and needs none: points do not depend on
        // speed. What the clock bounds is how much can have been played. Moves
        // beyond what fits in the round are left out rather than the round
        // refused, so the score is what could really have been reached.
        $timeLimit = max(1, (int) ($config['time_limit'] ?? 300));
        $playable = min(max(0, $elapsedSeconds), $timeLimit) + self::SLACK_SECONDS;
        $actions = substr($actions, 0, $playable * self::MAX_ACTIONS_PER_SECOND);

        $size = (int) ($deal['size'] ?? self::SIZE);
        $random = new SeededRandom((int) ($deal['seed'] ?? 0));

        $board = array_fill(0, $size * $size, 0);
        for ($i = 0; $i < (int) ($deal['start'] ?? self::START_TILES); $i++) {
            $this->spawn($board, $random);
        }

        $score = 0;
        $moves = 0;
        // One step back: the game as it stood before the last swipe or shuffle.
        $saved = null;

        for ($at = 0, $count = strlen($actions); $at < $count; $at++) {
            $action = $actions[$at];
            $before = ['board' => $board, 'score' => $score, 'moves' => $moves, 'random' => $random->state()];

            if ($action === 'Z') {
                // The undo button is dead until something has been played, and again after one use.
                if ($saved === null) {
                    throw new ReplayRejected("Undo with nothing to undo at action {$at}");
                }
                $board = $saved['board'];
                $score = $saved['score'];
                $moves = $saved['moves'];
                $random->restore($saved['random']);
                $saved = null;

                continue;
            }

            if ($action === 'S') {
                if ($moves < self::SHUFFLE_AFTER || $this->isOver($board, $size)) {
                    throw new ReplayRejected("Shuffle while it is locked at action {$at}");
                }
                $tiles = $random->shuffle(array_filter($board));
                $board = array_pad($tiles, $size * $size, 0);
                $saved = $before;

                continue;
            }

            $gain = $this->swipe($board, $size, $action);
            if ($gain === null) {
                continue;
            }

            $score += $gain;
            $moves++;
            $this->spawn($board, $random);
            $saved = $before;
        }

        return ['score' => $score, 'moves' => $moves, 'board' => $board];
    }

    /**
     * The log as one string of actions. It must be what the app sends: a short
     * list of short strings made only of the six letters.
     */
    private function actions(array $log): string
    {
        if (! array_is_list($log) || count($log) > self::MAX_CHUNKS) {
            throw new ReplayRejected('Log is not a short list');
        }

        $actions = '';
        foreach ($log as $chunk) {
            if (! is_string($chunk) || $chunk === '' || strlen($chunk) > self::MAX_CHUNK_LENGTH) {
                throw new ReplayRejected('Log entry is not a short string of moves');
            }
            if (strspn($chunk, 'LRUDZS') !== strlen($chunk)) {
                throw new ReplayRejected('Log holds something that is not a move');
            }
            $actions .= $chunk;
        }

        return $actions;
    }

    private function spawn(array &$board, SeededRandom $random): void
    {
        $empty = array_keys($board, 0, true);
        if ($empty === []) {
            return;
        }

        $cell = $empty[$random->int(count($empty))];
        $board[$cell] = $random->next() < 0.9 ? 2 : 4;
    }

    /**
     * Slide every line towards one edge, merging equal neighbours once.
     * Returns the points earned, or null when the board did not change.
     */
    private function swipe(array &$board, int $size, string $direction): ?int
    {
        $next = $board;
        $gain = 0;

        for ($k = 0; $k < $size; $k++) {
            // The cells of this line, counted from the edge the tiles slide to.
            $cells = [];
            for ($i = 0; $i < $size; $i++) {
                $cells[] = match ($direction) {
                    'L' => $k * $size + $i,
                    'R' => $k * $size + ($size - 1 - $i),
                    'U' => $i * $size + $k,
                    default => ($size - 1 - $i) * $size + $k,
                };
            }

            $tiles = [];
            foreach ($cells as $cell) {
                if ($board[$cell] !== 0) {
                    $tiles[] = $board[$cell];
                }
            }

            $write = 0;
            for ($i = 0, $count = count($tiles); $i < $count; $i++, $write++) {
                $value = $tiles[$i];
                if ($i < $count - 1 && $tiles[$i] === $tiles[$i + 1]) {
                    $value *= 2;
                    $gain += $value;
                    $i++;
                }
                $next[$cells[$write]] = $value;
            }
            for (; $write < $size; $write++) {
                $next[$cells[$write]] = 0;
            }
        }

        if ($next === $board) {
            return null;
        }
        $board = $next;

        return $gain;
    }

    /** No empty cell and no two equal neighbours. */
    private function isOver(array $board, int $size): bool
    {
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) {
                $value = $board[$r * $size + $c];
                if ($value === 0) {
                    return false;
                }
                if ($c < $size - 1 && $board[$r * $size + $c + 1] === $value) {
                    return false;
                }
                if ($r < $size - 1 && $board[($r + 1) * $size + $c] === $value) {
                    return false;
                }
            }
        }

        return true;
    }
}
