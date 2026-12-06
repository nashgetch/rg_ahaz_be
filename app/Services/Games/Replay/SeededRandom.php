<?php

namespace App\Services\Games\Replay;

/**
 * A small random-number generator that gives the same numbers in PHP and in
 * the app (utils/seededRandom.ts is its twin). Used where the app has to draw
 * the same "random" things the server will draw when it replays the round.
 *
 * Not for secrets: anyone who has the seed can run it.
 */
class SeededRandom
{
    private int $state;

    public function __construct(int $seed)
    {
        $this->state = $seed & 0xFFFFFFFF;
    }

    /** A whole number to start from, taken from a round's seed. */
    public static function seedFrom(string $roundSeed, string $purpose = 'deal'): int
    {
        return (int) hexdec(substr(hash('sha256', "{$purpose}:{$roundSeed}"), 0, 8));
    }

    /** 0 <= x < 1 */
    public function next(): float
    {
        $this->state = ($this->state * 1664525 + 1013904223) % 4294967296;

        return $this->state / 4294967296;
    }

    /** 0 <= n < $below */
    public function int(int $below): int
    {
        return (int) floor($this->next() * $below);
    }

    /** $min <= n <= $max */
    public function between(int $min, int $max): int
    {
        return $min + $this->int($max - $min + 1);
    }

    public function pick(array $items): mixed
    {
        return array_values($items)[$this->int(count($items))];
    }

    /** Fisher-Yates, last to first. */
    public function shuffle(array $items): array
    {
        $items = array_values($items);
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = $this->int($i + 1);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }

        return $items;
    }

    /** Where the generator stands, to save and come back to (an undo, for example). */
    public function state(): int
    {
        return $this->state;
    }

    public function restore(int $state): void
    {
        $this->state = $state & 0xFFFFFFFF;
    }
}
