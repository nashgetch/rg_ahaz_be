<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hangman Race (multiplayer, up to 8, no stakes) and Word Race on your own
 * (solo, scored on the server). Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('games')->updateOrInsert(['slug' => 'hangman-race'], [
            'title' => 'Hangman Race',
            'description' => 'Everyone guesses the same hidden word, letter by letter. First to finish it wins.',
            'mechanic' => 'word',
            'config' => json_encode([
                'min_players' => 2, 'max_players' => 8, 'winner_prize' => 15, 'icon' => '🔤',
                'is_multiplayer' => true, 'multiplayer_only' => true,
            ]),
            'instructions' => json_encode([
                'en' => 'Every player gets the same hidden word and guesses it one letter at a time. A right letter shows everywhere it appears in the word; a wrong one costs one of your six misses. You see how many letters the others have found, but not which. The first to complete the word wins; the rest then have 30 seconds to finish for a place.',
                'am' => 'ሁሉም ተጫዋቾች አንድ ዓይነት የተደበቀ ቃል ያገኛሉ፤ በአንድ ጊዜ አንድ ፊደል እየገመቱ ያገኙታል። ትክክለኛ ፊደል በቃሉ ውስጥ ባለበት ቦታ ሁሉ ይታያል፤ የተሳሳተ ፊደል ከስድስቱ ስህተቶችዎ አንዱን ይወስዳል። ሌሎች ስንት ፊደል እንዳገኙ ያያሉ፤ የትኞቹን ግን አያዩም። ቃሉን ቀድሞ የጨረሰ ያሸንፋል፤ ሌሎቹ ደረጃ ለመያዝ 30 ሰከንድ ይኖራቸዋል።',
            ], JSON_UNESCAPED_UNICODE),
            'token_cost' => 5,
            'max_score_reward' => 15,
            'enabled' => true,
            'updated_at' => now(),
            'created_at' => now(),
        ]);

        DB::table('games')->updateOrInsert(['slug' => 'word-race-solo'], [
            'title' => 'Word Race Solo',
            'description' => 'Find the hidden five-letter word in six guesses, against the clock.',
            'mechanic' => 'word',
            'config' => json_encode(['time_limit' => 180, 'max_attempts_per_day' => 30]),
            'instructions' => json_encode([
                'en' => 'Find the hidden five-letter word in six guesses before the three-minute clock runs out. Each guess must be a real word. Green means the letter is in the right place, gold means it is in the word but somewhere else, grey means it is not in the word. Finding it with guesses to spare and time left scores more.',
                'am' => 'የተደበቀውን ባለ አምስት ፊደል ቃል በስድስት ሙከራ፣ የሦስት ደቂቃው ሰዓት ከማለቁ በፊት ያግኙ። እያንዳንዱ ሙከራ እውነተኛ ቃል መሆን አለበት። አረንጓዴ ማለት ፊደሉ በትክክለኛ ቦታው ነው፤ ወርቃማ ማለት ፊደሉ በቃሉ ውስጥ አለ ግን ሌላ ቦታ ነው፤ ግራጫ ማለት ፊደሉ በቃሉ ውስጥ የለም። በጥቂት ሙከራና በቀረ ጊዜ ካገኙት ብዙ ነጥብ ያገኛሉ።',
            ], JSON_UNESCAPED_UNICODE),
            'token_cost' => 8,
            'max_score_reward' => 60,
            'enabled' => true,
            'updated_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('games')->whereIn('slug', ['hangman-race', 'word-race-solo'])->update(['enabled' => false]);
    }
};
