<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Crazy joins Play now: it shows with the other multiplayer games on the
 * home page and in the lobby, gathers up to four players, and the winner
 * takes a fixed prize when nobody proposed a challenge.
 */
return new class extends Migration
{
    public function up(): void
    {
        $game = DB::table('games')->where('slug', 'crazy')->first();
        if (!$game) {
            return;
        }
        $config = array_merge(json_decode($game->config ?? '{}', true) ?: [], [
            'multiplayer_only' => true,
            'is_multiplayer' => true,
            'quick_match_players' => 4,
            'quick_match_gather' => 25,
            'winner_prize' => 30,
        ]);
        DB::table('games')->where('slug', 'crazy')->update(['config' => json_encode($config), 'updated_at' => now()]);
    }

    public function down(): void
    {
        $game = DB::table('games')->where('slug', 'crazy')->first();
        if (!$game) {
            return;
        }
        $config = json_decode($game->config ?? '{}', true) ?: [];
        unset($config['multiplayer_only'], $config['quick_match_players'], $config['quick_match_gather'], $config['winner_prize']);
        DB::table('games')->where('slug', 'crazy')->update(['config' => json_encode($config)]);
    }
};
