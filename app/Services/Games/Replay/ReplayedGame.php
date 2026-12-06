<?php

namespace App\Services\Games\Replay;

/**
 * A solo game whose score the server works out for itself.
 *
 * At the start the server deals what the round is played with (the sums, the
 * sequence, the pictures, or the seed the tiles come from). The app plays
 * without calling the server again, and at the end sends a log of what the
 * player did. The server replays that log against its own deal and its own
 * clock, and the score it arrives at is the score. Whatever number the app
 * sends is ignored.
 *
 * One request at the start, one at the end: nothing is added while playing.
 */
interface ReplayedGame
{
    /** The game's slug in the games table. */
    public static function slug(): string;

    /**
     * What this round is played with. Stored with the round and sent to the app.
     * Keep it small: it travels in the start response.
     *
     * @param  string  $seed    the round's secret seed (64 hex characters)
     * @param  array   $config  the game's config column
     */
    public function deal(string $seed, array $config): array;

    /**
     * Replay the app's log and return the score.
     *
     * @param  array  $deal            what deal() returned for this round
     * @param  array  $log             what the app sent; never trusted, always checked
     * @param  int    $elapsedSeconds  time since the round started, by the server's clock
     * @param  array  $config          the game's config column
     *
     * @throws ReplayRejected when the log could not have come from real play
     */
    public function score(array $deal, array $log, int $elapsedSeconds, array $config): int;
}
