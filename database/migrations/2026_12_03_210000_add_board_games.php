<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two-player board games on the shared framework: Gebeta and Dama.
 * No stakes: entry fee to play, fixed prize for the winner. Safe to re-run.
 */
return new class extends Migration
{
    private const GAMES = [
        'gebeta' => [
            'title' => 'Gebeta',
            'description' => 'The classic Ethiopian sowing game. Sow your seeds, capture, and fill your store.',
            'mechanic' => 'board',
            'token_cost' => 5,
            'config' => ['min_players' => 2, 'max_players' => 2, 'winner_prize' => 8, 'icon' => '🫘'],
            'instructions' => [
                'en' => 'Tap one of your pits to lift its seeds and sow them one by one to the right, into your store and on around the board. If your last seed lands in your store, you move again. If it lands in an empty pit on your side, you capture the seeds opposite. When one side is empty the game ends. Most seeds in the store wins.',
                'am' => 'ከጉድጓዶችዎ አንዱን ነክተው ጠጠሮቹን አንስተው አንድ በአንድ ወደ ቀኝ ይዝሩ፤ ወደ ማከማቻዎ እና በሰሌዳው ዙሪያ። የመጨረሻው ጠጠር ማከማቻዎ ውስጥ ከገባ እንደገና ይጫወታሉ። በእርስዎ በኩል ባለ ባዶ ጉድጓድ ውስጥ ከገባ ፊት ለፊት ያሉትን ጠጠሮች ይማርካሉ። አንዱ ወገን ባዶ ሲሆን ጨዋታው ያበቃል። በማከማቻው ብዙ ጠጠር ያለው ያሸንፋል።',
            ],
        ],
        'dama' => [
            'title' => 'Dama',
            'description' => 'Ethiopian checkers. Choose Tankegna (flying kings) or Egregna (step by step).',
            'mechanic' => 'board',
            'token_cost' => 5,
            // The host picks the rules when creating a room; the first is the default.
            'config' => ['min_players' => 2, 'max_players' => 2, 'winner_prize' => 8, 'icon' => '⚫', 'variants' => ['tankegna', 'egregna']],
            'instructions' => [
                'en' => 'Move your pawns diagonally forward one square and jump over an opponent\'s piece to capture it. Reach the far row to crown a king. Win by capturing or blocking all of your opponent\'s pieces. TANKEGNA: capturing is always compulsory, pawns can also capture backwards, and kings move and capture along the whole diagonal. EGREGNA: pawns move and capture forwards only and cannot capture a king; a pawn that can capture must. Kings move one square in any direction; a king may capture a pawn if it wishes, but must capture a king.',
                'am' => 'ጠጠሮችዎን በሰያፍ አንድ ቤት ወደፊት ያንቀሳቅሱ፤ የተጋጣሚን ጠጠር በመዝለል ይማርኩ። የመጨረሻው ረድፍ ሲደርሱ ጠጠርዎ ንጉሥ ይሆናል። የተጋጣሚዎን ጠጠሮች በሙሉ በመማረክ ወይም በመዝጋት ያሸንፉ። ታንከኛ፦ መማረክ ሁልጊዜ ግዴታ ነው፤ ጠጠሮች ወደኋላም መማረክ ይችላሉ፤ ንጉሥ በሰያፉ ሙሉ ይንቀሳቀሳል፣ ይማርካልም። እግረኛ፦ ጠጠሮች ወደፊት ብቻ ይንቀሳቀሳሉ፣ ይማርካሉ፤ ንጉሥን መማረክ አይችሉም፤ መማረክ የሚችል ጠጠር መማረክ ግዴታው ነው። ንጉሥ በማንኛውም አቅጣጫ አንድ ቤት ይንቀሳቀሳል፤ ጠጠርን ከፈለገ ይማርካል፣ ንጉሥን ግን መማረክ ግዴታው ነው።',
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::GAMES as $slug => $game) {
            DB::table('games')->updateOrInsert(['slug' => $slug], [
                'title' => $game['title'],
                'description' => $game['description'],
                'mechanic' => $game['mechanic'],
                'config' => json_encode($game['config'] + ['is_multiplayer' => true, 'multiplayer_only' => true]),
                'instructions' => json_encode($game['instructions'], JSON_UNESCAPED_UNICODE),
                'token_cost' => $game['token_cost'],
                'max_score_reward' => $game['config']['winner_prize'],
                'enabled' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('games')->whereIn('slug', array_keys(self::GAMES))->update(['enabled' => false]);
    }
};
