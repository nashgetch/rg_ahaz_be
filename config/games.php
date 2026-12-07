<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Game Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for all GameHub-ET games including costs, rewards,
    | and game-specific settings.
    |
    */

    /*
    | Multiplayer housekeeping (see the multiplayer:sweep command)
    */
    'multiplayer' => [
        // A waiting room nobody has touched for this long is closed and refunded.
        'idle_room_minutes' => env('MULTIPLAYER_IDLE_ROOM_MINUTES', 30),
        // A started room that is still running this long after it began is closed.
        'max_game_minutes' => env('MULTIPLAYER_MAX_GAME_MINUTES', 90),
    ],

    'default_token_cost' => env('GAME_DEFAULT_TOKEN_COST', 10),
    'winner_token_reward' => env('GAME_WINNER_TOKEN_REWARD', 50),
    'daily_bonus_tokens' => env('GAME_DAILY_BONUS_TOKENS', 10),

    /*
    | Streaks and missions count days in the players' timezone, not the server's.
    */
    'daily_timezone' => env('GAME_DAILY_TIMEZONE', 'Africa/Addis_Ababa'),

    /*
    | Daily missions: one is offered from each slot per day, turning over with
    | the calendar. `measure` is what is counted today: rounds (solo games
    | finished), games (different solo games), versus (multiplayer games
    | finished), wins (multiplayer wins), beat_best (beat an earlier best score).
    */
    'daily_missions' => [
        [
            ['key' => 'play_3', 'measure' => 'rounds', 'target' => 3, 'reward' => 5],
            ['key' => 'two_games', 'measure' => 'games', 'target' => 2, 'reward' => 5],
        ],
        [
            ['key' => 'finish_challenge', 'measure' => 'versus', 'target' => 1, 'reward' => 5],
            ['key' => 'win_challenge', 'measure' => 'wins', 'target' => 1, 'reward' => 10],
        ],
        [
            ['key' => 'beat_best', 'measure' => 'beat_best', 'target' => 1, 'reward' => 10],
            ['key' => 'play_5', 'measure' => 'rounds', 'target' => 5, 'reward' => 10],
        ],
    ],

    'games' => [
        'word-grid-blitz' => [
            'title' => 'Word Grid Blitz',
            'description' => 'Find words in a 4×4 grid before time runs out',
            'token_cost' => 10,
            'max_score_reward' => 100,
            'time_limit' => 180, // 3 minutes
            'grid_size' => 4,
            'min_word_length' => 3,
            'enabled' => true,
        ],
        'crazy' => [
            'title' => 'Crazy',
            'description' => 'Ethiopian card game with special rules and penalties',
            'token_cost' => 15,
            'max_score_reward' => 150,
            'max_players' => 8,
            'min_players' => 2,
            'cards_per_player' => 5,
            'decks' => 2,
            // Seconds a player has to act before the server plays for them,
            // and how many turns in a row they may miss before forfeiting.
            'turn_seconds' => env('CRAZY_TURN_SECONDS', 30),
            'max_missed_turns' => 3,
            'enabled' => true,
        ],
        'number-merge-2048' => [
            'title' => 'Number Merge 2048+',
            'description' => 'Enhanced 2048 with power-ups and multipliers',
            'token_cost' => 15,
            'max_score_reward' => 150,
            'time_limit' => 300, // 5 minutes
            'board_size' => 4,
            'target_tile' => 2048,
            'enabled' => true,
        ],
        'codebreaker' => [
            'title' => 'Codebreaker',
            'description' => 'Break the daily 4-digit code with logic',
            'token_cost' => 5,
            'max_score_reward' => 75,
            'max_attempts' => 15,
            'max_attempts_per_day' => 15,
            'code_length' => 4,
            'daily_code' => true,
            'enabled' => true,
        ],
        'rapid-recall' => [
            'title' => 'Rapid Recall',
            'description' => 'Memory sequence challenge with increasing difficulty',
            'token_cost' => 8,
            'max_score_reward' => 80,
            'initial_sequence_length' => 3,
            'max_sequence_length' => 15,
            'time_per_item' => 1.5,
            'enabled' => true,
        ],
        'letter-leap' => [
            'title' => 'Letter Leap',
            'description' => 'Fast-paced letter matching and word formation',
            'token_cost' => 12,
            'max_score_reward' => 120,
            'time_limit' => 120, // 2 minutes
            'min_word_length' => 3,
            'cascade_multiplier' => 1.5,
            'enabled' => true,
        ],
        'math-sprint-duel' => [
            'title' => 'Math Sprint Duel',
            'description' => 'Race against time solving math problems',
            'token_cost' => 10,
            'max_score_reward' => 100,
            'time_limit' => 60, // 1 minute
            'difficulty_levels' => ['easy', 'medium', 'hard'],
            'problems_per_level' => 10,
            'enabled' => true,
        ],
        'pixel-reveal' => [
            'title' => 'Pixel Reveal',
            'description' => 'Guess the image as pixels are revealed',
            'token_cost' => 7,
            'max_score_reward' => 70,
            'time_limit' => 120, // 2 minutes
            'max_guesses' => 5,
            'reveal_rate' => 3, // pixels per second - faster for 2 minute gameplay
            'bonus_multiplier' => 2.0,
            'enabled' => true,
        ],
        'geo-sprint' => [
            'title' => 'Geo Sprint',
            'description' => 'Geography trivia challenge focused on Ethiopia and Africa',
            'token_cost' => 8,
            'max_score_reward' => 90,
            'questions_per_round' => 10,
            'time_per_question' => 15,
            'categories' => ['ethiopia', 'africa', 'world'],
            'enabled' => true,
        ],
        'mines' => [
            'title' => 'Mines',
            'description' => 'Risk-reward game: reveal safe tiles to increase multiplier, avoid bombs',
            'token_cost' => 1,
            'max_score_reward' => 2200, // 22x multiplier * 100
            'grid_size' => 5,
            'total_tiles' => 25,
            'bomb_count' => 3,
            'flag_cost' => 0.5,
            'base_multiplier' => 1.2,
            'multiplier_growth' => 1.2,
            'max_safe_tiles' => 22, // 25 - 3 bombs
            'enabled' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Reward Scale
    |--------------------------------------------------------------------------
    |
    | The score at which a round pays the game's full `max_score_reward`.
    | Rewards scale linearly below it. Set to roughly what an excellent player
    | reaches, so the maximum is something to aim for rather than the norm.
    | A `max_score` in the game's own database config takes precedence.
    |
    */
    'reward_max_score' => [
        'word-grid-blitz'   => 1500,
        'letter-leap'       => 2000,
        'number-merge-2048' => 20000,
        'math-sprint-duel'  => 2500,
        'rapid-recall'      => 8000,
        'pixel-reveal'      => 20000,
        'geo-sprint'        => 15000,
        'codebreaker'       => 1900,
        'hangman'           => 1700,
        'word-race-solo'    => 1100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Score Plausibility Limits
    |--------------------------------------------------------------------------
    |
    | For games that are played on the client and report a final score. A
    | submission is rejected and the round flagged when the score is above
    | `max_score`, arrives sooner than `min_seconds` after the round started,
    | or exceeds `max_per_second` measured against the SERVER's clock.
    |
    | Limits are deliberately loose (several times what the scoring rules
    | allow a fast human) so honest players are never flagged. They stop
    | arbitrary numbers, not skilled automation; tighten them from real
    | score distributions. Games without an entry accept no client score.
    |
    */
    'integrity' => [
        'word-grid-blitz'   => ['max_score' => 6000,   'max_per_second' => 40,   'min_seconds' => 5],
        'letter-leap'       => ['max_score' => 8000,   'max_per_second' => 75,   'min_seconds' => 5],
        'number-merge-2048' => ['max_score' => 60000,  'max_per_second' => 220,  'min_seconds' => 5],
        'math-sprint-duel'  => ['max_score' => 12000,  'max_per_second' => 220,  'min_seconds' => 5],
        'rapid-recall'      => ['max_score' => 25000,  'max_per_second' => 200,  'min_seconds' => 5],
        'pixel-reveal'      => ['max_score' => 120000, 'max_per_second' => 1300, 'min_seconds' => 3],
        'geo-sprint'        => ['max_score' => 150000, 'max_per_second' => 520,  'min_seconds' => 3],
    ],

    /*
    |--------------------------------------------------------------------------
    | Leaderboard Settings
    |--------------------------------------------------------------------------
    */
    'leaderboard' => [
        'daily_reset_time' => '00:00',
        'weekly_reset_day' => 'monday',
        'top_players_count' => 100,
        'cache_ttl' => 300, // 5 minutes
    ],

    /*
    |--------------------------------------------------------------------------
    | Anti-Cheat Settings
    |--------------------------------------------------------------------------
    */
    'anti_cheat' => [
        'score_validation' => true,
        'time_validation' => true,
        'sequence_validation' => true,
        'max_score_multiplier' => 1.5, // Max realistic score vs perfect play
        'min_time_threshold' => 5, // Minimum seconds per game
    ],
]; 