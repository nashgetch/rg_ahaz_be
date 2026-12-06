<?php

namespace App\Multiplayer\Games;

use App\Multiplayer\Contracts\MultiplayerGame;
use App\Multiplayer\GameRuleException;
use App\Services\Games\WordBank;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Word Race: up to eight players hunt the same hidden five-letter word at the
 * same time. Everyone has six guesses; each guess is marked letter by letter
 * (right place, wrong place, not in the word). Players see how far the others
 * have got, as colours only, never their letters.
 *
 * The first to find the word wins. Once somebody has, the rest get a short
 * last stretch to finish for second and third place.
 *
 * State:
 *   phase      playing | finished
 *   deadline   when the game ends (ISO time, server clock)
 *   players    [{user_id, username, out, guesses: [{word, marks}], solved_ms, done}]
 *   first      user id of whoever found the word first
 *   word       the answer, shown only once the game is over
 *   _secret    the answer while the game runs
 */
class WordRace implements MultiplayerGame
{
    public const LENGTH = 5;
    public const GUESSES = 6;
    /** Seconds the whole race may last. */
    public const SECONDS = 240;
    /** Seconds left to everyone else once the word has been found. */
    public const LAST_STRETCH = 30;

    public const HIT = 'hit';
    public const NEAR = 'near';
    public const MISS = 'miss';

    public static function slug(): string
    {
        return 'word-race';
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
        $answers = WordBank::raceAnswers();

        if ($answers === []) {
            throw new GameRuleException('Word Race has no words to play with.');
        }

        return [
            'game' => self::slug(),
            'phase' => 'playing',
            'length' => self::LENGTH,
            'max_guesses' => self::GUESSES,
            'started_at' => $now->toISOString(),
            'deadline' => $now->copy()->addSeconds(self::SECONDS)->toISOString(),
            'seconds' => self::SECONDS,
            'first' => null,
            'word' => null,
            'players' => array_map(fn ($player) => [
                'user_id' => (int) $player['user_id'],
                'username' => $player['username'],
                'out' => false,
                'guesses' => [],
                'solved_ms' => null,
                'done' => false,
            ], array_values($players)),
            '_secret' => ['word' => $answers[random_int(0, count($answers) - 1)]],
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
            throw new GameRuleException('You have no guesses left.');
        }

        $guess = strtolower(trim((string) ($payload['word'] ?? '')));
        if (strlen($guess) !== self::LENGTH || !ctype_alpha($guess)) {
            throw new GameRuleException('Type a five-letter word.');
        }
        if (!WordBank::isWord($guess)) {
            throw new GameRuleException('That is not a word we know.');
        }
        if (in_array($guess, array_column($state['players'][$seat]['guesses'], 'word'), true)) {
            throw new GameRuleException('You have already tried that word.');
        }

        $answer = $state['_secret']['word'];
        $player = &$state['players'][$seat];
        $player['guesses'][] = ['word' => $guess, 'marks' => self::mark($guess, $answer)];

        if ($guess === $answer) {
            $player['solved_ms'] = (int) max(0, Carbon::parse($state['started_at'])->diffInMilliseconds($now));
            $player['done'] = true;

            if ($state['first'] === null) {
                $state['first'] = $userId;
                // The winner is known: the rest race the clock for a place.
                $lastCall = $now->copy()->addSeconds(self::LAST_STRETCH);
                if ($lastCall->lt(Carbon::parse($state['deadline']))) {
                    $state['deadline'] = $lastCall->toISOString();
                }
            }
        } elseif (count($player['guesses']) >= self::GUESSES) {
            $player['done'] = true;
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

        // While the race runs, other players' letters stay hidden: colours only.
        if ($state['phase'] !== 'finished') {
            foreach ($view['players'] as &$player) {
                if ($player['user_id'] !== $userId) {
                    $player['guesses'] = array_map(fn ($guess) => ['marks' => $guess['marks']], $player['guesses']);
                }
            }
            unset($player);
        }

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
        $staying = array_filter($state['players'], fn ($player) => !$player['out']);

        // Finding the word wins. If the others walked away, the one who stayed wins.
        // If nobody found it, nobody wins.
        $winner = match (true) {
            $solvers !== [] => $top['user_id'],
            count($staying) === 1 && count($state['players']) > 1 => array_values($staying)[0]['user_id'],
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

    /**
     * Mark a guess against the answer, one mark per letter. A letter is only
     * marked as many times as the answer holds it: guessing LLAMA against
     * HELLO lights one L in place and one out of place, not both as "near".
     *
     * @return string[]
     */
    public static function mark(string $guess, string $answer): array
    {
        $marks = array_fill(0, strlen($guess), self::MISS);
        $spare = [];

        foreach (str_split($answer) as $i => $letter) {
            if (($guess[$i] ?? null) === $letter) {
                $marks[$i] = self::HIT;
            } else {
                $spare[$letter] = ($spare[$letter] ?? 0) + 1;
            }
        }

        foreach (str_split($guess) as $i => $letter) {
            if ($marks[$i] !== self::HIT && ($spare[$letter] ?? 0) > 0) {
                $marks[$i] = self::NEAR;
                $spare[$letter]--;
            }
        }

        return $marks;
    }

    /** Found it beats not found; then the faster finder; then whoever got closest. */
    private function rankKey(array $player): array
    {
        return [
            $player['out'],
            $player['solved_ms'] === null,
            $player['solved_ms'] ?? 0,
            -$this->closest($player),
        ];
    }

    /**
     * For the result table: finders score from 1000 down by the second, so a
     * faster finder always scores more; the rest score for letters placed.
     */
    private function score(array $player): int
    {
        if ($player['solved_ms'] !== null) {
            return max(500, 1000 - intdiv($player['solved_ms'], 1000));
        }

        return $this->closest($player);
    }

    /** The best any single guess did: 20 a letter in place, 5 a letter out of place. */
    private function closest(array $player): int
    {
        $best = 0;
        foreach ($player['guesses'] as $guess) {
            $counts = array_count_values($guess['marks']);
            $best = max($best, 20 * ($counts[self::HIT] ?? 0) + 5 * ($counts[self::NEAR] ?? 0));
        }

        return $best;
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
