<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The first multiplayer games built on the shared framework. They have no
 * stakes: players pay the entry fee to play and the winner earns
 * `winner_prize` tokens. Safe to run more than once.
 */
return new class extends Migration
{
    private const GAMES = [
        'quiz-duel' => [
            'title' => 'Quiz Duel',
            'description' => 'Same question, same moment. Answer right and answer fast to win.',
            'mechanic' => 'trivia',
            'token_cost' => 5,
            'config' => ['min_players' => 2, 'max_players' => 8, 'winner_prize' => 15, 'icon' => '⚡'],
            'instructions' => [
                'en' => 'Everyone sees the same question at the same time. Pick the right answer before the clock runs out. Correct answers score points, and faster answers score more. Highest score after 8 questions wins.',
                'am' => 'ሁሉም ተጫዋቾች በተመሳሳይ ጊዜ አንድ ጥያቄ ያያሉ። ሰዓቱ ከማለቁ በፊት ትክክለኛውን መልስ ይምረጡ። ትክክለኛ መልስ ነጥብ ያስገኛል፤ ፈጣን መልስ ደግሞ ተጨማሪ ነጥብ ያስገኛል። ከ8 ጥያቄዎች በኋላ ከፍተኛ ነጥብ ያለው ያሸንፋል።',
            ],
        ],
        'closest-wins' => [
            'title' => 'Closest Wins',
            'description' => 'Trust your gut: estimate the number. The nearest guess takes the round.',
            'mechanic' => 'intuition',
            'token_cost' => 5,
            'config' => ['min_players' => 2, 'max_players' => 8, 'winner_prize' => 15, 'icon' => '🎯'],
            'instructions' => [
                'en' => 'Each round asks for a number: a height, a year, a count. Nobody needs to know it exactly. Type your best estimate; the closest guess scores the most. Six rounds, highest score wins.',
                'am' => 'በእያንዳንዱ ዙር አንድ ቁጥር ይጠየቃል፦ ከፍታ፣ ዓመት ወይም ብዛት። ትክክለኛውን ማወቅ አያስፈልግም። የተሻለ ግምትዎን ያስገቡ፤ በጣም የቀረበው ግምት ብዙ ነጥብ ያገኛል። ስድስት ዙር፣ ከፍተኛ ነጥብ ያለው ያሸንፋል።',
            ],
        ],
        'mind-duel' => [
            'title' => 'Mind Duel',
            'description' => 'Read your opponent. Rock, paper, scissors: first to three wins.',
            'mechanic' => 'intuition',
            'token_cost' => 3,
            'config' => ['min_players' => 2, 'max_players' => 2, 'winner_prize' => 8, 'icon' => '🧠'],
            'instructions' => [
                'en' => 'Both players secretly choose rock, paper or scissors. Rock beats scissors, scissors beats paper, paper beats rock. If you do not choose in time you lose the round. First to win three rounds takes the duel.',
                'am' => 'ሁለቱም ተጫዋቾች በድብቅ ድንጋይ፣ ወረቀት ወይም መቀስ ይመርጣሉ። ድንጋይ መቀስን፣ መቀስ ወረቀትን፣ ወረቀት ድንጋይን ያሸንፋል። በጊዜ ካልመረጡ ዙሩን ይሸነፋሉ። ሦስት ዙር ቀድሞ ያሸነፈ ጨዋታውን ያሸንፋል።',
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
