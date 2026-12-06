<?php

namespace App\Services\Games;

/**
 * Word Grid Blitz and Letter Leap, kept on the server: it deals the letters,
 * checks every word against them and against the dictionary, and adds up the
 * score. The app only says which tiles were picked, so a score cannot be
 * invented and a word cannot be spelt from letters that are not there.
 *
 * State (stored with the round, under game_data.words):
 *   kind      grid | rack
 *   letters   grid: 16 capital letters, row by row
 *             rack: 12 tiles [{v: letter, s: special?}]
 *   shuffled  grid only: the one reshuffle has been used
 *   found     [{w: word, p: points}]
 *   score     total so far
 *   last_ms   when the last word was accepted (for Letter Leap's combo)
 */
class WordRoundRules
{
    public const GAMES = ['word-grid-blitz' => 'grid', 'letter-leap' => 'rack'];

    public const GRID_SIDE = 4;
    public const RACK_SIZE = 12;
    public const MIN_LENGTH = 3;
    public const GRID_MAX_LENGTH = 8;

    private const POINTS_PER_LETTER = 10;
    private const GRID_LONG_WORD = 6;
    private const GRID_LONG_BONUS = 50;
    private const RACK_SPECIAL_CHANCE = 15; // percent
    private const RACK_SPECIAL_FACTOR = 1.5;
    private const RACK_COMBO_FACTOR = 1.25;
    /** Two words this close together make a combo. A little over the 3 seconds the app shows, to forgive the network. */
    private const RACK_COMBO_MS = 3500;

    private const VOWELS = 'AEIOU';

    public static function kindFor(string $slug): ?string
    {
        return self::GAMES[$slug] ?? null;
    }

    public static function fresh(string $slug): array
    {
        $kind = self::GAMES[$slug];

        return [
            'kind' => $kind,
            'letters' => $kind === 'grid' ? self::dealGrid() : self::dealRack(),
            'shuffled' => false,
            'found' => [],
            'score' => 0,
            'last_ms' => null,
        ];
    }

    /** What the player may see: all of it. Nothing here is secret. */
    public static function view(array $state): array
    {
        return [
            'kind' => $state['kind'],
            'letters' => $state['letters'],
            'shuffled' => (bool) $state['shuffled'],
            'found' => $state['found'],
            'score' => (int) $state['score'],
        ];
    }

    /**
     * Play the tiles at these positions, in order.
     *
     * @param  int[]  $tiles
     * @return array{outcome: string, word: string, points: int, combo: bool}
     *         outcome: found | invalid | duplicate | unreachable
     */
    public static function play(array &$state, array $tiles, int $nowMs): array
    {
        $result = ['outcome' => 'unreachable', 'word' => '', 'points' => 0, 'combo' => false];
        $grid = $state['kind'] === 'grid';
        $count = count($state['letters']);

        // Real positions, each used once.
        if ($tiles === [] || count($tiles) !== count(array_unique($tiles))) {
            return $result;
        }
        foreach ($tiles as $tile) {
            if (!is_int($tile) || $tile < 0 || $tile >= $count) {
                return $result;
            }
        }

        // On the grid each tile must touch the one before it.
        if ($grid) {
            for ($i = 1; $i < count($tiles); $i++) {
                $rowGap = abs(intdiv($tiles[$i], self::GRID_SIDE) - intdiv($tiles[$i - 1], self::GRID_SIDE));
                $colGap = abs($tiles[$i] % self::GRID_SIDE - $tiles[$i - 1] % self::GRID_SIDE);
                if ($rowGap > 1 || $colGap > 1) {
                    return $result;
                }
            }
        }

        $word = implode('', array_map(fn ($tile) => $grid ? $state['letters'][$tile] : $state['letters'][$tile]['v'], $tiles));
        $result['word'] = $word;
        $length = strlen($word);

        if ($length < self::MIN_LENGTH || ($grid && $length > self::GRID_MAX_LENGTH) || !WordBank::isWord($word)) {
            $result['outcome'] = 'invalid';

            return $result;
        }
        if (in_array($word, array_column($state['found'], 'w'), true)) {
            $result['outcome'] = 'duplicate';

            return $result;
        }

        if ($grid) {
            $points = $length * self::POINTS_PER_LETTER + ($length >= self::GRID_LONG_WORD ? self::GRID_LONG_BONUS : 0);
        } else {
            $points = $length * self::POINTS_PER_LETTER;
            foreach ($tiles as $tile) {
                if (!empty($state['letters'][$tile]['s'])) {
                    $points *= self::RACK_SPECIAL_FACTOR;
                }
            }
            if ($state['last_ms'] !== null && $nowMs - $state['last_ms'] < self::RACK_COMBO_MS) {
                $points *= self::RACK_COMBO_FACTOR;
                $result['combo'] = true;
            }
            $points = (int) floor($points);

            // Used tiles are replaced with new ones.
            foreach ($tiles as $tile) {
                $state['letters'][$tile] = self::rackTile();
            }
            $state['letters'] = self::withVowels($state['letters']);
        }

        $state['found'][] = ['w' => $word, 'p' => $points];
        $state['score'] += $points;
        $state['last_ms'] = $nowMs;

        $result['outcome'] = 'found';
        $result['points'] = $points;

        return $result;
    }

