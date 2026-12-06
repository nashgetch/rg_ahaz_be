<?php

namespace App\Services\Games\Replay;

/**
 * Math Sprint Duel: sums against the clock.
 *
 * The server deals the sums, the app plays them in order and sends back, for
 * each one, the answer typed (or a skip) and how long it took. The server works
 * out every answer itself and adds up the score with the rules the game shows:
 * points by difficulty, a streak multiplier, a bonus for a quick answer, three
 * skips, and a streak that a wrong answer or a skip resets.
 *
 * The sums get harder as the player solves more of them, not as time passes, so
 * the deal is three lists, one per level, and both sides take the next unused
 * sum from the level the player has reached. A player who struggles stays on
 * the easy list, exactly as before.
 *
 * Deal:  ['v' => 1, 'tiers' => [level0, level1, level2]], each level a list of
 *        sums [difficulty, form, a, b] or [difficulty, form, a, b, c].
 * Log:   one [answer, milliseconds] per sum, in the order played; answer -1 is
 *        a skip.
 */
class MathSprintReplay implements ReplayedGame
{
    /** Points for a right answer, by the sum's difficulty (easy, medium, hard). */
    private const POINTS = [10, 20, 30];

    private const STREAK_MULTIPLIER = 1.2;

    /** An answer given within this many whole seconds earns half as much again. */
    private const TIME_BONUS_SECONDS = 5;

    private const MAX_SKIPS = 3;

    /** The level changes after this many right answers, twice. */
    private const SOLVED_PER_LEVEL = 10;

    /** The app types at most seven digits. */
    private const MAX_ANSWER = 9999999;

    /** The app shows the result of each sum for this long before the next one. */
    private const GAP_MS = 1500;

    /** Nobody reads a sum and taps a key and "submit" faster than this... */
    private const MIN_ANSWER_MS = 250;

    /** ...plus this for every digit typed. */
    private const MIN_DIGIT_MS = 120;

    /** One tap on "skip". */
    private const MIN_SKIP_MS = 150;

    /** Allowance for timers that fire late and clocks that round. */
    private const SLACK_SECONDS = 3;

    /** No single time in a log is longer than this; more is not a real round. */
    private const MAX_ENTRY_MS = 3600000;

    private const DEFAULT_TIME_LIMIT = 60;

    /** The longest round a deal is sized for, so the deal stays small. */
    private const MAX_TIME_LIMIT = 600;

    // The forms a sum can take.
    private const ADD = 0;        // a + b
    private const SUBTRACT = 1;   // a - b
    private const MULTIPLY = 2;   // a × b
    private const DIVIDE = 3;     // a ÷ b
    private const SUM_TIMES = 4;  // (a + b) × c
    private const TIMES_SUM = 5;  // a × (b + c)

    public static function slug(): string
    {
        return 'math-sprint-duel';
    }

    public function deal(string $seed, array $config): array
    {
        $random = new SeededRandom(SeededRandom::seedFrom($seed, 'math-sprint'));

        // More sums than anyone can get through: even a player who answers
        // every one at the fastest time allowed below runs out of clock first.
        $fastest = self::GAP_MS + self::MIN_ANSWER_MS + self::MIN_DIGIT_MS;
        $most = (int) ceil(($this->timeLimit($config) + self::SLACK_SECONDS) * 1000 / $fastest) + self::MAX_SKIPS + 1;

        $tiers = [];
        foreach ([0, 1, 2] as $tier) {
            // A level is only reached after ten right answers per level below it.
            $count = max(1, $most - $tier * self::SOLVED_PER_LEVEL);
            $sums = [];
            for ($i = 0; $i < $count; $i++) {
                $sums[] = $this->sumFor($tier, $random);
            }
            $tiers[] = $sums;
        }

        return ['v' => 1, 'tiers' => $tiers];
    }

