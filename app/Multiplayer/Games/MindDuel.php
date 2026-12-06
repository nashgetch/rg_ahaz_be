<?php

namespace App\Multiplayer\Games;

use App\Multiplayer\GameRuleException;

/**
 * Mind Duel: a head-to-head reading game. Both players secretly pick rock,
 * paper or scissors; first to three round wins takes the duel.
 */
class MindDuel extends SimultaneousRoundsGame
{
    private const WINS_NEEDED = 3;
    private const BEATS = ['rock' => 'scissors', 'paper' => 'rock', 'scissors' => 'paper'];

    public static function slug(): string
    {
        return 'mind-duel';
    }

    public function maxPlayers(): int
    {
        return 2;
    }

    protected function answerSeconds(): int
    {
        return 8;
    }

    protected function revealSeconds(): int
    {
        return 3;
    }

    /** Draws do not count, so allow room for a few. */
    protected function maxRounds(): int
    {
        return 12;
    }

    protected function prepare(array $players): array
    {
        return [];
    }

    protected function prompt(array $state, int $round): array
    {
        return ['public' => ['choices' => array_keys(self::BEATS), 'wins_needed' => self::WINS_NEEDED], 'answer' => null];
    }

    protected function normalise(array $state, array $payload): mixed
    {
        $choice = $payload['choice'] ?? null;

        if (!is_string($choice) || !isset(self::BEATS[$choice])) {
            throw new GameRuleException('Choose rock, paper or scissors.');
        }

        return $choice;
    }

    protected function scoreRound(array $state, array $answers): array
    {
        $players = array_column($this->activePlayers($state), 'user_id');
        [$first, $second] = [$players[0] ?? null, $players[1] ?? null];
        $a = $answers[$first]['value'] ?? null;
        $b = $answers[$second]['value'] ?? null;

        // Not choosing in time loses the round to a player who did.
        $winner = match (true) {
            $a === $b => null,
            $b === null => $first,
            $a === null => $second,
            self::BEATS[$a] === $b => $first,
            default => $second,
        };

        return [
            'points' => $winner !== null ? [$winner => 1] : [],
            'reveal' => ['round_winner' => $winner],
        ];
    }

    protected function isDecided(array $state): bool
    {
        foreach ($state['players'] as $player) {
            if ($player['score'] >= self::WINS_NEEDED) {
                return true;
            }
        }

        return false;
    }
}
