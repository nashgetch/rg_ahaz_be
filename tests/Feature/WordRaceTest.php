<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\MultiplayerRoom;
use App\Models\User;
use App\Multiplayer\Games\WordRace;
use App\Services\Games\WordBank;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Word Race: everyone hunts the same hidden word. Guards the marking of a
 * guess, that nobody can read the answer or another player's letters, and
 * that the first finder wins exactly once.
 */
class WordRaceTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1/multiplayer';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
    }

    public function test_a_guess_is_marked_letter_by_letter(): void
    {
        $this->assertSame(['hit', 'hit', 'hit', 'hit', 'hit'], WordRace::mark('crane', 'crane'));
        $this->assertSame(['miss', 'miss', 'miss', 'miss', 'miss'], WordRace::mark('fuzzy', 'crane'));
        $this->assertSame(['near', 'near', 'near', 'near', 'hit'], WordRace::mark('nacre', 'crane'));

        // A letter is marked only as often as the answer holds it.
        $this->assertSame(['near', 'hit', 'miss', 'miss', 'miss'], WordRace::mark('lemma', 'hello'));
        $this->assertSame(['miss', 'near', 'hit', 'miss', 'miss'], WordRace::mark('allay', 'hello'));
        $this->assertSame(['miss', 'hit', 'hit', 'hit', 'miss'], WordRace::mark('belly', 'hello'));
    }

    public function test_every_answer_is_a_word_a_player_could_type(): void
    {
        $answers = WordBank::raceAnswers();

        $this->assertGreaterThan(1000, count($answers));
        foreach ($answers as $answer) {
            $this->assertSame(5, strlen($answer), $answer);
            $this->assertTrue(WordBank::isWord($answer), $answer);
        }

        $this->assertTrue(WordBank::isWord('Zebra'));
        $this->assertFalse(WordBank::isWord('zzzzz'));
        $this->assertFalse(WordBank::isWord('ab'));
        $this->assertGreaterThan(5000, count(WordBank::common()));
    }

    public function test_three_players_race_and_the_first_finder_wins(): void
    {
        [$room, $alice, $bob, $carol] = $this->startedRoom(3);
        $base = self::API . "/play/rooms/{$room->room_code}";

        $start = $this->as($alice)->postJson("{$base}/start")->assertOk();
        $this->assertSame('playing', $start->json('data.state.phase'));
        $this->assertNull($start->json('data.state.word'));
        $this->assertStringNotContainsString('_secret', $start->getContent());

        $answer = $room->fresh()->game_state['_secret']['word'];
        $wrong = collect(['house', 'plant', 'crumb'])->first(fn ($word) => $word !== $answer);
        $guess = fn (User $user, string $word) => $this->as($user)->postJson("{$base}/action", ['type' => 'guess', 'data' => ['word' => $word]]);

        // Not a word, wrong length, and the same word twice are all refused and cost nothing.
        $guess($alice, 'zzzzz')->assertStatus(422);
        $guess($alice, 'cat')->assertStatus(422);
        $guess($alice, $wrong)->assertOk()->assertJsonPath('data.state.players.0.guesses.0.word', $wrong);
        $guess($alice, strtoupper($wrong))->assertStatus(422);

        // Bob sees how far Alice has got, but not her letters, and not the answer.
        $peek = $this->as($bob)->getJson("{$base}/state")->assertOk();
        $this->assertCount(5, $peek->json('data.state.players.0.guesses.0.marks'));
        $this->assertArrayNotHasKey('word', $peek->json('data.state.players.0.guesses.0'));
        $this->assertStringNotContainsString($answer, $peek->getContent());

        // Bob finds it: he is first, and the rest get a short last stretch.
        $this->travel(20)->seconds();
        $found = $guess($bob, $answer)->assertOk();
        $this->assertSame('playing', $found->json('data.state.phase'));
        $this->assertSame($bob->id, $found->json('data.state.first'));
        $this->assertEqualsWithDelta(
            WordRace::LAST_STRETCH,
            now()->diffInSeconds(\Carbon\Carbon::parse($found->json('data.state.deadline'))),
            2
        );
        $guess($bob, $wrong)->assertStatus(422);

        // Carol finds it later: second place. Alice never does; the clock ends the game.
        $this->travel(5)->seconds();
        $guess($carol, $answer)->assertOk()->assertJsonPath('data.state.phase', 'playing');
        $this->travel(WordRace::LAST_STRETCH)->seconds();

        $final = $this->as($alice)->getJson("{$base}/state")->assertOk();
        $this->assertSame('completed', $final->json('data.room_status'));
        $this->assertSame($answer, $final->json('data.state.word'));
        $this->assertSame($answer, $final->json('data.state.players.1.guesses.0.word'), 'letters are shown once it is over');
        $this->assertSame($bob->id, $final->json('data.result.winner_user_id'));
        $this->assertSame([$bob->id, $carol->id, $alice->id], array_column($final->json('data.result.final_scores'), 'user_id'));

        // No stakes: the winner earns the fixed prize once.
        $this->assertSame(15, $bob->fresh()->earned_tokens_balance);
        $this->assertSame(0, $carol->fresh()->earned_tokens_balance);
        $this->assertSame(1, $bob->transactions()->where('type', 'prize')->count());
    }

    public function test_six_wrong_guesses_each_end_the_game_with_no_winner(): void
    {
        [$room, $alice, $bob] = $this->startedRoom(2);
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk();

        $answer = $room->fresh()->game_state['_secret']['word'];
        $words = collect(['house', 'plant', 'crumb', 'vivid', 'jolly', 'quest', 'mango'])->reject(fn ($word) => $word === $answer)->take(6)->values();

        foreach ([$alice, $bob] as $player) {
            foreach ($words as $word) {
                $last = $this->as($player)->postJson("{$base}/action", ['type' => 'guess', 'data' => ['word' => $word]])->assertOk();
            }
        }

        $this->assertSame('completed', $last->json('data.room_status'));
        $this->assertSame($answer, $last->json('data.state.word'));
        $this->assertNull($last->json('data.result.winner_user_id'));
        $this->assertSame(0, $alice->fresh()->earned_tokens_balance + $bob->fresh()->earned_tokens_balance);
    }

    public function test_the_clock_ends_a_race_nobody_finishes_and_leaving_hands_over_the_win(): void
    {
        [$room, $alice, $bob] = $this->startedRoom(2);
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk();

        $this->travel(WordRace::SECONDS + 1)->seconds();
        $this->as($alice)->postJson("{$base}/action", ['type' => 'guess', 'data' => ['word' => 'house']])->assertStatus(422);
        $this->assertSame('completed', $room->fresh()->status);
        $this->assertNull($room->fresh()->winner_user_id);

        [$second, $carol, $dave] = $this->startedRoom(2, ['carol', 'dave']);
        $this->as($carol)->postJson(self::API . "/play/rooms/{$second->room_code}/start")->assertOk();
        $this->as($dave)->postJson(self::API . "/rooms/{$second->room_code}/leave")->assertOk();

        $this->assertSame('completed', $second->fresh()->status);
        $this->assertSame($carol->id, (int) $second->fresh()->winner_user_id);
    }

    // -------------------------------------------------------------- helpers

    private function startedRoom(int $players, array $names = ['alice', 'bob', 'carol', 'dave']): array
    {
        $users = array_map(fn ($name) => $this->user($name), array_slice($names, 0, $players));

        $room = MultiplayerRoom::create([
            'host_user_id' => $users[0]->id, 'game_id' => Game::where('slug', 'word-race')->firstOrFail()->id,
            'room_name' => 'Race', 'max_players' => 8, 'current_players' => 0, 'status' => 'waiting',
        ]);
        foreach ($users as $seat => $user) {
            $room->addParticipant($user, $seat === 0);
        }
        foreach ($users as $user) {
            $this->as($user)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        }
        $this->as($users[0])->postJson(self::API . "/rooms/{$room->room_code}/start")->assertOk();

        return [$room->fresh(), ...$users];
    }
}