    public function score(array $deal, array $log, int $elapsedSeconds, array $config): int
    {
        $tiers = $deal['tiers'] ?? null;
        if (!is_array($tiers) || count($tiers) !== 3) {
            throw new ReplayRejected('Round has no sums dealt');
        }

        if (!array_is_list($log)) {
            throw new ReplayRejected('Log is not a list');
        }
        if (count($log) > count($tiers[0])) {
            throw new ReplayRejected('More answers than the round has time for');
        }

        // The round cannot have run longer than its limit, nor longer than the
        // server has had it open. The phone's times are held to that.
        $budgetMs = (min($this->timeLimit($config), max(0, $elapsedSeconds)) + self::SLACK_SECONDS) * 1000;

        $score = 0;
        $solved = 0;
        $streak = 0;
        $skips = 0;
        $clockMs = 0;
        $used = [0, 0, 0];
        $timeUp = false;

        foreach ($log as $entry) {
            if (!is_array($entry) || !array_is_list($entry) || count($entry) !== 2 || !is_int($entry[0]) || !is_int($entry[1])) {
                throw new ReplayRejected('Malformed log entry');
            }
            [$given, $ms] = $entry;
            if ($given < -1 || $given > self::MAX_ANSWER || $ms < 0 || $ms > self::MAX_ENTRY_MS) {
                throw new ReplayRejected('Log entry out of range');
            }

            // Whatever comes after the clock ran out was not played in the
            // round. It is left out rather than held against the player: a
            // phone whose clock jumped should lose those answers, not the round.
            if ($timeUp) {
                continue;
            }

            $skipped = $given === -1;

            // A time shorter than a person needs is counted as the shortest a
            // person could manage, so a script cannot fit in more sums than a
            // very fast player.
            $least = $skipped ? self::MIN_SKIP_MS : self::MIN_ANSWER_MS + self::MIN_DIGIT_MS * strlen((string) $given);
            $clockMs += max($ms, $least);
            if ($clockMs > $budgetMs) {
                $timeUp = true;
                continue;
            }

            // The next unused sum of the level the player has reached.
            $tier = min(2, intdiv($solved, self::SOLVED_PER_LEVEL));
            $sum = $tiers[$tier][$used[$tier]] ?? null;
            if (!is_array($sum)) {
                throw new ReplayRejected('Answer to a sum that was never dealt');
            }
            $used[$tier]++;

            if ($skipped) {
                if (++$skips > self::MAX_SKIPS) {
                    throw new ReplayRejected('More skips than the game allows');
                }
                $streak = 0;
            } elseif ($given === $this->answerTo($sum)) {
                $points = self::POINTS[$sum[0]] ?? 0;
                if ($streak >= 3) {
                    $points = (int) floor($points * pow(self::STREAK_MULTIPLIER, intdiv($streak, 3)));
                }
                if (intdiv($ms, 1000) <= self::TIME_BONUS_SECONDS) {
                    $points = (int) floor($points * 1.5);
                }
                $score += $points;
                $streak++;
                $solved++;
            } else {
                $streak = 0;
            }

            // The result stays on screen before the next sum appears.
            $clockMs += self::GAP_MS;
        }

        return $score;
    }

    /** The right answer to a dealt sum. */
    public function answerTo(array $sum): int
    {
        [, $form, $a, $b] = $sum;
        $c = $sum[4] ?? 0;

        return match ($form) {
            self::ADD => $a + $b,
            self::SUBTRACT => $a - $b,
            self::MULTIPLY => $a * $b,
            self::DIVIDE => intdiv($a, $b),
            self::SUM_TIMES => ($a + $b) * $c,
            self::TIMES_SUM => $a * ($b + $c),
            default => throw new ReplayRejected('Unknown sum'),
        };
    }

    private function timeLimit(array $config): int
    {
        $limit = (int) ($config['time_limit'] ?? self::DEFAULT_TIME_LIMIT);

        return $limit > 0 ? min($limit, self::MAX_TIME_LIMIT) : self::DEFAULT_TIME_LIMIT;
    }

    /** One sum for a level: the mix of difficulties the game has always used. */
    private function sumFor(int $tier, SeededRandom $random): array
    {
        if ($tier === 0) {
            return $this->easy($random);
        }

        $roll = $random->next();
        if ($tier === 1) {
            return $roll > 0.3 ? $this->medium($random) : $this->easy($random);
        }

        if ($roll > 0.6) {
            return $this->hard($random);
        }

        return $roll > 0.3 ? $this->medium($random) : $this->easy($random);
    }

    private function easy(SeededRandom $random): array
    {
        switch ($random->int(3)) {
            case 0:
                return [0, self::ADD, $random->between(1, 100), $random->between(1, 100)];
            case 1:
                $a = $random->between(50, 149);

                return [0, self::SUBTRACT, $a, $random->between(1, $a)];
            default:
                return [0, self::MULTIPLY, $random->between(1, 12), $random->between(1, 12)];
        }
    }

    private function medium(SeededRandom $random): array
    {
        switch ($random->int(4)) {
            case 0:
                return [1, self::ADD, $random->between(100, 599), $random->between(100, 599)];
            case 1:
                $a = $random->between(200, 699);

                return [1, self::SUBTRACT, $a, $random->between(1, $a)];
            case 2:
                return [1, self::MULTIPLY, $random->between(10, 34), $random->between(10, 34)];
            default:
                // Built from the answer so it always divides exactly.
                $answer = $random->between(10, 59);
                $b = $random->between(2, 21);

                return [1, self::DIVIDE, $answer * $b, $b];
        }
    }

    private function hard(SeededRandom $random): array
    {
        switch ($random->int(3)) {
            case 0:
                $a = $random->between(5, 24);
                $b = $random->between(5, 24);
                $c = $random->between(2, 11);

                return [2, $random->next() > 0.5 ? self::SUM_TIMES : self::TIMES_SUM, $a, $b, $c];
            case 1:
                if ($random->next() > 0.5) {
                    return [2, self::MULTIPLY, $random->between(50, 249), $random->between(50, 249)];
                }
                $answer = $random->between(50, 149);
                $divisor = $random->between(10, 39);

                return [2, self::DIVIDE, $answer * $divisor, $divisor];
            default:
                $answer = $random->between(25, 224);
                $divisor = $random->between(15, 64);

                return [2, self::DIVIDE, $answer * $divisor, $divisor];
        }
    }
}
