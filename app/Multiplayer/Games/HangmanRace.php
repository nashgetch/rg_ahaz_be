<?php

namespace App\Multiplayer\Games;

use App\Multiplayer\Contracts\MultiplayerGame;
use App\Multiplayer\GameRuleException;
use App\Services\Games\WordBank;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Hangman Race: up to eight players guess letters of the same hidden word at
 * the same time, each on their own gallows. Six wrong letters and you are out
 * of guesses. Players see how far the others have got (letters found, misses
 * used), never which letters.
 *
 * The first to complete the word wins; the rest then get a short last stretch
 * to finish for a place.
 *
 * State:
 *   phase      playing | finished
 *   deadline   when the game ends (ISO time, server clock)
 *   length     letters in the word
 *   players    [{user_id, username, out, letters: [], misses, found, solved_ms, done}]
 *   first      user id of whoever finished first
 *   word       the answer, shown only once the game is over
 *   _secret    the answer while the game runs
 */
class HangmanRace implements MultiplayerGame
{
    public const MISSES = 6;
    public const SECONDS = 180;
    public const LAST_STRETCH = 30;
    public const MIN_LENGTH = 5;
    public const MAX_LENGTH = 9;

    public static function slug(): string
    {
        return 'hangman-race';
    }

    public function minPlayers(): int
    {
        return 2;
    }

    public function maxPlayers(): int
    {
        return 8;
    }

    public function start(array $players, CarbonInterface $now, array $options = []): array
    {
        $words = WordBank::common(self::MIN_LENGTH, self::MAX_LENGTH);
        if ($words === []) {
            throw new GameRuleException('Hangman Race has no words to play with.');
        }
        $word = $words[random_int(0, count($words) - 1)];

        return [
            'game' => self::slug(),
            'phase' => 'playing',
            'length' => strlen($word),
            'max_misses' => self::MISSES,
            'started_at' => $now->toISOString(),
            'deadline' => $now->copy()->addSeconds(self::SECONDS)->toISOString(),
            'seconds' => self::SECONDS,
            'first' => null,
            'word' => null,
            'players' => array_map(fn ($player) => [
                'user_id' => (int) $player['user_id'],
                'username' => $player['username'],
                'out' => false,
                'letters' => [],
                'misses' => 0,
                'found' => 0,
                'solved_ms' => null,
                'done' => false,
            ], array_values($players)),
            '_secret' => ['word' => $word],
        ];
    }

    public function act(array $state, int $userId, string $action, array $payload, CarbonInterface $now): array
    {
        $state = $this->tick($state, $now);

        if ($action !== 'guess') {
            throw new GameRuleException('Unknown action.');
        }
        if ($state['phase'] !== 'playing') {
            throw new GameRuleException('The race is over.');
        }

        $seat = $this->seat($state, $userId);
        if ($seat === null || $state['players'][$seat]['out']) {
            throw new GameRuleException('You are not playing in this game.');
        }
        if ($state['players'][$seat]['done']) {
            throw new GameRuleException('You have finished this word.');
        }

        $letter = strtolower(trim((string) ($payload['letter'] ?? '')));
        if (strlen($letter) !== 1 || !ctype_alpha($letter)) {
            throw new GameRuleException('Choose a letter.');
        }

        $player = &$state['players'][$seat];
        if (in_array($letter, $player['letters'], true)) {
            throw new GameRuleException('You have already tried that letter.');
        }

        $word = $state['_secret']['word'];
        $player['letters'][] = $letter;

        if (str_contains($word, $letter)) {
            $player['found'] = $this->revealed($word, $player['letters']);
            if ($player['found'] === strlen($word)) {
                $player['solved_ms'] = (int) max(0, Carbon::parse($state['started_at'])->diffInMilliseconds($now));
                $player['done'] = true;

                if ($state['first'] === null) {
                    $state['first'] = $userId;
                    $lastCall = $now->copy()->addSeconds(self::LAST_STRETCH);
                    if ($lastCall->lt(Carbon::parse($state['deadline']))) {
                        $state['deadline'] = $lastCall->toISOString();
                    }
                }
            }
        } else {
            $player['misses']++;
            if ($player['misses'] >= self::MISSES) {
                $player['done'] = true;
            }
        }
        unset($player);

        return $this->everyoneDone($state) ? $this->finish($state) : $state;
    }

