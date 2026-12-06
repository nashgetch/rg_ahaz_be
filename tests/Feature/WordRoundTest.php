<?php

namespace Tests\Feature;

use App\Models\Leaderboard;
use App\Models\Round;
use App\Models\User;
use App\Services\Games\WordRoundRules;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Word Grid Blitz and Letter Leap are scored on the server: it deals the
 * letters, checks each word against them and the dictionary, and its total is
 * the one that counts, whatever the app claims.
 */
class WordRoundTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
    }

    public function test_a_fresh_deal_is_playable(): void
    {
        foreach (range(1, 40) as $i) {
            $grid = WordRoundRules::fresh('word-grid-blitz')['letters'];
            $this->assertCount(16, $grid);
            $vowels = count(array_filter($grid, fn ($letter) => str_contains('AEIOU', $letter)));
            $this->assertGreaterThanOrEqual(5, $vowels);
            $this->assertLessThanOrEqual(2, max(array_count_values($grid)), 'no letter more than twice');

            $rack = WordRoundRules::fresh('letter-leap')['letters'];
            $this->assertCount(12, $rack);
            $this->assertGreaterThanOrEqual(3, count(array_filter($rack, fn ($tile) => str_contains('AEIOU', $tile['v']))));
        }
    }

    public function test_word_grid_words_are_checked_and_scored_on_the_server(): void
    {
        $alice = $this->user('alice');
        $start = $this->as($alice)->postJson(self::API . '/games/word-grid-blitz/start')->assertOk();
        $this->assertCount(16, $start->json('data.words.letters'));
        $roundId = $start->json('data.round_id');

        $this->deal($roundId, str_split('RETA' . 'CONI' . 'DOGS' . 'PUBM'));
        $play = fn (array $tiles) => $this->as($alice)->postJson(self::API . '/word-rounds/word', ['round_id' => $roundId, 'tiles' => $tiles]);

        // RETAIN, along touching tiles: 6 letters x 10, plus 50 for a long word.
        $play([0, 1, 2, 3, 7, 6])->assertOk()
            ->assertJsonPath('data.outcome', 'found')->assertJsonPath('data.word', 'RETAIN')
            ->assertJsonPath('data.points', 110)->assertJsonPath('data.score', 110);

        // The same word again, a non-word, tiles that do not touch, a tile used twice: nothing.
        $play([0, 1, 2, 3, 7, 6])->assertOk()->assertJsonPath('data.outcome', 'duplicate');
        $play([0, 4, 5])->assertOk()->assertJsonPath('data.outcome', 'invalid');
        $play([8, 9, 2])->assertOk()->assertJsonPath('data.outcome', 'unreachable');
        $play([8, 9, 8])->assertOk()->assertJsonPath('data.outcome', 'unreachable');
        $play([8, 9, 10])->assertOk()->assertJsonPath('data.word', 'DOG')->assertJsonPath('data.score', 140);

        // Somebody else cannot play this round.
        $this->as($this->user('mallory'))->postJson(self::API . '/word-rounds/word', ['round_id' => $roundId, 'tiles' => [4, 5, 6]])->assertStatus(422);

        // One reshuffle: the same letters, and only once.
        $shuffled = $this->as($alice)->postJson(self::API . '/word-rounds/shuffle', ['round_id' => $roundId])->assertOk();
        $letters = $shuffled->json('data.letters');
        sort($letters);
        $this->assertSame('ABCDEGIMNOOPRSTU', implode('', $letters));
        $this->as($alice)->postJson(self::API . '/word-rounds/shuffle', ['round_id' => $roundId])->assertStatus(409);

        // A reload gets the round back as the server has it.
        $this->as($alice)->getJson(self::API . "/word-rounds/state?round_id={$roundId}")->assertOk()
            ->assertJsonPath('data.score', 140)->assertJsonPath('data.shuffled', true)->assertJsonCount(2, 'data.found');
        $this->as($alice)->postJson(self::API . '/games/word-grid-blitz/start')->assertOk()
            ->assertJsonPath('data.round_id', $roundId)->assertJsonPath('data.words.score', 140);

        // Whatever the app claims at the end, the server's total is the score.
        $this->travel(40)->seconds();
        $this->as($alice)->postJson(self::API . '/games/word-grid-blitz/submit', [
            'round_id' => $roundId, 'score' => 5900, 'completion_time' => 40,
        ])->assertOk()->assertJsonPath('data.score', 140);
        $this->assertSame(140, Leaderboard::current()->where('user_id', $alice->id)->value('best_score'));

        // And the round is closed to more words.
        $play([8, 9, 10])->assertStatus(409);
    }

    public function test_letter_leap_scores_specials_and_combos_and_deals_new_tiles(): void
    {
        $alice = $this->user('alice');
        $roundId = $this->as($alice)->postJson(self::API . '/games/letter-leap/start')->assertOk()->json('data.round_id');

        $tiles = array_map(fn ($letter) => ['v' => $letter, 's' => false], str_split('CATDOGPENIUE'));
        $tiles[2]['s'] = true;
        $this->deal($roundId, $tiles);
        $play = fn (array $picked) => $this->as($alice)->postJson(self::API . '/word-rounds/word', ['round_id' => $roundId, 'tiles' => $picked]);

        // CAT with a special T: 30 x 1.5.
        $first = $play([0, 1, 2])->assertOk()->assertJsonPath('data.points', 45)->assertJsonPath('data.combo', false);
        $this->assertCount(12, $first->json('data.letters'));
        $this->assertSame('DOGPENIUE', implode('', array_column(array_slice($first->json('data.letters'), 3), 'v')), 'only the used tiles change');

        // Straight after: a combo, 30 x 1.25, rounded down.
        $play([3, 4, 5])->assertOk()->assertJsonPath('data.points', 37)->assertJsonPath('data.combo', true);

        // Five seconds later: no combo. Any order of tiles is fine on a rack.
        $this->travel(5)->seconds();
        $play([8, 7, 6])->assertOk()->assertJsonPath('data.outcome', 'invalid');
        $play([6, 7, 8])->assertOk()->assertJsonPath('data.points', 30)->assertJsonPath('data.combo', false)->assertJsonPath('data.score', 112);

        // After the clock (and a few seconds' grace) no word counts.
        $this->travel(300)->seconds();
        $this->deal($roundId, $tiles, keep: true);
        $play([0, 1, 2])->assertStatus(409);

        $this->as($alice)->postJson(self::API . '/games/letter-leap/submit', [
            'round_id' => $roundId, 'score' => 7000, 'completion_time' => 120,
        ])->assertOk()->assertJsonPath('data.score', 112);
    }

    /** Put known letters on the table, as if the server had dealt them. */
    private function deal(int $roundId, array $letters, bool $keep = false): void
    {
        $round = Round::findOrFail($roundId);
        $data = $round->game_data;
        $data['words']['letters'] = $letters;
        if (!$keep) {
            $data['words']['found'] = [];
            $data['words']['score'] = 0;
        }
        $round->update(['game_data' => $data]);
    }
}
