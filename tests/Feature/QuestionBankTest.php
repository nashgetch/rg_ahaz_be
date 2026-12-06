<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GeoQuestion;
use App\Models\Leaderboard;
use App\Models\Round;
use App\Models\User;
use App\Services\Questions\QuestionBankBuilder;
use App\Services\Questions\QuestionPicker;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Guards the question bank: every question is well formed and unique, players
 * get fresh questions before repeats, and answers are checked on the server.
 */
class QuestionBankTest extends TestCase
{
    use BuildsGameSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
    }

    // ----------------------------------------------------------- the bank

    public function test_every_question_in_the_bank_is_well_formed_and_unique(): void
    {
        $rows = app(QuestionBankBuilder::class)->build();

        $this->assertGreaterThan(1500, count($rows));
        $this->assertSame(count($rows), count(array_unique(array_column($rows, 'question_id'))));
        $this->assertSame(count($rows), count(array_unique(array_column($rows, 'text_hash'))));

        foreach ($rows as $row) {
            $this->assertCount(4, array_unique($row['options']), $row['question']);
            $this->assertArrayHasKey($row['correct_answer'], $row['options'], $row['question']);
            $this->assertNotSame('', trim($row['options'][$row['correct_answer']]), $row['question']);
            $this->assertStringNotContainsString($row['options'][$row['correct_answer']], $row['question'], 'question gives its own answer away');
        }

        // The answer is not always in the same position.
        $positions = array_count_values(array_column($rows, 'correct_answer'));
        $this->assertCount(4, $positions);
        $this->assertGreaterThan(count($rows) * 0.15, min($positions));
    }

    public function test_generated_questions_use_the_fact_table_correctly(): void
    {
        $rows = collect(app(QuestionBankBuilder::class)->build())->keyBy('question_id');

        $answer = fn (string $id) => $rows[$id]['options'][$rows[$id]['correct_answer']];

        $this->assertSame('Addis Ababa', $answer('gen-capital-ethiopia'));
        $this->assertSame('Kenya', $answer('gen-capital-of-kenya'));
        $this->assertSame('Shilling', $answer('gen-currency-kenya'));
        $this->assertSame('Oceania', $answer('gen-continent-fiji'));
        $this->assertSame('ethiopia', $rows['gen-capital-ethiopia']['category']);
        $this->assertSame('africa', $rows['gen-capital-kenya']['category']);
        $this->assertSame('world', $rows['gen-capital-japan']['category']);

        // Disputed or ambiguous facts are left out rather than guessed.
        $this->assertFalse($rows->has('gen-capital-south-africa'));
        $this->assertFalse($rows->has('gen-continent-turkey'));
    }

    public function test_import_can_be_repeated_and_retires_old_questions_without_losing_history(): void
    {
        $old = $this->question('eth-1', 'An old question that is no longer in the bank?');
        $alice = $this->user('alice');
        DB::table('geo_question_views')->insert(['user_id' => $alice->id, 'geo_question_id' => $old->id, 'last_seen_at' => now()]);

        $this->artisan('questions:import')->assertSuccessful();
        $active = GeoQuestion::where('is_active', true)->count();
        $this->artisan('questions:import')->assertSuccessful();

        $this->assertSame($active, GeoQuestion::where('is_active', true)->count());
        $this->assertFalse($old->fresh()->is_active);
        $this->assertSame(1, DB::table('geo_question_views')->count());
    }

    // ---------------------------------------------------------- selection

    public function test_a_player_sees_every_question_before_any_repeat(): void
    {
        foreach (['ethiopia', 'africa', 'world'] as $region) {
            for ($i = 1; $i <= 10; $i++) {
                $this->question("{$region}-{$i}", "Question {$i} about {$region}?", $region);
            }
        }

        $alice = $this->user('alice');
        $picker = app(QuestionPicker::class);
        $seen = [];

        for ($batch = 0; $batch < 3; $batch++) {
            $ids = $picker->pick($alice->fresh(), 10)->pluck('question_id')->all();
            $this->assertCount(10, $ids);
            $this->assertEmpty(array_intersect($seen, $ids), 'a question repeated before the bank was used up');
            $seen = array_merge($seen, $ids);
        }

        $this->assertCount(30, array_unique($seen));

        // The bank is used up: it starts again rather than running dry.
        $this->assertCount(10, $picker->pick($alice->fresh(), 10));

        // A different player starts from the full bank.
        $this->assertCount(10, $picker->pick($this->user('bob'), 10));
    }

    public function test_a_batch_mixes_the_three_regions(): void
    {
        foreach (['ethiopia', 'africa', 'world'] as $region) {
            for ($i = 1; $i <= 30; $i++) {
                $this->question("{$region}-{$i}", "Question {$i} about {$region}?", $region);
            }
        }

        $regions = app(QuestionPicker::class)->pick($this->user('alice'), 20)->countBy('category');

        foreach (['ethiopia', 'africa', 'world'] as $region) {
            $this->assertGreaterThanOrEqual(5, $regions[$region] ?? 0, $region);
        }
    }

    // ------------------------------------------------------------ playing

    public function test_questions_are_served_without_their_answers_during_a_round(): void
    {
        $this->question('q1', 'What is the capital of Ethiopia?');
        $alice = $this->user('alice');
        $roundId = $this->startRound($alice);

        $response = $this->as($alice)->getJson("/api/v1/geo-questions?round_id={$roundId}&count=5");
        $this->assertSame(200, $response->status(), $response->getContent());

        $this->assertSame('q1', $response->json('questions.0.id'));
        $this->assertArrayNotHasKey('correctAnswer', $response->json('questions.0'));
        $this->assertArrayNotHasKey('explanation', $response->json('questions.0'));
        $this->assertStringNotContainsString('correct', strtolower($response->getContent()));
    }

    public function test_the_server_checks_answers_and_keeps_the_score(): void
    {
        $questions = collect(range(1, 6))->map(fn ($i) => $this->question("q{$i}", "Question number {$i}?"));
        $alice = $this->user('alice');
        $roundId = $this->startRound($alice);
        $answer = fn (GeoQuestion $q, ?int $choice, float $left = 0) => $this->as($alice)->postJson('/api/v1/geo-questions/answer', [
            'round_id' => $roundId, 'question_id' => $q->question_id, 'answer' => $choice, 'seconds_left' => $left,
        ]);

        // Correct with 3 seconds left: 100 + 6 speed bonus, first in a streak.
        $answer($questions[0], 1, 3)->assertOk()
            ->assertJsonPath('data.correct', true)
            ->assertJsonPath('data.points', 106)
            ->assertJsonPath('data.correct_answer', 1);

        // Second in a row: streak multiplier 1.2. An absurd time bonus is clamped.
        $answer($questions[1], 1, 9999)->assertOk()->assertJsonPath('data.points', 132)->assertJsonPath('data.state.score', 238);

        // The same question cannot be answered twice.
        $answer($questions[1], 1)->assertStatus(409);

        // Wrong, timed out, wrong: three strikes end the round.
        $answer($questions[2], 0)->assertOk()->assertJsonPath('data.correct', false)->assertJsonPath('data.state.streak', 0);
        $answer($questions[3], null)->assertOk()->assertJsonPath('data.state.strikes', 2);
        $answer($questions[4], 3)->assertOk()->assertJsonPath('data.state.over', true);
        $answer($questions[5], 1)->assertStatus(409);

        $this->as($alice)->getJson("/api/v1/geo-questions/round-state?round_id={$roundId}")
            ->assertOk()
            ->assertJsonPath('data.state.score', 238)
            ->assertJsonPath('data.state.over', true);

        // Whatever score the client claims, the server's record is what counts.
        $this->travel(30)->seconds();
        $this->as($alice)->postJson('/api/v1/games/geo-sprint/submit', [
            'round_id' => $roundId, 'score' => 140000, 'completion_time' => 30,
        ])->assertOk()->assertJsonPath('data.score', 238);

        $this->assertSame(238, Leaderboard::current()->where('user_id', $alice->id)->value('best_score'));
    }

    public function test_a_player_cannot_answer_for_someone_elses_round(): void
    {
        $question = $this->question('q1', 'Question one?');
        $roundId = $this->startRound($this->user('alice'));

        $this->as($this->user('mallory'))->postJson('/api/v1/geo-questions/answer', [
            'round_id' => $roundId, 'question_id' => $question->question_id, 'answer' => 1,
        ])->assertStatus(422);

        $this->assertNull(Round::find($roundId)->game_data['geo'] ?? null);
    }

    // -------------------------------------------------------------- helpers

    private function startRound(User $user): int
    {
        Game::where('slug', 'geo-sprint')->firstOrFail();

        return $this->as($user)->postJson('/api/v1/games/geo-sprint/start')->assertOk()->json('data.round_id');
    }

    private function question(string $id, string $text, string $region = 'world'): GeoQuestion
    {
        return GeoQuestion::create([
            'question_id' => $id,
            'question' => $text,
            'text_hash' => GeoQuestion::fingerprint($text),
            'options' => ['Wrong A', 'Right', 'Wrong B', 'Wrong C'],
            'correct_answer' => 1,
            'category' => $region,
            'topic' => 'geography',
            'difficulty' => 'easy',
            'explanation' => 'Because it is.',
            'points' => 100,
            'is_active' => true,
        ]);
    }
}
