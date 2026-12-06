<?php

namespace App\Multiplayer\Games;

use App\Multiplayer\GameRuleException;
use RuntimeException;

/**
 * Closest Wins: everyone estimates a number (a height, a year, a count).
 * Nobody needs to know the exact answer; the nearest guess takes the round.
 */
class ClosestWins extends SimultaneousRoundsGame
{
    private const ROUNDS = 6;
    /** Points by how close you were: nearest first. */
    private const PLACE_POINTS = [100, 60, 40, 25, 15, 10, 5, 5];
    private const EXACT_BONUS = 50;

    public static function slug(): string
    {
        return 'closest-wins';
    }

    protected function answerSeconds(): int
    {
        return 15;
    }

    protected function revealSeconds(): int
    {
        return 5;
    }

    protected function maxRounds(): int
    {
        return self::ROUNDS;
    }

    protected function prepare(array $players): array
    {
        $all = self::bank();
        $keys = (array) array_rand($all, self::ROUNDS);
        shuffle($keys);

        return ['questions' => array_map(fn ($key) => $all[$key], $keys)];
    }

    protected function prompt(array $state, int $round): array
    {
        $question = $state['_secret']['setup']['questions'][$round - 1];

        return [
            'public' => ['question' => $question['question'], 'unit' => $question['unit'] ?? null],
            'answer' => $question['answer'],
        ];
    }

    protected function normalise(array $state, array $payload): mixed
    {
        $guess = $payload['guess'] ?? null;

        if (!is_numeric($guess) || abs((float) $guess) > 1_000_000_000_000) {
            throw new GameRuleException('Enter a number.');
        }

        return (float) $guess;
    }

    protected function scoreRound(array $state, array $answers): array
    {
        $answer = (float) $state['_secret']['answer'];

        $errors = array_map(fn ($given) => abs($given['value'] - $answer), $answers);
        asort($errors);

        // Equal distance earns equal points.
        $points = [];
        $place = -1;
        $previous = null;
        foreach ($errors as $userId => $error) {
            if ($error !== $previous) {
                $place = count($points);
                $previous = $error;
            }
            $points[$userId] = (self::PLACE_POINTS[$place] ?? 5) + ($error == 0.0 ? self::EXACT_BONUS : 0);
        }

        return ['points' => $points, 'reveal' => ['answer' => $answer, 'unit' => $state['prompt']['unit'] ?? null]];
    }

    /** @return array<int, array{question:string, answer:int|float, unit?:string}> */
    public static function bank(): array
    {
        // estimates.json plus any estimates-*.json beside it.
        $questions = [];
        foreach (glob(database_path('data/questions/estimates*.json')) ?: [] as $path) {
            $data = json_decode((string) file_get_contents($path), true);
            $questions = array_merge($questions, is_array($data) ? ($data['questions'] ?? []) : []);
        }

        // One prompt per question text, and only those with a number to find.
        $questions = array_values(array_filter(
            array_column($questions, null, 'question'),
            fn ($question) => is_numeric($question['answer'] ?? null)
        ));

        if (count($questions) < self::ROUNDS) {
            throw new RuntimeException('Closest Wins needs database/data/questions/estimates.json.');
        }

        return $questions;
    }
}
