<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Word Race and Hangman Race take up to eight players from quick match: the
 * room starts when it fills, or 20 seconds after the second player sits down.
 */
return new class extends Migration
{
    private const SLUGS = ['word-race', 'hangman-race'];

    public function up(): void
    {
        $this->merge(['max_players' => 8, 'quick_match_players' => 8, 'quick_match_gather' => 20]);
    }

    public function down(): void
    {
        $this->merge(['quick_match_players' => 2, 'quick_match_gather' => 0]);
    }

    private function merge(array $values): void
    {
        foreach (DB::table('games')->whereIn('slug', self::SLUGS)->get(['id', 'config']) as $game) {
            $config = array_merge(json_decode($game->config ?? '{}', true) ?: [], $values);
            DB::table('games')->where('id', $game->id)->update(['config' => json_encode($config), 'updated_at' => now()]);
        }
    }
};
