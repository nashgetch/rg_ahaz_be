<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GeoQuestion;
use App\Models\MultiplayerRoom;
use App\Models\User;
use App\Multiplayer\Games\ClosestWins;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * The shared multiplayer framework and the games built on it: hidden answers
 * stay hidden, the server keeps time and score, and a finished game is
 * recorded and rewarded exactly once, with no stakes.
 */
class ArenaGamesTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1/multiplayer';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();

        foreach (range(1, 12) as $i) {
            GeoQuestion::create([
                'question_id' => "q{$i}", 'question' => "Question {$i}?", 'text_hash' => GeoQuestion::fingerprint("Question {$i}?"),
                'options' => ['A', 'B', 'C', 'D'], 'correct_answer' => 2, 'category' => ['ethiopia', 'africa', 'world'][$i % 3],
                'topic' => 'geography', 'difficulty' => 'easy', 'explanation' => 'Because.', 'points' => 100, 'is_active' => true,
            ]);
        }
    }

    // ----------------------------------------------------------- Quiz Duel

    public function test_quiz_duel_plays_to_a_result_without_leaking_answers(): void
    {
        [$room, $alice, $bob] = $this->startedRoom('quiz-duel');
        $base = self::API . "/play/rooms/{$room->room_code}";

        $start = $this->as($alice)->postJson("{$base}/start")->assertOk();
        $this->assertSame('question', $start->json('data.state.phase'));
        $this->assertSame(1, $start->json('data.state.round'));
        $this->assertStringNotContainsString('_secret', $start->getContent());
        $this->assertStringNotContainsString('"correct"', $start->getContent());

        // Joining again (reload) never restarts the game.
        $this->as($bob)->postJson("{$base}/start")->assertOk()->assertJsonPath('data.state.round', 1);

        for ($round = 1; $round <= 8; $round++) {
            // Alice answers correctly at once; Bob answers wrongly a little later.
            $afterAlice = $this->as($alice)->postJson("{$base}/action", ['type' => 'answer', 'data' => ['choice' => 2]])->assertOk();
            $this->assertSame('question', $afterAlice->json('data.state.phase'), 'waits for the other player');
            $this->assertNull($afterAlice->json('data.state.reveal'));
            $this->as($alice)->postJson("{$base}/action", ['type' => 'answer', 'data' => ['choice' => 0]])->assertStatus(422);

            $this->travel(3)->seconds();
            $reveal = $this->as($bob)->postJson("{$base}/action", ['type' => 'answer', 'data' => ['choice' => 0]])->assertOk();
            $this->assertSame('reveal', $reveal->json('data.state.phase'));
            $this->assertSame(2, $reveal->json('data.state.reveal.correct'));
            // 100 for being right plus most of the speed bonus of 50. (A round's
            // clock starts when it is due, not when a player first looks.)
            $this->assertEqualsWithDelta(145, $reveal->json("data.state.reveal.points.{$alice->id}"), 6);
            $this->assertSame(0, $reveal->json("data.state.reveal.points.{$bob->id}"));

            // The next round begins by itself once the reveal has been shown.
            $this->travel(5)->seconds();
            $next = $this->as($bob)->getJson("{$base}/state")->assertOk();
            $this->assertSame($round < 8 ? $round + 1 : 8, $next->json('data.state.round'));
        }

        $final = $this->as($bob)->getJson("{$base}/state")->assertOk();
        $this->assertSame('completed', $final->json('data.room_status'));
        $this->assertSame($alice->id, $final->json('data.result.winner_user_id'));
        $this->assertEqualsWithDelta(1165, $final->json('data.result.final_scores.0.score'), 40);
        $this->assertSame(0, $final->json('data.result.final_scores.1.score'));

        // No stakes: each paid the entry fee, the winner earned the fixed prize once.
        $this->assertSame(95, $alice->fresh()->tokens_balance);
        $this->assertSame(95, $bob->fresh()->tokens_balance);
        $this->assertSame(15, $alice->fresh()->earned_tokens_balance);
        $this->assertSame(0, $bob->fresh()->earned_tokens_balance);
        $this->assertEquals(0, $alice->fresh()->locked_bet_tokens);
        $this->assertSame(1, $alice->transactions()->where('type', 'prize')->count());

        $this->as($alice)->getJson(self::API . '/history')->assertOk()->assertJsonPath('stats.total_wins', 1);
    }

    public function test_a_round_nobody_answers_times_out_and_the_game_still_finishes(): void
    {
        [$room, $alice, $bob] = $this->startedRoom('quiz-duel');
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk();

        $this->travel(11)->seconds();
        $this->as($alice)->getJson("{$base}/state")->assertOk()->assertJsonPath('data.state.phase', 'reveal');
        $this->as($alice)->postJson("{$base}/action", ['type' => 'answer', 'data' => ['choice' => 2]])->assertStatus(422);

        // Everyone walks away: the sweeper alone carries the game to its end.
        $this->travel(10)->minutes();
        $this->artisan('multiplayer:sweep')->assertSuccessful();

        $this->assertSame('completed', $room->fresh()->status);
    }

    public function test_leaving_hands_the_game_to_the_player_who_stays(): void
    {
        [$room, $alice, $bob] = $this->startedRoom('quiz-duel');
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk();

        $this->as($bob)->postJson(self::API . "/rooms/{$room->room_code}/leave")->assertOk();

        $room->refresh();
        $this->assertSame('completed', $room->status);
        $this->assertSame($alice->id, (int) $room->winner_user_id);
        $this->assertSame(15, $alice->fresh()->earned_tokens_balance);
        $this->as($bob)->getJson(self::API . '/my-active-room')->assertOk()->assertJsonPath('data', null);
    }

    public function test_outsiders_and_bets_are_refused(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('quiz-duel');

        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/propose-bet", ['bet_amount' => 10])->assertStatus(400);
        $this->as($alice)->getJson(self::API . "/rooms/{$room->room_code}")->assertOk()->assertJsonPath('data.allows_bets', false);

        $this->readyAndStart($room, $alice, $bob);
        $this->as($alice)->postJson(self::API . "/play/rooms/{$room->room_code}/start")->assertOk();
        $this->as($this->user('mallory'))->getJson(self::API . "/play/rooms/{$room->room_code}/state")->assertForbidden();
    }

    // -------------------------------------------------------- Closest Wins

    public function test_closest_wins_rewards_the_nearest_guess(): void
    {
        [$room, $alice, $bob] = $this->startedRoom('closest-wins');
        $base = self::API . "/play/rooms/{$room->room_code}";

        $start = $this->as($alice)->postJson("{$base}/start")->assertOk();
        $question = $start->json('data.state.prompt.question');
        $answer = collect(ClosestWins::bank())->firstWhere('question', $question)['answer'];
        $this->assertStringNotContainsString('"answer"', $start->getContent());

        $this->as($alice)->postJson("{$base}/action", ['type' => 'answer', 'data' => ['guess' => 'lots']])->assertStatus(422);
        $this->as($alice)->postJson("{$base}/action", ['type' => 'answer', 'data' => ['guess' => $answer]])->assertOk();
        $reveal = $this->as($bob)->postJson("{$base}/action", ['type' => 'answer', 'data' => ['guess' => $answer + 500]])->assertOk();

        $this->assertEquals($answer, $reveal->json('data.state.reveal.answer'));
        $this->assertSame(150, $reveal->json("data.state.reveal.points.{$alice->id}"), 'closest, and exact');
        $this->assertSame(60, $reveal->json("data.state.reveal.points.{$bob->id}"));
    }

    // ----------------------------------------------------------- Mind Duel

    public function test_mind_duel_is_first_to_three_and_hides_choices_until_both_are_in(): void
    {
        [$room, $alice, $bob] = $this->startedRoom('mind-duel');
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk();

        $play = function (string $a, string $b) use ($base, $alice, $bob) {
            $first = $this->as($alice)->postJson("{$base}/action", ['type' => 'answer', 'data' => ['choice' => $a]])->assertOk();
            $this->assertStringNotContainsString('"answers"', json_encode($first->json('data.state.reveal')));

            // Bob cannot see Alice's choice before making his own.
            $peek = $this->as($bob)->getJson("{$base}/state")->assertOk();
            $this->assertNull($peek->json('data.state.your_answer'));
            $this->assertNull($peek->json('data.state.reveal'));
            $this->assertSame([$alice->id], $peek->json('data.state.answered'));

            $reveal = $this->as($bob)->postJson("{$base}/action", ['type' => 'answer', 'data' => ['choice' => $b]])->assertOk();
            $this->travel(4)->seconds();

            return $reveal->json('data.state.reveal.round_winner');
        };

        $this->assertNull($play('rock', 'rock'), 'a draw scores nothing');
        $this->assertSame($alice->id, $play('rock', 'scissors'));
        $this->assertSame($bob->id, $play('rock', 'paper'));
        $this->assertSame($alice->id, $play('paper', 'rock'));
        $this->assertSame($alice->id, $play('scissors', 'paper'));

        $final = $this->as($alice)->getJson("{$base}/state")->assertOk();
        $this->assertSame('completed', $final->json('data.room_status'));
        $this->assertSame($alice->id, $final->json('data.result.winner_user_id'));
        $this->assertSame(3, $final->json('data.result.final_scores.0.score'));
    }

    public function test_a_duel_room_holds_two_players_only(): void
    {
        $game = Game::where('slug', 'mind-duel')->firstOrFail();

        $this->as($this->user('alice'))->postJson(self::API . '/rooms', [
            'game_id' => $game->id, 'room_name' => 'Duel', 'max_players' => 8, 'game_duration' => 'normal',
        ])->assertOk()->assertJsonPath('data.room.max_players', 2);
    }

    // --------------------------------------------------------- Play now

    public function test_play_now_pairs_two_players_and_starts_the_game_by_itself(): void
    {
        $game = Game::where('slug', 'quiz-duel')->firstOrFail();
        [$alice, $bob] = [$this->user('alice'), $this->user('bob')];

        $waiting = $this->as($alice)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertOk();
        $this->assertFalse($waiting->json('data.matched'));
        $code = $waiting->json('data.room_code');
        $this->assertSame(95, $alice->fresh()->tokens_balance, 'entry fee paid on joining');

        // Asking again does not open a second room.
        $this->as($alice)->postJson(self::API . '/quick-match', ['game_id' => $game->id])
            ->assertStatus(409)->assertJsonPath('data.room_code', $code);

        // Matchmaking rooms are not listed for browsing.
        $this->assertEmpty($this->as($bob)->getJson(self::API . '/rooms?show_all=true')->json('data'));

        $matched = $this->as($bob)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertOk();
        $this->assertTrue($matched->json('data.matched'));
        $this->assertSame($code, $matched->json('data.room_code'));
        $this->assertSame('in_progress', MultiplayerRoom::where('room_code', $code)->value('status'));

        // Both can walk straight into the game.
        $this->as($alice)->postJson(self::API . "/play/rooms/{$code}/start")->assertOk()->assertJsonPath('data.state.phase', 'question');
        $this->as($bob)->postJson(self::API . "/play/rooms/{$code}/start")->assertOk()->assertJsonPath('data.state.round', 1);

        // A third player gets a fresh room rather than the running game.
        $third = $this->as($this->user('carol'))->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertOk();
        $this->assertNotSame($code, $third->json('data.room_code'));
    }

    public function test_races_gather_up_to_eight_and_start_after_a_short_countdown(): void
    {
        $game = Game::where('slug', 'hangman-race')->firstOrFail();
        [$alice, $bob, $carol] = [$this->user('alice'), $this->user('bob'), $this->user('carol')];

        $code = $this->as($alice)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertOk()->json('data.room_code');
        $room = MultiplayerRoom::where('room_code', $code)->firstOrFail();
        $this->assertSame(8, $room->max_players);
        $this->assertArrayNotHasKey('gather_until', $room->game_config, 'alone: no countdown yet');

        // The second player starts the countdown instead of the game.
        $this->assertFalse($this->as($bob)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertOk()->json('data.matched'));
        $this->assertSame('waiting', $room->fresh()->status);
        $this->assertNotNull($room->fresh()->game_config['gather_until']);

        // A third finds the same room while it gathers.
        $this->assertSame($code, $this->as($carol)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->json('data.room_code'));

        // Looking before the countdown ends changes nothing; after it, the race starts with three.
        $this->as($alice)->getJson(self::API . "/rooms/{$code}")->assertOk()->assertJsonPath('data.status', 'waiting');
        $this->travel(21)->seconds();
        $this->as($alice)->getJson(self::API . "/rooms/{$code}")->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->as($carol)->postJson(self::API . "/play/rooms/{$code}/start")->assertOk()->assertJsonCount(3, 'data.state.players');
    }

    public function test_two_players_in_a_play_now_room_can_start_without_waiting(): void
    {
        $game = Game::where('slug', 'hangman-race')->firstOrFail();
        [$alice, $bob, $carol] = [$this->user('alice'), $this->user('bob'), $this->user('carol')];

        $code = $this->as($alice)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->json('data.room_code');

        // Alone, there is nobody to play: Start now waits for a second player.
        $this->as($alice)->postJson(self::API . "/rooms/{$code}/start")->assertStatus(400);

        $this->as($bob)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertOk();

        // Someone who is not at the table cannot start it.
        $this->as($carol)->postJson(self::API . "/rooms/{$code}/start")->assertStatus(403);

        // Any player at the table can, with six seats still open and the countdown running.
        $this->as($bob)->postJson(self::API . "/rooms/{$code}/start")->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->assertSame('in_progress', MultiplayerRoom::where('room_code', $code)->first()->status);

        // A second tap (or the countdown running out) changes nothing.
        $this->as($alice)->postJson(self::API . "/rooms/{$code}/start")->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->as($alice)->postJson(self::API . "/play/rooms/{$code}/start")->assertOk()->assertJsonCount(2, 'data.state.players');
    }

    public function test_a_gathering_room_left_with_one_player_waits_for_another(): void
    {
        $game = Game::where('slug', 'word-race')->firstOrFail();
        [$alice, $bob] = [$this->user('alice'), $this->user('bob')];

        $code = $this->as($alice)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->json('data.room_code');
        $this->as($bob)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertOk();
        $this->as($bob)->postJson(self::API . "/rooms/{$code}/leave")->assertOk();

        $this->travel(21)->seconds();
        $this->as($alice)->getJson(self::API . "/rooms/{$code}")->assertOk()->assertJsonPath('data.status', 'waiting');
        $this->assertArrayNotHasKey('gather_until', MultiplayerRoom::where('room_code', $code)->first()->game_config);
    }

    public function test_a_player_who_is_waiting_can_be_seen_and_joined_by_others(): void
    {
        $game = Game::where('slug', 'quiz-duel')->firstOrFail();
        [$alice, $bob, $carol] = [$this->user('alice'), $this->user('bob'), $this->user('carol')];

        // Nobody is waiting yet.
        $this->assertSame([], $this->as($bob)->getJson(self::API . '/open')->assertOk()->json('data'));
        $this->as($bob)->postJson(self::API . '/join-any')->assertStatus(404);
        $this->assertSame(100, $bob->fresh()->tokens_balance);

        $code = $this->as($alice)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertOk()->json('data.room_code');

        // Bob sees Alice waiting; Alice does not see her own room.
        $open = $this->as($bob)->getJson(self::API . '/open')->assertOk();
        $open->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.room_code', $code)
            ->assertJsonPath('data.0.quick_match', true)
            ->assertJsonPath('data.0.host.name', 'alice')
            ->assertJsonPath('data.0.game.slug', 'quiz-duel')
            ->assertJsonPath('data.0.game.token_cost', 5);
        $this->assertSame([], $this->as($alice)->getJson(self::API . '/open')->assertOk()->json('data'));

        // Joining her by code (the same call a shared link makes) starts the game at once.
        $this->as($bob)->postJson(self::API . "/rooms/{$code}/join")->assertOk()
            ->assertJsonPath('data.matched', true)->assertJsonPath('data.status', 'in_progress');
        $this->assertSame(95, $bob->fresh()->tokens_balance, 'entry fee paid on joining');
        $this->as($bob)->postJson(self::API . "/play/rooms/{$code}/start")->assertOk()->assertJsonPath('data.state.phase', 'question');

        // The room is no longer open, and a seated player cannot take a second seat.
        $this->assertSame([], $this->as($carol)->getJson(self::API . '/open')->assertOk()->json('data'));
        $this->as($bob)->postJson(self::API . '/join-any')->assertStatus(409)->assertJsonPath('data.room_code', $code);
    }

    public function test_join_any_takes_the_game_that_has_waited_longest(): void
    {
        $quiz = Game::where('slug', 'quiz-duel')->firstOrFail();
        $duel = Game::where('slug', 'mind-duel')->firstOrFail();
        [$alice, $bob, $carol, $dave] = [$this->user('alice'), $this->user('bob'), $this->user('carol'), $this->user('dave')];

        $first = $this->as($alice)->postJson(self::API . '/quick-match', ['game_id' => $quiz->id])->assertOk()->json('data.room_code');
        $this->travel(5)->seconds();
        $second = $this->as($bob)->postJson(self::API . '/quick-match', ['game_id' => $duel->id])->assertOk()->json('data.room_code');

        $this->as($carol)->postJson(self::API . '/join-any')->assertOk()
            ->assertJsonPath('data.room_code', $first)->assertJsonPath('data.matched', true);

        // Asking for one game only skips the others.
        $this->as($dave)->postJson(self::API . '/join-any', ['game_id' => $quiz->id])->assertStatus(404);
        $this->as($dave)->postJson(self::API . '/join-any', ['game_id' => $duel->id])->assertOk()->assertJsonPath('data.room_code', $second);

        // A player who cannot afford any open game is not seated.
        $third = $this->as($this->user('erin'))->postJson(self::API . '/quick-match', ['game_id' => $quiz->id])->assertOk()->json('data.room_code');
        $this->as($this->user('poor', 2))->postJson(self::API . '/join-any')->assertStatus(404);
        $this->assertSame('waiting', MultiplayerRoom::where('room_code', $third)->value('status'));
    }

    public function test_play_now_only_pairs_players_who_chose_the_same_rules(): void
    {
        $dama = Game::where('slug', 'dama')->firstOrFail();
        $match = fn (User $user, string $variant) => $this->as($user)
            ->postJson(self::API . '/quick-match', ['game_id' => $dama->id, 'options' => ['variant' => $variant]])->assertOk();

        $first = $match($this->user('alice'), 'egregna');
        $second = $match($this->user('bob'), 'tankegna');
        $this->assertFalse($second->json('data.matched'));
        $this->assertNotSame($first->json('data.room_code'), $second->json('data.room_code'));

        $third = $match($this->user('carol'), 'egregna');
        $this->assertTrue($third->json('data.matched'));
        $this->assertSame($first->json('data.room_code'), $third->json('data.room_code'));
    }

    public function test_cancelling_a_search_refunds_the_entry_fee(): void
    {
        $game = Game::where('slug', 'mind-duel')->firstOrFail();
        $alice = $this->user('alice');

        $code = $this->as($alice)->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertOk()->json('data.room_code');
        $this->assertSame(97, $alice->fresh()->tokens_balance);

        $this->as($alice)->postJson(self::API . "/rooms/{$code}/leave")->assertOk();

        $this->assertSame(100, $alice->fresh()->tokens_balance);
        $this->as($alice)->getJson(self::API . '/my-active-room')->assertOk()->assertJsonPath('data', null);

        // Nobody can be matched into the abandoned room.
        $next = $this->as($this->user('bob'))->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertOk();
        $this->assertFalse($next->json('data.matched'));
        $this->assertNotSame($code, $next->json('data.room_code'));
    }

    public function test_play_now_needs_enough_tokens_and_a_supported_game(): void
    {
        $game = Game::where('slug', 'quiz-duel')->firstOrFail();

        $this->as($this->user('poor', 2))->postJson(self::API . '/quick-match', ['game_id' => $game->id])->assertStatus(400);
        $this->as($this->user('alice'))->postJson(self::API . '/quick-match', ['game_id' => Game::where('slug', 'codebreaker')->value('id')])->assertStatus(400);
    }

    // ---------------------------------------------------------------- Dama

    public function test_the_host_chooses_the_dama_rules_when_creating_the_room(): void
    {
        $game = Game::where('slug', 'dama')->firstOrFail();
        $create = fn (User $host, array $options) => $this->as($host)->postJson(self::API . '/rooms', [
            'game_id' => $game->id, 'room_name' => 'Dama', 'max_players' => 2, 'game_duration' => 'normal',
        ] + $options)->assertOk()->json('data.room.room_code');

        $play = function (string $code, User $host, User $guest) {
            $this->as($guest)->postJson(self::API . "/rooms/{$code}/join")->assertOk();
            $this->readyAndStart(MultiplayerRoom::where('room_code', $code)->firstOrFail(), $host, $guest);

            return $this->as($host)->postJson(self::API . "/play/rooms/{$code}/start")->assertOk();
        };

        $egregna = $play($create($alice = $this->user('alice'), ['options' => ['variant' => 'egregna']]), $alice, $this->user('bob'));
        $egregna->assertJsonPath('data.state.variant', 'egregna');
        $this->assertCount(7, $egregna->json('data.state.legal_moves'));

        // Nothing chosen, or something that is not on offer: the default rules.
        $default = $play($create($carol = $this->user('carol'), []), $carol, $this->user('dave'));
        $default->assertJsonPath('data.state.variant', 'tankegna');

        $bogus = $play($create($erin = $this->user('erin'), ['options' => ['variant' => 'anything']]), $erin, $this->user('frank'));
        $bogus->assertJsonPath('data.state.variant', 'tankegna');

        // The waiting room can show which rules were chosen.
        $code = $create($gina = $this->user('gina'), ['options' => ['variant' => 'egregna']]);
        $this->as($gina)->getJson(self::API . "/rooms/{$code}")->assertOk()->assertJsonPath('data.game_config.options.variant', 'egregna');
    }

    // -------------------------------------------------------------- helpers

    /** @return array{0: MultiplayerRoom, 1: User, 2: User} */
    private function waitingRoom(string $slug): array
    {
        $game = Game::where('slug', $slug)->firstOrFail();
        $alice = $this->user('alice');
        $bob = $this->user('bob');

        $room = MultiplayerRoom::create([
            'host_user_id' => $alice->id, 'game_id' => $game->id, 'room_name' => 'Test room',
            'max_players' => 4, 'current_players' => 0, 'status' => 'waiting',
        ]);
        $room->addParticipant($alice, true);
        $room->addParticipant($bob);

        return [$room->fresh(), $alice, $bob];
    }

    private function startedRoom(string $slug): array
    {
        [$room, $alice, $bob] = $this->waitingRoom($slug);
        $this->readyAndStart($room, $alice, $bob);

        return [$room->fresh(), $alice, $bob];
    }

    private function readyAndStart(MultiplayerRoom $room, User $host, User $guest): void
    {
        $this->as($host)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        $this->as($guest)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        $this->as($host)->postJson(self::API . "/rooms/{$room->room_code}/start")->assertOk();
    }
}
