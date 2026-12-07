<?php

namespace App\Services\Games;

use App\Multiplayer\Games\WordRace;

/**
 * Word Race on your own: find the hidden five-letter word in six guesses
 * before the clock runs out. The server keeps the word (the app never sees it
 * until the round is over), marks every guess and keeps the score.
 *
 * State, stored with the round under game_data.race:
 *   word       the answer (never sent while the round is live)
 *   guesses    [{w: word, m: marks}]
 *   solved_s   seconds into the round when it was found, or null
 *   done       found, or out of guesses
 *   score      the round's score so far (final once done)
 */
class SoloWordRace
{
    public const SLUG = 'word-race-solo';
    public const GUESSES = 6;
    public const POINTS_PER_SPARE_GUESS = 150;
    public const POINTS_PER_SECOND_LEFT = 2;

    public static function fresh(): array
    {
        $answers = WordBank::raceAnswers();

        return [
            'word' => $answers[random_int(0, count($answers) - 1)],
            'guesses' => [],
            'solved_s' => null,
            'done' => false,
            'score' => 0,
        ];
    }

    /** What the app may see: everything but the word, until the round is over. */
    public static function view(array $state, bool $over = false): array
    {
        return [
            'length' => strlen($state['word']),
            'max_guesses' => self::GUESSES,
            'guesses' => array_map(fn ($guess) => ['word' => $guess['w'], 'marks' => $guess['m']], $state['guesses']),
            'solved' => $state['solved_s'] !== null,
            'done' => (bool) $state['done'],
            'score' => (int) $state['score'],
        ] + ($state['done'] || $over ? ['word' => $state['word']] : []);
    }

    /**
     * Mark one guess.
     *
     * @return array{outcome: string, marks?: string[]}  outcome: marked | invalid | repeat | done
     */
    public static function guess(array &$state, string $word, int $secondsIn, int $timeLimit): array
    {
        if ($state['done']) {
            return ['outcome' => 'done'];
        }

        $word = strtolower(trim($word));
        if (strlen($word) !== strlen($state['word']) || !ctype_alpha($word) || !WordBank::isWord($word)) {
            return ['outcome' => 'invalid'];
        }
        if (in_array($word, array_column($state['guesses'], 'w'), true)) {
            return ['outcome' => 'repeat'];
        }

        $marks = WordRace::mark($word, $state['word']);
        $state['guesses'][] = ['w' => $word, 'm' => $marks];

        if ($word === $state['word']) {
            $state['solved_s'] = $secondsIn;
            $state['done'] = true;
        } elseif (count($state['guesses']) >= self::GUESSES) {
            $state['done'] = true;
        }

        $state['score'] = self::score($state, $timeLimit);

        return ['outcome' => 'marked', 'marks' => $marks];
    }

    /**
     * Found: 150 for every guess left over, plus 2 for every second left on
     * the clock. Not found: what the closest guess was worth, 20 a letter in
     * place and 5 a letter in the word.
     */
    public static function score(array $state, int $timeLimit): int
    {
        if ($state['solved_s'] !== null) {
            $spare = self::GUESSES - count($state['guesses']) + 1;

            return $spare * self::POINTS_PER_SPARE_GUESS + max(0, $timeLimit - $state['solved_s']) * self::POINTS_PER_SECOND_LEFT;
        }

        $best = 0;
        foreach ($state['guesses'] as $guess) {
            $counts = array_count_values($guess['m']);
            $best = max($best, 20 * ($counts[WordRace::HIT] ?? 0) + 5 * ($counts[WordRace::NEAR] ?? 0));
        }

        return $best;
    }
}
