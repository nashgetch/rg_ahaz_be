<?php

namespace App\Services\Questions;

use App\Models\GeoQuestion;

/**
 * Geo Sprint scoring, kept on the server. Mirrors what the game shows:
 * question points + a small speed bonus, multiplied by the current streak;
 * three wrong answers (or timeouts) end the round.
 */
class GeoSprintRules
{
    public const SECONDS_PER_QUESTION = 5;
    public const SPEED_BONUS_PER_SECOND = 2;
    public const MAX_STRIKES = 3;
    public const STREAK_MULTIPLIERS = [1, 1.2, 1.4, 1.7, 2.0, 2.5, 3.0, 3.5, 4.0, 5.0];

    public static function freshState(): array
    {
        return [
            'score' => 0,
            'answered' => [],
            'correct' => 0,
            'strikes' => 0,
            'streak' => 0,
            'best_streak' => 0,
            'over' => false,
        ];
    }

    /**
     * Record one answer and return the points it earned.
     * The time left comes from the player's device, so it is clamped: at most
     * it is worth a few points, never enough to matter on a leaderboard.
     */
    public static function apply(array &$state, GeoQuestion $question, bool $correct, float $secondsLeft): int
    {
        $state['answered'][] = $question->question_id;
        $points = 0;

        if ($correct) {
            $state['correct']++;
            $state['streak']++;
            $state['best_streak'] = max($state['best_streak'], $state['streak']);

            $secondsLeft = max(0, min(self::SECONDS_PER_QUESTION, $secondsLeft));
            $multiplier = self::STREAK_MULTIPLIERS[min($state['streak'], count(self::STREAK_MULTIPLIERS)) - 1];

            $points = (int) floor(($question->points + floor($secondsLeft * self::SPEED_BONUS_PER_SECOND)) * $multiplier);
            $state['score'] += $points;
        } else {
            $state['strikes']++;
            $state['streak'] = 0;
            $state['over'] = $state['strikes'] >= self::MAX_STRIKES;
        }

        return $points;
    }
}
