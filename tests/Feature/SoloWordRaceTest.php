<?php

namespace Tests\Feature;

use App\Models\Round;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/** Solo Word Race: the word stays on the server, every guess is marked there, and its score is final. */
class SoloWordRaceTest extends TestCase
{
    use BuildsGameSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
    }

    public function test_a_round_is_marked_and_scored_on_the_server(): void
    {
        $alice = $this->user('alice');
        $start = $this->as($alice)->postJson('/api/v1/games/word-race-solo/start')->assertOk();
        $roundId = $start->json('data.round_id');
        $this->assertSame(5, $start->json('data.race.length'));
        $this->assertArrayNotHasKey('word', $start->json('data.race'), 'the word never goes to the app mid-round');

        $round = Round::findOrFail($roundId);
        $data = $round->game_data;
        $data['race']['word'] = 'crane';
        $round->update(['game_data' => $data]);

        $guess = fn (string $word) => $this->as($alice)->postJson('/api/v1/word-race-solo/guess', ['round_id' => $roundId, 'word' => $word]);

        $guess('zzzzz')->assertStatus(422)->assertJsonPath('data.outcome', 'invalid');
        $guess('nacre')->assertOk()->assertJsonPath('data.guesses.0.marks', ['near', 'near', 'near', 'near', 'hit']);
        $guess('nacre')->assertStatus(422)->assertJsonPath('data.outcome', 'repeat');
        $this->assertStringNotContainsString('crane', $guess('house')->getContent());

        // Found on the third guess, 30 seconds in: 4 spare guesses x 150 + (300 - 30) x 2.
        $this->travel(30)->seconds();
        $found = $guess('crane')->assertOk();
        $found->assertJsonPath('data.solved', true)->assertJsonPath('data.word', 'crane')->assertJsonPath('data.score', 4 * 150 + 270 * 2);
        $guess('plant')->assertStatus(422)->assertJsonPath('data.outcome', 'done');

        // Somebody else cannot guess in this round.
        $this->as($this->user('mallory'))->postJson('/api/v1/word-race-solo/guess', ['round_id' => $roundId, 'word' => 'house'])->assertStatus(422);

        // Whatever the app claims, the server's score is the score.
        $this->as($alice)->postJson('/api/v1/games/word-race-solo/submit', [
            'round_id' => $roundId, 'score' => 99999, 'completion_time' => 30,
        ])->assertOk()->assertJsonPath('data.score', 1140);
    }

    public function test_guesses_after_the_clock_do_not_count(): void
    {
        $alice = $this->user('alice');
        $roundId = $this->as($alice)->postJson('/api/v1/games/word-race-solo/start')->assertOk()->json('data.round_id');

        $this->travel(305)->seconds();
        $this->as($alice)->postJson('/api/v1/word-race-solo/guess', ['round_id' => $roundId, 'word' => 'house'])->assertStatus(409);
    }
}
