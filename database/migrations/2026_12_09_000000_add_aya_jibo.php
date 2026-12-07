<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aya Jibo, the village social-deduction game, and a table for chat messages
 * players report. Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('multiplayer_chat_reports')) {
            Schema::create('multiplayer_chat_reports', function (Blueprint $table) {
                $table->id();
                $table->foreignId('room_id')->index();
                $table->unsignedInteger('message_id');
                $table->foreignId('reporter_user_id')->index();
                $table->bigInteger('reported_user_id')->index();
                $table->string('reported_name')->nullable();
                $table->text('message');
                $table->string('status', 20)->default('open');
                $table->timestamps();
            });
        }

        // One report per message per player. A short name: MySQL allows 64
        // characters, and the generated one is longer. Added separately so a
        // server where the table was created but the index failed can re-run this.
        if (!Schema::hasIndex('multiplayer_chat_reports', 'mp_chat_reports_once')) {
            Schema::table('multiplayer_chat_reports', function (Blueprint $table) {
                $table->unique(['room_id', 'message_id', 'reporter_user_id'], 'mp_chat_reports_once');
            });
        }

        DB::table('games')->updateOrInsert(['slug' => 'aya-jibo'], [
            'title' => 'Aya Jibo',
            'description' => 'Meskel eve: raise the Demera before nightfall, but a hyena is hiding among you. Find it before it finds you.',
            'mechanic' => 'social',
            'config' => json_encode([
                'min_players' => 2, 'max_players' => 8, 'quick_match_players' => 3,
                // The winning side shares a pool of 10 tokens for every person who played (3 or more).
                'winner_prize' => 10, 'prize_per_player' => 10, 'min_paid_players' => 3,
                'icon' => '🐺', 'is_multiplayer' => true, 'multiplayer_only' => true,
            ]),
            'instructions' => json_encode([
                'en' => 'It is Meskel eve and the village must raise the Demera before nightfall, but a hyena is hiding among you (two with seven or more players). Walk around the village by tapping places on the map and do your chores. The hyena pretends to work and pounces on villagers it finds at the same place. You only see who is at your own place. The hyena can also set a place on fire: run there and put it out, or the village loses chores. Found a body? Report it, and look at the thread found beside it. At the Demera you can ring the bell once to call a meeting. At every meeting the village talks and votes someone out, or skips. Villagers win by finishing every chore to raise the Demera, or by voting out every hyena; hyenas win when they equal the villagers, or when night falls first. The taken become ghosts who can still do chores. Empty seats are filled by computer villagers. The winning side shares the prize.',
                'am' => 'የመስቀል ዋዜማ ነው፤ መንደሩ እየተዘጋጀ ነው፤ ግን በመካከላችሁ ጅብ ተደብቋል (ሰባት ወይም ከዚያ በላይ ተጫዋቾች ሲሆኑ ሁለት)። በካርታው ላይ ቦታዎችን እየነኩ በመንደሩ ይዘዋወሩ፣ ሥራዎችዎንም ይሥሩ። ጅቡ የሚሠራ ይመስላል፤ በአንድ ቦታ ያገኘውን መንደርተኛ ይዘልበታል። የሚያዩት በእርስዎ ቦታ ያሉትን ብቻ ነው። ጅቡ ቦታን በእሳት ሊያቃጥል ይችላል፤ ሮጠው ያጥፉት፣ አለበለዚያ መንደሩ ሥራዎችን ያጣል። አስከሬን ካገኙ ሪፖርት ያድርጉ፤ ከአጠገቡ የተገኘውንም ክር ይመልከቱ። በደመራው ደወሉን አንድ ጊዜ ደውለው ስብሰባ መጥራት ይችላሉ። በየስብሰባው መንደሩ ተወያይቶ አንድ ሰው በድምፅ ያስወጣል ወይም ያልፋል። መንደርተኞች ሁሉንም ሥራዎች ሲጨርሱ ወይም ሁሉንም ጅቦች ሲያስወጡ ያሸንፋሉ፤ ጅቦች ከመንደርተኞች እኩል ሲሆኑ ወይም ደመራው ሳይደርስ ሲመሽ ያሸንፋሉ። የተወሰዱት መንፈስ ሆነው ሥራ መሥራት ይችላሉ። ባዶ ቦታዎች በኮምፒውተር መንደርተኞች ይሞላሉ። ያሸነፈው ወገን ሽልማቱን ይካፈላል።',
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
        DB::table('games')->where('slug', 'aya-jibo')->update(['enabled' => false]);
    }
};
