<?php

namespace App\Services\Games\Replay;

/**
 * Pixel Reveal, scored on the server.
 *
 * A hidden picture sharpens over a few seconds and the player picks what it is
 * from four answers; the sooner, the more it pays. The server deals the order
 * of the pictures and the four answers under each one, so the app cannot choose
 * easy ones. The app logs which answers were tapped on each picture and when;
 * the server works out right and wrong and adds up the points itself.
 *
 * The numbers below are the ones in components/games/PixelReveal.vue. The app
 * does not read them from the game's config, so neither does the server: the
 * two must agree, and the component is what the player sees.
 *
 * Pictures are named by their place in pixel_reveal_items.php, which mirrors
 * the app's own list. The names and emoji stay in the app.
 */
class PixelRevealReplay implements ReplayedGame
{
    private const POINTS_START = 1000;
    private const POINTS_FLOOR = 200;
    /** The points on offer fall from start to floor over this long. */
    private const DRAIN_MS = 9000;
    /** No picture is ever worth less than this, however many wrong answers. */
    private const POINTS_MIN = 50;
    private const STREAK_STEP = 50;
    private const STREAK_MAX = 4;

    private const OPTIONS = 4;
    /** The most pictures one round shows. Keeps the best possible score inside the plausibility limit. */
    private const MAX_PICTURES = 96;

    // What the game costs in time, at the very least (milliseconds).
    private const MIN_PICK_MS = 150;    // nobody sees a new picture and taps sooner; the app counts an earlier tap as this
    private const FREEZE_MS = 1400;     // the answers are held 1500 after a wrong one; a little under, for timers and rounding
    private const RIGHT_MS = 1200;      // the sharp picture stays this long before the next one
    private const SLACK_MS = 5000;      // whole-second clocks and a slow phone, in the player's favour

    /** A time longer than this is a broken log, not a slow player. */
    private const LONGEST_MS = 3_600_000;

    public static function slug(): string
    {
        return 'pixel-reveal';
    }

    /**
     * Every picture once, in the order they will be shown, each with its four
     * answers in the order they are laid out. The three wrong answers come from
     * the picture's own category, as in the game before.
     *
     * ['v' => 1, 'r' => [[picture, answer, answer, answer, answer], ...]]
     *
     * All the pictures are dealt, though a round shows 96 at most: the spare
     * ones stand in for any the phone cannot draw.
     */
    public function deal(string $seed, array $config): array
    {
        $random = new SeededRandom(SeededRandom::seedFrom($seed, self::slug()));

        $categories = array_map(fn (string $id) => strstr($id, ':', true), self::items());
        $all = array_keys($categories);

        $rounds = [];
        foreach ($random->shuffle($all) as $picture) {
            $others = array_values(array_filter($all, fn (int $i) => $i !== $picture));
            $sameKind = $random->shuffle(array_values(array_filter($others, fn (int $i) => $categories[$i] === $categories[$picture])));
            $rest = $random->shuffle(array_values(array_filter($others, fn (int $i) => $categories[$i] !== $categories[$picture])));
            $wrong = array_slice([...$sameKind, ...$rest], 0, self::OPTIONS - 1);

            $rounds[] = [$picture, ...$random->shuffle([$picture, ...$wrong])];
        }

        return ['v' => 1, 'r' => $rounds];
    }

