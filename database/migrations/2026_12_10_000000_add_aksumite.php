<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Aksumite: a short strategy game for two to four houses on one highland
 * map. Computer houses fill the empty corners.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('games')->updateOrInsert(['slug' => 'aksumite'], [
            'title' => 'Aksumite',
            'description' => 'Grow a highland house: claim villages, harvest teff and coffee, raise stelae. The most prosperous house after 18 turns wins.',
            'mechanic' => 'strategy',
            'config' => json_encode([
                'min_players' => 2, 'max_players' => 4,
                // Play now gathers up to four people, starting 25 s after the second sits down.
                'quick_match_players' => 4, 'quick_match_gather' => 25,
                // The winner takes 10 tokens for every person who played (2 or more).
                'winner_prize' => 10, 'prize_per_player' => 10, 'min_paid_players' => 2,
                'icon' => '🏛️', 'is_multiplayer' => true, 'multiplayer_only' => true,
            ]),
            'instructions' => json_encode([
                'en' => 'Four highland houses share one map, and each starts in its own corner with a capital and a guard. Everyone plays the same turn at once, and a turn ends when everyone has tapped End turn or the clock runs out. Tap a unit to see where it can go, then tap a square to move it. Stand on a village and claim it to make it your city. Gather teff, coffee, fish, salt and gold in your lands to grow your cities: bigger cities earn more coins and feed more units. Spend coins on units, on skills such as Horses or Stonework, and on markets and stelae. Raids are light: the stronger side pushes the other back or sends it home, units beside the target help, and a capital can never be taken. To take a rival\'s city, hold it for a whole turn, then claim it. After 18 turns the most prosperous house wins: city levels, land, skills, stelae and the map you have explored all count. Computer houses fill empty corners.',
                'am' => 'አራት የደጋ ቤቶች አንድ ካርታ ይጋራሉ፤ እያንዳንዱ በራሱ ጥግ በዋና ከተማና በአንድ ጠባቂ ይጀምራል። ሁሉም በአንድ ጊዜ ይጫወታል፤ ዙሩ የሚያበቃው ሁሉም "ዙር ጨርስ" ሲሉ ወይም ሰዓቱ ሲያልቅ ነው። ወታደርን ነክተው የሚሄድበትን ይዩ፣ ከዚያ ካሬ ነክተው ያንቀሳቅሱት። መንደር ላይ ቆመው ይያዙት፤ ከተማዎ ይሆናል። በግዛትዎ ጤፍ፣ ቡና፣ ዓሣ፣ ጨውና ወርቅ ሰብስበው ከተሞችዎን ያሳድጉ፤ ትልቅ ከተማ ብዙ ሳንቲም ያስገኛል ብዙ ወታደርም ይመግባል። ሳንቲሞችን ለወታደሮች፣ እንደ ፈረስ ወይም የድንጋይ ሥራ ላሉ ክህሎቶች፣ ለገበያና ለሐውልት ያውሉ። ወረራ ቀላል ነው፤ የበረታው ሌላውን ወደ ኋላ ይገፋል ወይም ወደ ቤቱ ይመልሳል፤ ከዒላማው አጠገብ ያሉ ወታደሮች ይረዳሉ፤ ዋና ከተማ ግን በፍጹም አይያዝም። የተቀናቃኝን ከተማ ለመውሰድ አንድ ሙሉ ዙር ይዘው ከዚያ ይያዙት። ከ18 ዙሮች በኋላ በጣም የበለጸገው ቤት ያሸንፋል፤ የከተማ ደረጃ፣ መሬት፣ ክህሎት፣ ሐውልቶችና የተቃኘው ካርታ ሁሉ ይቆጠራሉ። ባዶ ጥጎች በኮምፒውተር ቤቶች ይሞላሉ።',
            ], JSON_UNESCAPED_UNICODE),
            'token_cost' => 5,
            'max_score_reward' => 10,
            'enabled' => true,
            'updated_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('games')->where('slug', 'aksumite')->update(['enabled' => false]);
    }
};
