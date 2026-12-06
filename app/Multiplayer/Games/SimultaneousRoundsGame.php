<?php

namespace App\Multiplayer\Games;

use App\Multiplayer\Contracts\MultiplayerGame;
use App\Multiplayer\GameRuleException;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Shared engine for games where everyone answers the same prompt at the same
 * time: a prompt is shown, players answer before the clock runs out, the
 * answer is revealed with the points, and the next round begins.
 *
 * A concrete game only says what a prompt is, what a valid answer looks like
 * and how a round is scored.
 *
 * State:
 *   phase     question | reveal | finished
 *   round     1-based
 *   deadline  when the current phase ends (ISO time, server clock)
 *   players   [{user_id, username, score, time_ms, out}]
 *   prompt    what players see this round
 *   answered  user ids who have answered this round
 *   reveal    the round's outcome, shown during the reveal phase
 *   _secret   answers and anything else hidden from players
 */
abstract class SimultaneousRoundsGame implements MultiplayerGame
{
    /** Seconds players have to answer. */
    abstract protected function answerSeconds(): int;

    /** Seconds the result of a round stays on screen. */
    protected function revealSeconds(): int
    {
        return 4;
    }

    /** Most rounds a game can last. */
    abstract protected function maxRounds(): int;

    /** Hidden set-up chosen once at the start (for example which questions). */
    abstract protected function prepare(array $players): array;

    /**
     * The prompt for a round.
     *
     * @return array{public: array, answer: mixed}
     */
    abstract protected function prompt(array $state, int $round): array;

    /**
     * Turn what the player sent into a stored answer.
     *
     * @throws GameRuleException if it is not a valid answer
     */
    abstract protected function normalise(array $state, array $payload): mixed;

    /**
     * Score a finished round.
     *
     * @param  array<int, array{value: mixed, ms: int}>  $answers  keyed by user id
     * @return array{points: array<int,int>, reveal: array}
     */
    abstract protected function scoreRound(array $state, array $answers): array;

    /** Stop before maxRounds (for example "first to three wins"). */
    protected function isDecided(array $state): bool
    {
        return false;
    }

    // ------------------------------------------------------------ contract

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
        $state = [
            'game' => static::slug(),
            'phase' => 'question',
            'round' => 0,
            'rounds' => $this->maxRounds(),
            'players' => array_map(fn ($player) => [
                'user_id' => (int) $player['user_id'],
                'username' => $player['username'],
                'score' => 0,
                'time_ms' => 0,
                'out' => false,
            ], array_values($players)),
            'answered' => [],
            'reveal' => null,
            '_secret' => ['setup' => $this->prepare($players), 'answers' => []],
        ];