    /** The grid's one reshuffle: the same letters in new places. False if it is not available. */
    public static function shuffle(array &$state): bool
    {
        if ($state['kind'] !== 'grid' || $state['shuffled']) {
            return false;
        }

        $state['letters'] = self::arrange($state['letters']);
        $state['shuffled'] = true;

        return true;
    }

    // ------------------------------------------------------------ dealing

    /** Sixteen letters with enough vowels, and no letter more than twice. */
    private static function dealGrid(): array
    {
        $vowelBag = 'EEEEAAAIIOOU';
        // Common consonants three times, less common twice, awkward ones once.
        $consonantBag = str_repeat('NTRSLDHG', 3) . str_repeat('MBKPFCWY', 2) . 'V';
        $vowels = random_int(5, 6);

        $letters = [];
        $draw = function (string $bag) use (&$letters) {
            do {
                $letter = $bag[random_int(0, strlen($bag) - 1)];
            } while (count(array_keys($letters, $letter, true)) >= 2);
            $letters[] = $letter;
        };

        for ($i = 0; $i < self::GRID_SIDE ** 2; $i++) {
            $draw($i < $vowels ? $vowelBag : $consonantBag);
        }

        return self::arrange($letters);
    }

    /** Lay letters out at random, but with two vowels in the middle four squares, where most words pass. */
    private static function arrange(array $letters): array
    {
        shuffle($letters);

        $centre = [5, 6, 9, 10];
        shuffle($centre);
        $isVowel = fn ($letter) => str_contains(self::VOWELS, $letter);

        foreach (array_slice($centre, 0, 2) as $square) {
            if ($isVowel($letters[$square])) {
                continue;
            }
            foreach ($letters as $other => $letter) {
                if (!in_array($other, $centre, true) && $isVowel($letter)) {
                    [$letters[$square], $letters[$other]] = [$letters[$other], $letters[$square]];
                    break;
                }
            }
        }

        return array_values($letters);
    }

    private static function dealRack(): array
    {
        $rack = [];
        for ($i = 0; $i < self::RACK_SIZE; $i++) {
            $rack[] = self::rackTile();
        }

        return self::withVowels($rack);
    }

    private static function rackTile(): array
    {
        // Vowels three times, consonants twice: the same mix the game has always dealt.
        $bag = str_repeat(self::VOWELS, 3) . str_repeat('BCDFGHJKLMNPQRSTVWXYZ', 2);

        return ['v' => $bag[random_int(0, strlen($bag) - 1)], 's' => random_int(1, 100) <= self::RACK_SPECIAL_CHANCE];
    }

    /** A rack always holds at least three vowels, so there is always something to spell. */
    private static function withVowels(array $rack): array
    {
        $isVowel = fn ($tile) => str_contains(self::VOWELS, $tile['v']);
        $missing = 3 - count(array_filter($rack, $isVowel));

        $consonants = array_keys(array_filter($rack, fn ($tile) => !$isVowel($tile)));
        shuffle($consonants);

        foreach (array_slice($consonants, 0, max(0, $missing)) as $index) {
            $rack[$index]['v'] = self::VOWELS[random_int(0, 4)];
        }

        return $rack;
    }
}
