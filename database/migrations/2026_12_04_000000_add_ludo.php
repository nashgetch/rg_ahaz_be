<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Ludo on the shared multiplayer framework. No stakes. Safe to re-run. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('games')->updateOrInsert(['slug' => 'ludo'], [
            'title' => 'Ludo',
            'description' => 'Roll, race your four tokens round the board and send your rivals back to base.',
            'mechanic' => 'board',
            'config' => json_encode([
                'min_players' => 2, 'max_players' => 4, 'winner_prize' => 12, 'icon' => '🎲',
                'is_multiplayer' => true, 'multiplayer_only' => true,
            ]),
            'instructions' => json_encode([
                'en' => 'Roll a six to bring a token out of your base. Each turn, roll the die and move one token that many squares round the board, then up your home column. Landing on an opponent sends their token back to base, except on the starred and start squares, which are safe. A six, a capture or getting a token home earns another roll; three sixes in a row loses the turn. You need the exact number to reach home. First to bring all four tokens home wins.',
                'am' => 'ጠጠርዎን ከቤት ለማስወጣት ስድስት ያስፈልጋል። በእያንዳንዱ ተራ ዳይሱን ይጣሉና አንድ ጠጠር በወጣው ቁጥር ልክ በሰሌዳው ዙሪያ፣ ከዚያም በመግቢያ መስመርዎ ያንቀሳቅሱ። በተጋጣሚ ጠጠር ላይ ካረፉ ጠጠሩ ወደ ቤቱ ይመለሳል፤ ኮከብ ባለባቸውና በመነሻ ቤቶች ላይ ግን ጠጠር አይመታም። ስድስት፣ መምታት ወይም ጠጠርን ቤት ማስገባት ተጨማሪ ውርወራ ያስገኛል፤ ሦስት ስድስት በተከታታይ ከወጣ ተራው ያልፋል። ቤት ለመግባት ትክክለኛው ቁጥር ያስፈልጋል። አራቱንም ጠጠሮች ቀድሞ ያስገባ ያሸንፋል።',
            ], JSON_UNESCAPED_UNICODE),
            'token_cost' => 5,
            'max_score_reward' => 12,
            'enabled' => true,
            'updated_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('games')->where('slug', 'ludo')->update(['enabled' => false]);
    }
};
