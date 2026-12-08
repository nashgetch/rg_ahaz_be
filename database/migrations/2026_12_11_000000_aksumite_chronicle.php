<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Aksumite, second version: the chronicle of the crown. Houses take turns
 * over thirty rounds and three ages; new description and instructions.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('games')->where('slug', 'aksumite')->update([
            'description' => "Aksum's king is dead and four highland houses contend for the crown. Feed your cities, put down uprisings, fight with every soldier's life on the line, and raise the monuments of Aksum, Lalibela and Gondar.",
            'config' => json_encode([
                'min_players' => 2, 'max_players' => 4,
                'quick_match_players' => 4, 'quick_match_gather' => 25,
                'winner_prize' => 10, 'prize_per_player' => 10, 'min_paid_players' => 2,
                'icon' => '🏛️', 'is_multiplayer' => true, 'multiplayer_only' => true,
            ]),
            'instructions' => json_encode([
                'en' => "Aksum's king has died without an heir. Four highland houses take turns over thirty rounds and three ages: the Obelisks, the Rock and the Castles. The most renowned house is crowned. On your turn, move your units, fight, train, learn skills and build, then end your turn. Villagers build farms, pastures, plantations, fisheries, saltworks, mines and terraces, found new towns, and labour on monuments. Every city must feed its citizens: a surplus grows it and pushes its borders out, a shortfall brings famine. Hungry, crowded or conquered cities grow restless; at the limit rebels rise and march on the city. Put them down, keep a soldier in the city, or hold a feast. Soldiers fight with health: the blow and the answer depend on strength, defence, ground and how hurt each side is. A soldier who begins its turn in a town can take it, even a capital; a house with no town left is out. Raise the obelisks of Aksum, the port of Adulis, the rock churches of Lalibela, Fasil Ghebbi and the walls of Harar, one of each per game. Hold the Sof Omar caves for renown every turn. Every few turns the chronicle asks you to choose. Computer houses fill empty seats.",
                'am' => 'የአክሱም ንጉሥ ወራሽ ሳይኖረው ሞቷል። አራት የደጋ ቤቶች በሠላሳ ዙሮችና በሦስት ዘመናት (የሐውልት፣ የአለት እና የግንብ) ተራ በተራ ይጫወታሉ። በጣም የታወቀው ቤት ይነግሣል። በተራዎ ወታደሮችዎን ያንቀሳቅሱ፣ ይዋጉ፣ ያሰልጥኑ፣ ክህሎት ይማሩ፣ ይገንቡ፣ ከዚያ ተራዎን ይጨርሱ። ገበሬዎች እርሻ፣ የከብት ማሰማሪያ፣ የቡና ማሳ፣ ዓሣ ማጥመጃ፣ የጨው ማውጫ፣ ማዕድንና እርከን ይሠራሉ፤ አዲስ ከተማ ይመሠርታሉ፤ በሐውልቶችም ላይ ይሠራሉ። እያንዳንዱ ከተማ ዜጎቹን መመገብ አለበት፤ ትርፍ ያሳድገዋል ድንበሩንም ያሰፋል፤ እጥረት ረሃብ ያመጣል። የተራቡ፣ የተጨናነቁ ወይም የተወረሩ ከተሞች ይናወጣሉ፤ ገደቡ ሲደርስ አመጸኞች ተነሥተው ወደ ከተማው ይዘምታሉ። ያሸንፏቸው፣ በከተማው ወታደር ያቁሙ ወይም ግብዣ ያድርጉ። ወታደሮች በሕይወታቸው ይዋጋሉ፤ ምቱና መልሱ በብርታት፣ በመከላከል፣ በመሬቱና በቁስሉ ይወሰናሉ። ተራውን በከተማ ውስጥ የጀመረ ወታደር ከተማውን መያዝ ይችላል፤ ዋና ከተማም ቢሆን። ከተማ ያልቀረው ቤት ይወጣል። የአክሱም ሐውልቶችን፣ የአዱሊስን ወደብ፣ የላሊበላን የአለት አብያተ ክርስቲያናት፣ ፋሲል ግቢንና የሐረርን ጀጎል ያቁሙ፤ እያንዳንዱ በአንድ ጨዋታ አንድ ጊዜ ብቻ። የሶፍ ዑመርን ዋሻዎች ይዘው በየዙሩ ዝና ያግኙ። በየጥቂት ዙሩ ዜና መዋዕሉ ምርጫ ይጠይቅዎታል። ባዶ ቦታዎች በኮምፒውተር ቤቶች ይሞላሉ።',
            ], JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // The first version's text is in 2026_12_10_000000_add_aksumite.
    }
};
