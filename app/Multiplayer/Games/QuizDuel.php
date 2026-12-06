<?php

namespace App\Multiplayer\Games;

use App\Models\GeoQuestion;
use App\Multiplayer\GameRuleException;
use App\Services\Questions\QuestionPicker;

/**
 * Quiz Duel: everyone gets the same question at the same moment. A correct
 * answer scores, and a faster correct answer scores more.
 */
class QuizDuel extends SimultaneousRoundsGame
{
    private const ROUNDS = 8;
    private const CORRECT_POINTS = 100;
    private const MAX_SPEED_BONUS = 50;

    public static function slug(): string
    {
        return 'quiz-duel';
    }

    protected function answerSeconds(): int
    {
        return 10;
    }

    protected function maxRounds(): int
    {
        return self::ROUNDS;
    }

    protected function prepare(array $players): array
    {
        $ids = app(QuestionPicker::class)->pick(null, self::ROUNDS)->pluck('question_id')->all();

        if (count($ids) < self::ROUNDS) {
            throw new GameRuleException('Not enough questions are available to start a quiz.');
        }

        return ['question_ids' => $ids];
    }

    protected function prompt(array $state, int $round): array
    {
        $question = GeoQuestion::where('question_id', $state['_secret']['setup']['question_ids'][$round - 1])->firstOrFail();

        return [
            'public' => [
                'question' => $question->question,
                'options' => $question->options,
                'category' => $question->category,
                'topic' => $question->topic,
            ],
            'answer' => ['index' => $question->correct_answer, 'explanation' => $question->explanation],
        ];
    }

    protected function normalise(array $state, array $payload): mixed
    {
        $choice = $payload['choice'] ?? null;

        if (!is_int($choice) || $choice < 0 || $choice > 3) {
            throw new GameRuleException('Choose one of the four answers.');
        }

        return $choice;
    }

    protected function scoreRound(array $state, array $answers): array
    {
        $correct = $state['_secret']['answer']['index'];
        $limitMs = $this->answerSeconds() * 1000;
        $points = [];

        foreach ($answers as $userId => $answer) {
            $points[$userId] = $answer['value'] === $correct
                ? self::CORRECT_POINTS + (int) floor(self::MAX_SPEED_BONUS * (1 - $answer['ms'] / $limitMs))
                : 0;
        }

        return [
            'points' => $points,
            'reveal' => ['correct' => $correct, 'explanation' => $state['_secret']['answer']['explanation']],
        ];
    }
}
