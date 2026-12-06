<?php

namespace App\Services\Games;

/**
 * The word lists every word game shares (see resources/dictionaries):
 *
 *  - valid/N.txt    every English word of N letters: what a player may type
 *  - common.php     everyday words by length: what a game may ask for
 *  - word_race.php  five-letter everyday words: Word Race answers
 *
 * A guess is checked against the big list, so a real word is never refused;
 * answers come only from the everyday lists, so nobody is asked for a word
 * they have never heard.
 */
class WordBank
{
    public const MIN_LENGTH = 3;
    public const MAX_LENGTH = 10;

    private static ?array $common = null;
    private static ?array $raceAnswers = null;

    /** Is this an English word? */
    public static function isWord(string $word): bool
    {
        $word = strtolower(trim($word));
        $length = strlen($word);

        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH || !ctype_alpha($word)) {
            return false;
        }

        $path = resource_path("dictionaries/valid/{$length}.txt");
        $file = is_file($path) ? fopen($path, 'rb') : false;
        if ($file === false) {
            return false;
        }

        // Every line is the same width, so the sorted file can be searched in place.
        $width = $length + 1;
        $low = 0;
        $high = intdiv(filesize($path), $width) - 1;
        $found = false;

        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            fseek($file, $middle * $width);
            $order = strcmp((string) fread($file, $length), $word);

            if ($order === 0) {
                $found = true;
                break;
            }
            $order < 0 ? $low = $middle + 1 : $high = $middle - 1;
        }

        fclose($file);

        return $found;
    }

    /**
     * Everyday words between two lengths, lower case.
     *
     * @return string[]
     */
    public static function common(int $minLength = 4, int $maxLength = 10): array
    {
        self::$common ??= (array) require resource_path('dictionaries/common.php');

        $words = [];
        foreach (self::$common as $length => $list) {
            if ($length >= $minLength && $length <= $maxLength) {
                $words = array_merge($words, $list);
            }
        }

        return $words;
    }

    /** @return string[] */
    public static function raceAnswers(): array
    {
        return self::$raceAnswers ??= (array) require resource_path('dictionaries/word_race.php');
    }
}
