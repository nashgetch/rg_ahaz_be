<?php

namespace App\Services\Games\Replay;

/**
 * Rapid Recall, scored on the server.
 *
 * The game shows a sequence of items (colours, numbers, symbols), the player
 * taps it back, and each level is one item longer. Every try, right or wrong,
 * is a new sequence, so the server deals one sequence for every try a round
 * can have. The app logs what the player tapped on each try; the server checks
 * each try against the sequence it dealt and adds up the points itself.
 *
 * The numbers below are the ones in components/games/RapidRecall.vue. The app
 * does not read them from the game's config, so neither does the server: the
 * two must agree, and the component is what the player sees.
 */
class RapidRecallReplay implements ReplayedGame
{
    private const INITIAL_LENGTH = 3;
    private const MAX_LENGTH = 15;
    private const LIVES = 3;
    private const BASE_POINTS = 100;

    /** 7 colours, 9 numbers and 9 symbols; the app holds the same list in the same order. */
    private const ITEM_COUNT = 25;

    /** Levels 1 to 13 show 3 to 15 items. */
    private const MAX_LEVEL = self::MAX_LENGTH - self::INITIAL_LENGTH + 1;

    /** Every level once, plus the two wrong tries a player can survive. */
    private const MAX_TRIES = self::MAX_LEVEL + self::LIVES - 1;

    /** The longest sequence plus its four decoys: all the app ever needs of one shuffle. */
    private const DEALT_PER_TRY = self::MAX_LENGTH + 4;

    // What one try costs in time, at the very least (seconds).
    private const READY_SECONDS = 3.0;      // the 3-2-1 count before a sequence
    private const SHOW_SECONDS = 1.5;       // each item is on screen this long
    private const TAP_SECONDS = 0.1;        // nobody taps a different button faster than this
    private const FEEDBACK_SECONDS = 2.0;   // the verdict stays up before the next try
    private const SLACK_SECONDS = 3.0;      // whole-second clocks and rounding, in the player's favour

    public static function slug(): string
    {
        return 'rapid-recall';
    }

    /**
     * One shuffle of the items for each try. On a try at a level that shows n
     * items, the first n are the sequence and the next few are the decoys
     * offered beside it, so a sequence never repeats an item and a decoy is
     * never in the sequence, as in the game before.
     *
     * ['v' => 1, 'seqs' => [[item, item, ... 19 of them], ... 15 of them]]
     */
    public function deal(string $seed, array $config): array
    {
        $random = new SeededRandom(SeededRandom::seedFrom($seed, self::slug()));

        $seqs = [];
        for ($try = 0; $try < self::MAX_TRIES; $try++) {
            $seqs[] = array_slice($random->shuffle(range(0, self::ITEM_COUNT - 1)), 0, self::DEALT_PER_TRY);
        }

        return ['v' => 1, 'seqs' => $seqs];
    }

    /**
     * The log is one entry per finished try, in order: the items the player
     * had picked when the last one went in, e.g. [[4, 17, 9], [2, 0, 21, 8]].
     * A try the player gave up on halfway is not in the log and scores nothing.
     */
    public function score(array $deal, array $log, int $elapsedSeconds, array $config): int
    {
        $seqs = $deal['seqs'] ?? null;
        if (!is_array($seqs)) {
            throw new ReplayRejected('The round has no sequences dealt');
        }

        if (!array_is_list($log)) {
            throw new ReplayRejected('The log is not a list of tries');
        }
        if (count($log) > self::MAX_TRIES || count($log) > count($seqs)) {
            throw new ReplayRejected('More tries than a round can have');
        }

        $score = 0;
        $level = 1;
        $lives = self::LIVES;
        $streak = 0;
        $leastSeconds = 0.0;

        foreach ($log as $try => $picked) {
            // The game stops at the last life or after the last level.
            if ($lives <= 0 || $level > self::MAX_LEVEL) {
                throw new ReplayRejected('A try after the game had ended');
            }

            $length = self::INITIAL_LENGTH + $level - 1;
            $dealt = $seqs[$try];
            if (!is_array($dealt) || count($dealt) < $length) {
                throw new ReplayRejected('The dealt sequence is too short for this level');
            }

            // The buttons on screen: the sequence and its decoys. Each can be
            // picked once, and the try is checked when the last place is filled.
            $offered = array_slice($dealt, 0, $length + $this->decoyCount($length));

            if (!is_array($picked) || !array_is_list($picked) || count($picked) !== $length) {
                throw new ReplayRejected('A try does not have one pick for each item shown');
            }
            foreach ($picked as $item) {
                if (!is_int($item) || !in_array($item, $offered, true)) {
                    throw new ReplayRejected('A pick that was not among the choices');
                }
            }
            if (count(array_unique($picked)) !== $length) {
                throw new ReplayRejected('The same choice picked twice in one try');
            }

            // Watching the count and the sequence, then tapping it back; and
            // the verdict of the try before stays up before this one starts.
            $leastSeconds += self::READY_SECONDS + $length * (self::SHOW_SECONDS + self::TAP_SECONDS);
            if ($try > 0) {
                $leastSeconds += self::FEEDBACK_SECONDS;
            }

            if ($picked === array_slice($dealt, 0, $length)) {
                // The streak bonus counts the tries in a row before this one.
                $score += self::BASE_POINTS + $level * 50 + $streak * 25 + $length * 20;
                $streak++;
                $level++;
            } else {
                // A wrong try costs a life and the streak; the level is tried again with a new sequence.
                $lives--;
                $streak = 0;
            }
        }

        // The game has no clock of its own, so the server's is the only one.
        // The delay of the network only ever makes it longer than the play was,
        // so a log that needs more time than has passed was not played.
        if ($leastSeconds > $elapsedSeconds + self::SLACK_SECONDS) {
            throw new ReplayRejected(sprintf(
                '%d tries need at least %d seconds, the round lasted %d',
                count($log), (int) ceil($leastSeconds), $elapsedSeconds
            ));
        }

        return $score;
    }

    /** How many wrong choices sit beside a sequence of this length (as in the app). */
    private function decoyCount(int $length): int
    {
        return min(4, max(2, intdiv($length, 2)));
    }
}
