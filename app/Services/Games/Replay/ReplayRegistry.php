<?php

namespace App\Services\Games\Replay;

/** The solo games the server scores by replaying the player's log. */
class ReplayRegistry
{
    /** @var array<int, class-string<ReplayedGame>> */
    private const GAMES = [
        NumberMergeReplay::class,
        MathSprintReplay::class,
        RapidRecallReplay::class,
        PixelRevealReplay::class,
    ];

    public static function for(?string $slug): ?ReplayedGame
    {
        foreach (self::GAMES as $class) {
            if (class_exists($class) && $class::slug() === $slug) {
                return app($class);
            }
        }

        return null;
    }
}
