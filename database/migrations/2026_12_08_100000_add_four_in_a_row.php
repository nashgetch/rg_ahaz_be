<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Four in a Row on the shared multiplayer framework. Two players, no stakes. Safe to re-run. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('games')->updateOrInsert(['slug' => 'four-in-a-row'], [
            'title' => 'Four in a Row',
            'description' => 'Drop your discs and line up four before your opponent does.',
            'mechanic' => 'board',
            'config' => json_encode([
                'min_players' => 2, 'max_players' => 2, 'winner_prize' => 6, 'icon' => '🔴',
                'is_multiplayer' => true, 'multiplayer_only' => true,
            ]),
            'instructions' => json_encode([
                'en' => 'Take turns dropping a disc into one of the seven columns; it falls to the lowest free space. Get four of your discs in a line, across, up and down, or diagonally, to win. Block your opponent\'s lines as you build your own. If the board fills with no line, it is a draw. You have 20 seconds for each move.',
                'am' => 'በተራ በተራ ከሰባቱ ዓምዶች በአንዱ ውስጥ ዲስክ ይጣሉ፤ ዲስኩ እስከ ታችኛው ባዶ ቦታ ይወርዳል። አራት ዲስኮችዎን በአግድም፣ በቁመት ወይም በሰያፍ በአንድ መስመር ያሰልፉና ያሸንፉ። የራስዎን መስመር ሲሠሩ የተጋጣሚዎን ይዝጉ። ሰሌዳው ያለ መስመር ከሞላ አቻ ነው። ለእያንዳንዱ እንቅስቃሴ 20 ሰከንድ አለዎት።',
            ], JSON_UNESCAPED_UNICODE),
            'token_cost' => 3,
            'max_score_reward' => 6,
            'enabled' => true,
            'updated_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('games')->where('slug', 'four-in-a-row')->update(['enabled' => false]);
    }
};