    public function tick(array $state, CarbonInterface $now): array
    {
        if ($state['phase'] === 'playing' && $now->gte(Carbon::parse($state['deadline']))) {
            return $this->finish($state);
        }

        return $state;
    }

    public function forfeit(array $state, int $userId, CarbonInterface $now): array
    {
        $seat = $this->seat($state, $userId);
        if ($seat === null || $state['phase'] === 'finished') {
            return $state;
        }

        $state['players'][$seat]['out'] = true;
        $state['players'][$seat]['done'] = true;

        $staying = array_filter($state['players'], fn ($player) => !$player['out']);

        return count($staying) <= 1 || $this->everyoneDone($state) ? $this->finish($state) : $state;
    }

    public function view(array $state, int $userId): array
    {
        $view = $state;
        unset($view['_secret']);
        $word = $state['_secret']['word'];

        foreach ($view['players'] as &$player) {
            $mine = $player['user_id'] === $userId;

            // Your own word as far as you have found it; nobody sees another's letters.
            if ($mine || $state['phase'] === 'finished') {
                $player['pattern'] = array_map(
                    fn ($letter) => in_array($letter, $player['letters'], true) || $state['phase'] === 'finished' ? $letter : null,
                    str_split($word)
                );
            }
            if (!$mine && $state['phase'] !== 'finished') {
                unset($player['letters']);
            }
        }
        unset($player);

        return $view;
    }

    public function result(array $state): ?array
    {
        if ($state['phase'] !== 'finished') {
            return null;
        }

        $ranking = $state['players'];
        usort($ranking, fn ($a, $b) => $this->rankKey($a) <=> $this->rankKey($b));

        $top = $ranking[0] ?? null;
        $solvers = array_filter($state['players'], fn ($player) => $player['solved_ms'] !== null && !$player['out']);
        $staying = array_values(array_filter($state['players'], fn ($player) => !$player['out']));

        $winner = match (true) {
            $solvers !== [] => $top['user_id'],
            count($staying) === 1 && count($state['players']) > 1 => $staying[0]['user_id'],
            default => null,
        };

        if ($winner !== null && $top['user_id'] !== $winner) {
            usort($ranking, fn ($a, $b) => ($b['user_id'] === $winner) <=> ($a['user_id'] === $winner));
        }

        return [
            'winner' => $winner,
            'ranking' => array_map(fn ($player) => ['user_id' => $player['user_id'], 'score' => $this->score($player)], $ranking),
        ];
    }

    // -------------------------------------------------------------- rules

    /** How many of the word's letters (counting repeats) these guesses uncover. */
    private function revealed(string $word, array $letters): int
    {
        return count(array_filter(str_split($word), fn ($letter) => in_array($letter, $letters, true)));
    }

    /** Finished beats not; then the faster finisher; then more letters found; then fewer misses. */
    private function rankKey(array $player): array
    {
        return [$player['out'], $player['solved_ms'] === null, $player['solved_ms'] ?? 0, -$player['found'], $player['misses']];
    }

    /** Finishers score from 1000 down by the second; the rest 20 a letter found. */
    private function score(array $player): int
    {
        if ($player['solved_ms'] !== null) {
            return max(500, 1000 - intdiv($player['solved_ms'], 1000));
        }

        return $player['found'] * 20;
    }

    private function everyoneDone(array $state): bool
    {
        foreach ($state['players'] as $player) {
            if (!$player['out'] && !$player['done']) {
                return false;
            }
        }

        return true;
    }

    private function finish(array $state): array
    {
        $state['phase'] = 'finished';
        $state['deadline'] = null;
        $state['word'] = $state['_secret']['word'];

        return $state;
    }

    private function seat(array $state, int $userId): ?int
    {
        foreach ($state['players'] as $seat => $player) {
            if ($player['user_id'] === $userId) {
                return $seat;
            }
        }

        return null;
    }
}
