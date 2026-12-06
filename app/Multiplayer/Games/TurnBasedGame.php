<?php

namespace App\Multiplayer\Games;

use App\Multiplayer\Contracts\MultiplayerGame;
use App\Multiplayer\GameRuleException;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Shared engine for two-player board games where players take turns and both
 * can see the whole board (Gebeta, Dama, ...).
 *
 * It owns whose turn it is, the turn clock, what happens when a player does
 * not move in time, forfeits and the final result. A concrete game supplies
 * the board, the legal moves and what a move does.
 *
 * State:
 *   phase       playing | finished
 *   players     [{user_id, username, out, missed_turns}]  seat 0 moves first
 *   turn        seat whose move it is
 *   deadline    when that turn runs out (ISO time, server clock)
 *   move_count  moves played so far
 *   last_move   the latest move, for the app to animate
 *   winner      winning seat, or null (still playing, or a draw)
 *   draw        true when the game ended level
 */
abstract class TurnBasedGame implements MultiplayerGame
{
    /** Turns a player may miss in a row before they forfeit. */
    private const MAX_MISSED_TURNS = 3;

    abstract protected function turnSeconds(): int;

    /**
     * The starting board (everything except the engine's own keys).
     *
     * @param  array  $options  what the host chose when creating the room
     */
    abstract protected function setup(array $options): array;

    /**
     * Every move the seat may make right now.
     *
     * @return array<int, array> each one a move in the same shape a player sends
     */
    abstract protected function legalMoves(array $state, int $seat): array;

    /**
     * Play a legal move. Must set $state['turn'] to whoever moves next (the
     * same seat again for an extra turn or a capture that must continue).
     */
    abstract protected function applyMove(array $state, int $seat, array $move): array;

    /** Null while the game goes on, else ['winner' => seat or null for a draw]. */
    abstract protected function outcome(array $state): ?array;

    /** @return array{0:int, 1:int} what each seat's score is, for the result table */
    abstract protected function scores(array $state): array;

    /** Does what the player sent describe this legal move? */
    protected function sameMove(array $legal, array $sent): bool
    {
        foreach ($legal as $key => $value) {
            if ($key !== 'captures' && ($sent[$key] ?? null) != $value) {
                return false;
            }
        }

        return true;
    }

    // ------------------------------------------------------------ contract

    public function minPlayers(): int
    {
        return 2;
    }

    public function maxPlayers(): int
    {
        return 2;
    }

    public function start(array $players, CarbonInterface $now, array $options = []): array
    {
        $state = [
            'game' => static::slug(),
            'phase' => 'playing',
            'players' => array_map(fn ($player) => [
                'user_id' => (int) $player['user_id'],
                'username' => $player['username'],
                'out' => false,
                'missed_turns' => 0,
            ], array_values($players)),
            'turn' => 0,
            'move_count' => 0,
            'last_move' => null,
            'winner' => null,
            'draw' => false,
        ] + $this->setup($options);

        return $this->stampClock($state, $now);
    }

    public function act(array $state, int $userId, string $action, array $payload, CarbonInterface $now): array
    {
        $state = $this->tick($state, $now);

        if ($action !== 'move') {
            throw new GameRuleException('Unknown action.');
        }
        if ($state['phase'] !== 'playing') {
            throw new GameRuleException('This game is over.');
        }

        $seat = $this->seat($state, $userId);
        if ($seat === null) {
            throw new GameRuleException('You are not playing in this game.');
        }
        if ($seat !== $state['turn']) {
            throw new GameRuleException('It is not your turn.');
        }

        foreach ($this->legalMoves($state, $seat) as $legal) {
            if ($this->sameMove($legal, $payload)) {
                $state['players'][$seat]['missed_turns'] = 0;

                return $this->play($state, $seat, $legal, $now);
            }
        }

        throw new GameRuleException('That move is not allowed.');
    }

    public function tick(array $state, CarbonInterface $now): array
    {
        // A player who is away has their turn played for them, so the other
        // player is never left waiting. Miss too many in a row and you forfeit.
        for ($guard = 0; $guard < 40; $guard++) {
            if ($state['phase'] !== 'playing' || $now->lt(Carbon::parse($state['deadline']))) {
                break;
            }

            $seat = $state['turn'];
            $due = Carbon::parse($state['deadline']);
            $state['players'][$seat]['missed_turns']++;

            if ($state['players'][$seat]['missed_turns'] >= self::MAX_MISSED_TURNS) {
                return $this->forfeit($state, $state['players'][$seat]['user_id'], $due);
            }

            $moves = $this->legalMoves($state, $seat);
            if ($moves === []) {
                return $this->finish($state, 1 - $seat);
            }

            $state = $this->play($state, $seat, $moves[array_rand($moves)], $due, timedOut: true);
        }

        return $state;
    }

    public function forfeit(array $state, int $userId, CarbonInterface $now): array
    {
        $seat = $this->seat($state, $userId);
        if ($seat === null || $state['phase'] !== 'playing') {
            return $state;
        }

        $state['players'][$seat]['out'] = true;

        return $this->finish($state, 1 - $seat);
    }

    public function view(array $state, int $userId): array
    {
        $seat = $this->seat($state, $userId);

        return $state + [
            'your_seat' => $seat,
            'turn_seconds' => $this->turnSeconds(),
            'scores' => $this->scores($state),
            // The app highlights these; the server still checks every move.
            'legal_moves' => $state['phase'] === 'playing' && $seat === $state['turn'] ? $this->legalMoves($state, $seat) : [],
        ];
    }

    public function result(array $state): ?array
    {
        if ($state['phase'] !== 'finished') {
            return null;
        }

        $scores = $this->scores($state);
        $order = $state['winner'] === 1 ? [1, 0] : [0, 1];

        return [
            'winner' => $state['winner'] === null ? null : $state['players'][$state['winner']]['user_id'],
            'ranking' => array_map(fn ($seat) => ['user_id' => $state['players'][$seat]['user_id'], 'score' => $scores[$seat]], $order),
        ];
    }

    // -------------------------------------------------------------- engine

    private function play(array $state, int $seat, array $move, CarbonInterface $now, bool $timedOut = false): array
    {
        $state = $this->applyMove($state, $seat, $move);
        $state['move_count']++;
        $state['last_move'] = ($state['last_move'] ?? []) + ['seat' => $seat, 'timed_out' => $timedOut, 'number' => $state['move_count']];

        $outcome = $this->outcome($state);
        if ($outcome !== null) {
            return $this->finish($state, $outcome['winner']);
        }

        return $this->stampClock($state, $now);
    }

    private function finish(array $state, ?int $winner): array
    {
        $state['phase'] = 'finished';
        $state['winner'] = $winner;
        $state['draw'] = $winner === null;
        $state['deadline'] = null;

        return $state;
    }

    private function stampClock(array $state, CarbonInterface $now): array
    {
        $state['turn_started_at'] = $now->toISOString();
        $state['deadline'] = $now->copy()->addSeconds($this->turnSeconds())->toISOString();

        return $state;
    }

    protected function seat(array $state, int $userId): ?int
    {
        foreach ($state['players'] as $seat => $player) {
            if ($player['user_id'] === $userId) {
                return $seat;
            }
        }

        return null;
    }
}
