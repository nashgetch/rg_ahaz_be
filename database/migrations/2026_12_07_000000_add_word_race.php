<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Word Race on the shared multiplayer framework. No stakes. Safe to re-run. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('games')->updateOrInsert(['slug' => 'word-race'], [
            'title' => 'Word Race',
            'description' => 'Everyone hunts the same hidden word. Six guesses each: first to find it wins.',
            'mechanic' => 'word',
            'config' => json_encode([
                'min_players' => 2, 'max_players' => 8, 'winner_prize' => 15, 'icon' => '🔤',
                'is_multiplayer' => true, 'multiplayer_only' => true,
            ]),
            'instructions' => json_encode([
                'en' => 'All players get the same hidden five-letter word and six guesses. Type a real word and send it. Green means the letter is in the right place, gold means it is in the word but in another place, grey means it is not in the word. You see how far the others have got, but not their letters. The first to find the word wins; the rest then have 30 seconds to finish for a place.',
                'am' => 'ሁሉም ተጫዋቾች አንድ ዓይነት የተደበቀ ባለ አምስት ፊደል የእንግሊዝኛ ቃል እና ስድስት ሙከራዎች ያገኛሉ። እውነተኛ ቃል ይጻፉና ይላኩ። አረንጓዴ ማለት ፊደሉ በትክክለኛ ቦታው ነው፤ ወርቃማ ማለት ፊደሉ በቃሉ ውስጥ አለ ግን ቦታው ሌላ ነው፤ ግራጫ ማለት ፊደሉ በቃሉ ውስጥ የለም። ሌሎች ተጫዋቾች የደረሱበትን ያያሉ፤ ፊደሎቻቸውን ግን አያዩም። ቃሉን ቀድሞ ያገኘ ያሸንፋል፤ ከዚያ ሌሎቹ ደረጃ ለመያዝ 30 ሰከንድ ይኖራቸዋል።',
            ], JSON_UNESCAPED_UNICODE),
            'token_cost' => 5,
            'max_score_reward' => 15,
            'enabled' => true,
            'updated_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('games')->where('slug', 'word-race')->update(['enabled' => false]);
    }
};