        return $this->beginRound($state, 1, $now);
    }

    public function act(array $state, int $userId, string $action, array $payload, CarbonInterface $now): array
    {
        $state = $this->tick($state, $now);

        if ($action !== 'answer') {
            throw new GameRuleException('Unknown action.');
        }
        if ($state['phase'] !== 'question') {
            throw new GameRuleException('This round is already closed.');
        }

        $seat = $this->seat($state, $userId);
        if ($seat === null || $state['players'][$seat]['out']) {
            throw new GameRuleException('You are not playing in this game.');
        }
        if (in_array($userId, $state['answered'], true)) {
            throw new GameRuleException('You have already answered this round.');
        }

        $elapsedMs = (int) max(0, Carbon::parse($state['round_started_at'])->diffInMilliseconds($now));

        $state['_secret']['answers'][$userId] = [
            'value' => $this->normalise($state, $payload),
            'ms' => min($elapsedMs, $this->answerSeconds() * 1000),
        ];
        $state['answered'][] = $userId;

        return $this->everyoneAnswered($state) ? $this->closeRound($state, $now) : $state;
    }

    public function tick(array $state, CarbonInterface $now): array
    {
        // A long absence can leave several phases overdue; settle them all.
        for ($guard = 0; $guard < 50; $guard++) {
            if ($state['phase'] === 'finished' || $now->lt(Carbon::parse($state['deadline']))) {
                break;
            }

            $state = $state['phase'] === 'question'
                ? $this->closeRound($state, Carbon::parse($state['deadline']))
                : $this->afterReveal($state, Carbon::parse($state['deadline']));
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

        if (count($this->activePlayers($state)) <= 1) {
            return $this->finish($state);
        }

        if ($state['phase'] === 'question' && $this->everyoneAnswered($state)) {
            return $this->closeRound($state, $now);
        }

        return $state;
    }

    public function view(array $state, int $userId): array
    {
        $view = $state;
        unset($view['_secret']);

        $own = $state['_secret']['answers'][$userId] ?? null;
        $view['your_answer'] = $own['value'] ?? null;
        $view['you_answered'] = $own !== null;
        $view['answer_seconds'] = $this->answerSeconds();

        return $view;
    }

    public function result(array $state): ?array
    {
        if ($state['phase'] !== 'finished') {
            return null;
        }

        // Still playing beats having left; then score; then the faster player.
        $ranking = $state['players'];
        usort($ranking, fn ($a, $b) => [$a['out'], -$a['score'], $a['time_ms']] <=> [$b['out'], -$b['score'], $b['time_ms']]);

        $top = $ranking[0] ?? null;

        return [
            'winner' => $top && !$top['out'] ? $top['user_id'] : null,
            'ranking' => array_map(fn ($p) => ['user_id' => $p['user_id'], 'score' => $p['score']], $ranking),
        ];
    }

    // -------------------------------------------------------------- engine

    private function beginRound(array $state, int $round, CarbonInterface $now): array
    {
        $prompt = $this->prompt($state, $round);

        $state['phase'] = 'question';
        $state['round'] = $round;
        $state['prompt'] = $prompt['public'];
        $state['answered'] = [];
        $state['reveal'] = null;
        $state['round_started_at'] = $now->toISOString();
        $state['deadline'] = $now->copy()->addSeconds($this->answerSeconds())->toISOString();
        $state['_secret']['answer'] = $prompt['answer'];
        $state['_secret']['answers'] = [];

        return $state;
    }

    private function closeRound(array $state, CarbonInterface $now): array
    {
        $answers = array_filter(
            $state['_secret']['answers'],
            fn ($userId) => ($seat = $this->seat($state, (int) $userId)) !== null && !$state['players'][$seat]['out'],
            ARRAY_FILTER_USE_KEY
        );

        $outcome = $this->scoreRound($state, $answers);

        foreach ($state['players'] as $seat => $player) {
            $userId = $player['user_id'];
            $state['players'][$seat]['score'] += (int) ($outcome['points'][$userId] ?? 0);
            // Not answering costs the full time, so it never wins a tie-break.
            $state['players'][$seat]['time_ms'] += $answers[$userId]['ms'] ?? $this->answerSeconds() * 1000;
        }

        $state['phase'] = 'reveal';
        $state['deadline'] = $now->copy()->addSeconds($this->revealSeconds())->toISOString();
        $state['reveal'] = $outcome['reveal'] + [
            'points' => $outcome['points'],
            'answers' => array_map(fn ($answer) => $answer['value'], $answers),
        ];

        return $state;
    }

    private function afterReveal(array $state, CarbonInterface $now): array
    {
        if ($state['round'] >= $state['rounds'] || $this->isDecided($state)) {
            return $this->finish($state);
        }

        return $this->beginRound($state, $state['round'] + 1, $now);
    }

    private function finish(array $state): array
    {
        $state['phase'] = 'finished';
        $state['deadline'] = null;
        $state['_secret']['answers'] = [];

        return $state;
    }

    private function everyoneAnswered(array $state): bool
    {
        foreach ($this->activePlayers($state) as $player) {
            if (!in_array($player['user_id'], $state['answered'], true)) {
                return false;
            }
        }

        return true;
    }

    protected function activePlayers(array $state): array
    {
        return array_values(array_filter($state['players'], fn ($player) => !$player['out']));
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
