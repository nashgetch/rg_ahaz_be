<?php

namespace App\Multiplayer\Contracts;

use Carbon\CarbonInterface;

/**
 * The rules of one multiplayer game, and nothing else.
 *
 * A game is a pure state machine: it receives the current state and returns
 * the next one. It never touches rooms, tokens, locks, sockets or HTTP; the
 * GameRoomController does all of that the same way for every game. Adding a
 * game to Ahaz means writing one class like this and one screen.
 *
 * State is a plain array stored with the room. Anything a player must not see
 * (answers, hidden cards) lives under keys that view() leaves out.
 */
interface MultiplayerGame
{
    /** The game's slug in the games table. */
    public static function slug(): string;

    public function minPlayers(): int;

    public function maxPlayers(): int;

    /**
     * @param  array<int, array{user_id:int, username:string}>  $players  in seat order
     * @param  array  $options  what the host chose when creating the room (for example a rules variant)
     */
    public function start(array $players, CarbonInterface $now, array $options = []): array;

    /**
     * Apply one player's move.
     *
     * @throws \App\Multiplayer\GameRuleException when the move is not allowed
     */
    public function act(array $state, int $userId, string $action, array $payload, CarbonInterface $now): array;

    /**
     * Advance anything that depends on the clock (a round or turn that ran
     * out). Must return the state unchanged when nothing is due.
     */
    public function tick(array $state, CarbonInterface $now): array;

    /** A player left: the game goes on, or ends, without them. */
    public function forfeit(array $state, int $userId, CarbonInterface $now): array;

    /** What this player is allowed to see right now. */
    public function view(array $state, int $userId): array;

    /**
     * Null while the game is running. When it is over:
     * ['winner' => user id or null, 'ranking' => [['user_id' => .., 'score' => ..], ...] best first]
     */
    public function result(array $state): ?array;
}
