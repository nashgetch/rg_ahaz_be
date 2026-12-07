<?php

namespace App\Multiplayer;

use App\Multiplayer\Contracts\MultiplayerGame;
use App\Multiplayer\Games\Aksumite;
use App\Multiplayer\Games\AyaJibo;
use App\Multiplayer\Games\ClosestWins;
use App\Multiplayer\Games\Dama;
use App\Multiplayer\Games\Gebeta;
use App\Multiplayer\Games\Ludo;
use App\Multiplayer\Games\MindDuel;
use App\Multiplayer\Games\QuizDuel;
use App\Multiplayer\Games\FourInARow;
use App\Multiplayer\Games\HangmanRace;
use App\Multiplayer\Games\WordRace;

/**
 * Every game that runs on the shared multiplayer framework.
 * To add a game: write its class and list it here.
 */
class GameRegistry
{
    /** @var array<int, class-string<MultiplayerGame>> */
    private const GAMES = [
        QuizDuel::class,
        ClosestWins::class,
        MindDuel::class,
        Gebeta::class,
        Dama::class,
        Ludo::class,
        WordRace::class,
        HangmanRace::class,
        FourInARow::class,
        AyaJibo::class,
        Aksumite::class,
    ];

    public static function has(?string $slug): bool
    {
        return $slug !== null && self::classFor($slug) !== null;
    }

    public static function make(string $slug): MultiplayerGame
    {
        $class = self::classFor($slug);

        if ($class === null) {
            throw new \InvalidArgumentException("No multiplayer game registered for '{$slug}'.");
        }

        return app($class);
    }

    /** @return string[] */
    public static function slugs(): array
    {
        return array_map(fn (string $class) => $class::slug(), self::GAMES);
    }

    private static function classFor(string $slug): ?string
    {
        foreach (self::GAMES as $class) {
            if ($class::slug() === $slug) {
                return $class;
            }
        }

        return null;
    }
}