    /**
     * The log has one entry for each dealt picture the app got to, in order:
     *
     *   0                          the phone could not draw it; nothing happens
     *   [answer, ms, answer, ms…]  each tap: which of the four answers (0 to 3)
     *                              and how long after the picture appeared
     *
     * A picture is over at the right answer. A picture with no right answer was
     * left (the clock ran out, the player gave up, or the app was reloaded): it
     * pays nothing and ends the streak.
     */
    public function score(array $deal, array $log, int $elapsedSeconds, array $config): int
    {
        $rounds = $deal['r'] ?? null;
        if (!is_array($rounds) || !array_is_list($rounds)) {
            throw new ReplayRejected('Round has no pictures dealt');
        }
        if (!array_is_list($log)) {
            throw new ReplayRejected('Log is not a list');
        }
        if (count($log) > count($rounds)) {
            throw new ReplayRejected('More pictures answered than were dealt');
        }

        // The round's own clock, as the start response gave it to the app.
        $timeLimit = max(10, (int) ($config['time_limit'] ?? 300));

        // Nothing can have happened after the server's clock says the round was
        // sent in, nor after the round's own clock ran out.
        $serverBudget = max(0, $elapsedSeconds) * 1000 + self::SLACK_MS;
        $clockBudget = $timeLimit * 1000 + self::SLACK_MS;

        $score = 0;
        $streak = 0;
        $shown = 0;

        // Two running clocks. $at adds up the times as logged. $counted adds
        // them up with each picture cut off at the drain: past it a longer
        // time earns nothing, and a phone that slept in the middle of a picture
        // reports a long time honestly without having used the round's clock.
        $at = 0;
        $counted = 0;
        $outOfTime = false;

        foreach ($log as $index => $entry) {
            if ($entry === 0) {
                continue;
            }
            if (!is_array($entry) || !array_is_list($entry) || count($entry) % 2 !== 0 || count($entry) > self::OPTIONS * 2) {
                throw new ReplayRejected("Picture {$index}: entry is not a list of taps");
            }
            if (++$shown > self::MAX_PICTURES) {
                throw new ReplayRejected('More pictures than a round shows');
            }

            $row = $rounds[$index] ?? null;
            if (!is_array($row) || count($row) !== self::OPTIONS + 1) {
                throw new ReplayRejected("Picture {$index}: was never dealt");
            }
            $answer = array_search($row[0], array_slice($row, 1), true);

            $tapped = [];
            $time = 0;
            $earliest = self::MIN_PICK_MS;
            $right = false;

            foreach (array_chunk($entry, 2) as [$option, $ms]) {
                if (!is_int($option) || $option < 0 || $option >= self::OPTIONS) {
                    throw new ReplayRejected("Picture {$index}: no such answer");
                }
                if (!is_int($ms) || $ms < 0 || $ms > self::LONGEST_MS) {
                    throw new ReplayRejected("Picture {$index}: time is not a sensible number");
                }
                if ($right) {
                    throw new ReplayRejected("Picture {$index}: a tap after the right answer");
                }
                if (in_array($option, $tapped, true)) {
                    throw new ReplayRejected("Picture {$index}: the same answer tapped twice");
                }
                $tapped[] = $option;

                // A tap cannot come before the picture was seen, nor while the
                // answers were held after a wrong one. A time that claims so is
                // moved to the earliest it could have been, which only lowers
                // what the picture pays.
                $time = max($ms, $earliest);
                $earliest = $time + self::FREEZE_MS;
                $right = $option === $answer;
            }

            if (!$right) {
                // Left unanswered. Only the last picture of an unbroken round
                // ends this way, but a reloaded round leaves one behind too.
                $streak = 0;
                $at += $time;
                $counted += min($time, self::DRAIN_MS);

                continue;
            }

            $at += $time;
            $counted += min($time, self::DRAIN_MS);

            // Once one answer falls outside the time there was, so does every later one.
            $outOfTime = $outOfTime || $at > $serverBudget || $counted > $clockBudget;

            $at += self::RIGHT_MS;
            $counted += self::RIGHT_MS;

            if ($outOfTime) {
                continue;
            }

            $wrong = count($tapped) - 1;
            $firstTry = $wrong === 0;

            $score += self::offer($time, $wrong) + ($firstTry ? min($streak, self::STREAK_MAX) * self::STREAK_STEP : 0);
            $streak = $firstTry ? $streak + 1 : 0;
        }

        return $score;
    }

    /**
     * What a right answer pays, before any streak bonus: 1000 draining to 200
     * over nine seconds, halved for each wrong answer, to the nearest ten.
     * Written step for step like the app's sum so the two round the same way.
     */
    public static function offer(int $ms, int $wrong): int
    {
        $drained = self::POINTS_START - (self::POINTS_START - self::POINTS_FLOOR) * min(1, $ms / self::DRAIN_MS);
        $cut = $drained * (0.5 ** $wrong);

        return (int) max(self::POINTS_MIN, floor($cut / 10 + 0.5) * 10);
    }

    /** @return array<int, string> picture ids, in the app's order */
    public static function items(): array
    {
        static $items;

        return $items ??= require __DIR__ . '/pixel_reveal_items.php';
    }
}
