<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\MultiplayerParticipant;
use App\Models\MultiplayerRoom;
use App\Models\User;
use App\Support\RoomLock;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Guards the multiplayer money and fairness rules: hidden information stays
 * hidden, the server decides every move and score, and bets settle exactly once.
 *
 * Builds its own minimal schema on in-memory SQLite because the project
 * migrations use MySQL-only statements.
 */
class MultiplayerIntegrityTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1/multiplayer';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
    }

    // ---------------------------------------------------------------- leaks

    public function test_generic_room_endpoint_never_exposes_live_game_state(): void
    {
        [$room, $alice] = $this->startedRoom('codebreaker');
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();

        $secret = $room->fresh()->game_state['secret_code'];
        $response = $this->as($alice)->getJson(self::API . "/rooms/{$room->room_code}")->assertOk();

        $this->assertNull($response->json('data.game_state'));
        $this->assertStringNotContainsString('"secret_code"', $response->getContent());
        $this->assertNotEmpty($secret);
    }

    public function test_room_endpoint_still_exposes_the_bet_proposal(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('codebreaker');

        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/propose-bet", ['bet_amount' => 10])->assertOk();

        $this->as($bob)->getJson(self::API . "/rooms/{$room->room_code}")
            ->assertOk()
            ->assertJsonPath('data.game_state.bet_proposal.amount', 10);
    }

    public function test_crazy_status_hides_the_deck_and_opponent_hands(): void
    {
        [$room, $alice, $bob] = $this->startedRoom('crazy');
        $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/start")->assertOk();

        $state = $this->as($bob)->getJson(self::API . "/crazy/rooms/{$room->room_code}/status")
            ->assertOk()
            ->json('data.game_state');

        $this->assertSame(count($state['deck']), $state['deck_count']);
        foreach ($state['deck'] as $card) {
            $this->assertSame(['hidden' => true], $card);
        }

        foreach ($state['players'] as $player) {
            if ($player['user_id'] !== $bob->id) {
                $this->assertSame(['hidden' => true], $player['hand'][0]);
            } else {
                $this->assertArrayHasKey('id', $player['hand'][0]);
            }
        }
    }

    public function test_outsiders_cannot_read_game_status(): void
    {
        [$room, $alice] = $this->startedRoom('crazy');
        $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/start")->assertOk();
        $mallory = $this->user('mallory');

        $this->as($mallory)->getJson(self::API . "/crazy/rooms/{$room->room_code}/status")->assertForbidden();
        $this->as($mallory)->getJson(self::API . "/codebreaker/rooms/{$room->room_code}/status")->assertForbidden();
    }

    // ---------------------------------------------------------------- crazy

    public function test_crazy_rejects_dumping_the_whole_hand_with_forged_card_data(): void
    {
        [$room, $alice, $bob] = $this->startedRoom('crazy');
        $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/start")->assertOk();

        $state = $room->fresh()->game_state;
        $current = $state['players'][$state['current_player']];
        $player = $current['user_id'] === $alice->id ? $alice : $bob;

        // Claim every card in hand is the same king of hearts.
        $forged = array_map(
            fn ($card) => ['id' => $card['id'], 'number' => 'K', 'suit' => 'hearts'],
            $current['hand']
        );

        $this->as($player)
            ->postJson(self::API . "/crazy/rooms/{$room->room_code}/play-card", ['cards' => $forged])
            ->assertStatus(400);

        $after = $room->fresh();
        $this->assertSame('in_progress', $after->status);
        $this->assertNotSame('finished', $after->game_state['phase'] ?? null);
        $this->assertCount(count($current['hand']), $after->game_state['players'][$state['current_player']]['hand']);
    }

    public function test_crazy_rejects_cards_that_are_not_in_the_hand_or_repeated(): void
    {
        [$room, $alice, $bob] = $this->startedRoom('crazy');
        $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/start")->assertOk();

        $state = $room->fresh()->game_state;
        $current = $state['players'][$state['current_player']];
        $player = $current['user_id'] === $alice->id ? $alice : $bob;
        $cardId = $current['hand'][0]['id'];

        $this->as($player)->postJson(self::API . "/crazy/rooms/{$room->room_code}/play-card", [
            'cards' => [['id' => $state['deck'][0]['id']]],
        ])->assertStatus(400);

        $this->as($player)->postJson(self::API . "/crazy/rooms/{$room->room_code}/play-card", [
            'cards' => [['id' => $cardId], ['id' => $cardId]],
        ])->assertStatus(422);
    }

    public function test_crazy_win_settles_the_pot_exactly_once(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('crazy');
        $this->acceptBet($room, $alice, $bob, 10);
        $this->readyAndStart($room, $alice, $bob);
        $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/start")->assertOk();

        // Leave the current player holding a single card and let them play it.
        $room->refresh();
        $state = $room->game_state;
        $index = $state['current_player'];
        $state['players'][$index]['hand'] = [$state['players'][$index]['hand'][0]];
        $room->update(['game_state' => $state]);

        $winner = $state['players'][$index]['user_id'] === $alice->id ? $alice : $bob;
        $loser = $winner->is($alice) ? $bob : $alice;
        $lastCard = $state['players'][$index]['hand'][0];

        $this->as($winner)->postJson(self::API . "/crazy/rooms/{$room->room_code}/play-card", [
            'cards' => [['id' => $lastCard['id']]],
        ])->assertOk();

        // Further status polls and replayed requests must not pay out again.
        $this->as($loser)->getJson(self::API . "/crazy/rooms/{$room->room_code}/status")->assertOk();
        $this->as($winner)->getJson(self::API . "/crazy/rooms/{$room->room_code}/status")->assertOk();
        $this->as($winner)->postJson(self::API . "/crazy/rooms/{$room->room_code}/play-card", [
            'cards' => [['id' => $lastCard['id']]],
        ])->assertStatus(400);

        $this->assertSettled($room, $winner, $loser, stake: 10, entryFee: 15);
    }

    public function test_crazy_play_now_pairs_players_and_the_winner_takes_the_fixed_prize(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $crazy = Game::where('slug', 'crazy')->firstOrFail();

        $code = $this->as($alice)->postJson(self::API . '/quick-match', ['game_id' => $crazy->id])->assertOk()->json('data.room_code');
        $this->as($bob)->postJson(self::API . '/quick-match', ['game_id' => $crazy->id])->assertOk()
            ->assertJsonPath('data.room_code', $code)
            ->assertJsonPath('data.matched', true);

        $room = MultiplayerRoom::where('room_code', $code)->firstOrFail();
        $this->as($alice)->postJson(self::API . "/crazy/rooms/{$code}/start")->assertOk();

        $room->refresh();
        $state = $room->game_state;
        $index = $state['current_player'];
        $state['players'][$index]['hand'] = [$state['players'][$index]['hand'][0]];
        $room->update(['game_state' => $state]);
        $winner = $state['players'][$index]['user_id'] === $alice->id ? $alice : $bob;
        $loser = $winner->is($alice) ? $bob : $alice;

        $this->as($winner)->postJson(self::API . "/crazy/rooms/{$code}/play-card", [
            'cards' => [['id' => $state['players'][$index]['hand'][0]['id']]],
        ])->assertOk();
        $this->as($winner)->getJson(self::API . "/crazy/rooms/{$code}/status")->assertOk();

        $prize = (int) $crazy->getConfigValue('winner_prize');
        $this->assertSame('completed', $room->fresh()->status);
        $this->assertSame($prize, (int) $winner->fresh()->earned_tokens_balance);
        $this->assertSame(0, (int) $loser->fresh()->earned_tokens_balance);
        $scores = collect($room->fresh()->final_scores)->keyBy('user_id');
        $this->assertSame($prize, $scores[$winner->id]['tokens_change']);
    }

    // --------------------------------------------------------- code breaker

    public function test_codebreaker_bet_is_paid_to_the_highest_score_once(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('codebreaker');
        $this->acceptBet($room, $alice, $bob, 10);

        $room->refresh();
        $this->assertTrue($room->has_active_bets);
        $this->assertEquals(20, $room->total_bet_pool);
        $this->assertEquals(10, $alice->fresh()->locked_bet_tokens);
        $this->assertEquals(10, $room->participants()->where('user_id', $bob->id)->value('locked_tokens'));

        $this->readyAndStart($room, $alice, $bob);
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();
        $this->as($bob)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();

        $secret = $room->fresh()->game_state['secret_code'];

        // Bob gives up first; Alice then solves. Score decides, not finishing order.
        $this->as($bob)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/forfeit")->assertOk();
        $this->assertSame('in_progress', $room->fresh()->status);

        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/guess", ['guess' => $secret])
            ->assertOk()
            ->assertJsonPath('data.is_correct', true);

        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/guess", ['guess' => $secret])
            ->assertStatus(400);

        $this->assertSettled($room, $alice, $bob, stake: 10, entryFee: 5);

        $final = $room->fresh()->final_scores;
        $this->assertSame($alice->id, $final[0]['user_id']);
        $this->assertSame(10, $final[0]['tokens_change']);
        $this->assertSame(-10, $final[1]['tokens_change']);
    }

    public function test_codebreaker_restart_does_not_reset_attempts(): void
    {
        [$room, $alice] = $this->startedRoom('codebreaker');
        $start = self::API . "/codebreaker/rooms/{$room->room_code}/start";
        $guess = self::API . "/codebreaker/rooms/{$room->room_code}/guess";

        $this->as($alice)->postJson($start)->assertOk();
        $wrong = $this->wrongGuess($room->fresh()->game_state['secret_code']);

        for ($attempt = 1; $attempt <= 7; $attempt++) {
            $this->as($alice)->postJson($start)->assertOk();
            $this->as($alice)->postJson($guess, ['guess' => $wrong])->assertOk()->assertJsonPath('data.attempt', $attempt);
        }

        $this->as($alice)->postJson($start)
            ->assertOk()
            ->assertJsonPath('data.your_progress.attempts', 7);
        $this->as($alice)->postJson($guess, ['guess' => $wrong])->assertStatus(400);
    }

    public function test_codebreaker_ignores_the_clients_clock(): void
    {
        [$room, $alice] = $this->startedRoom('codebreaker');
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();

        $room->refresh();
        $state = $room->game_state;
        $state['started_at'] = now()->subSeconds(200)->toISOString();
        $room->update(['game_state' => $state]);

        $score = $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/guess", [
            'guess' => $state['secret_code'],
            'time_taken' => 0,
        ])->assertOk()->json('data.score');

        // 2000 minus half a point per elapsed second, measured by the server.
        $this->assertEqualsWithDelta(1900, $score, 2);
    }

    public function test_codebreaker_cannot_be_started_before_the_host_starts_the_room(): void
    {
        [$room, $alice] = $this->waitingRoom('codebreaker');

        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertStatus(400);
        $this->assertArrayNotHasKey('secret_code', $room->fresh()->game_state ?? []);
    }

    // ------------------------------------------------ timers and leaving

    public function test_crazy_turn_that_runs_out_is_played_by_the_server(): void
    {
        [$room, $alice, $bob] = $this->startedRoom('crazy');
        $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/start")->assertOk();

        $state = $room->fresh()->game_state;
        $this->assertNotEmpty($state['turn_deadline']);
        $seat = $state['current_player'];
        $slowPlayer = $state['players'][$seat]['user_id'];
        $cards = count($state['players'][$seat]['hand']);
        $other = $slowPlayer === $alice->id ? $bob : $alice;

        // Before the deadline nothing happens.
        $this->as($other)->getJson(self::API . "/crazy/rooms/{$room->room_code}/status")->assertOk();
        $this->assertSame($seat, $room->fresh()->game_state['current_player']);

        $this->travel(40)->seconds();
        $this->as($other)->getJson(self::API . "/crazy/rooms/{$room->room_code}/status")->assertOk();

        $after = $room->fresh()->game_state;
        $this->assertNotSame($seat, $after['current_player'], 'turn passed on');
        $this->assertCount($cards + 1, $after['players'][$seat]['hand'], 'the absent player drew a card');
        $this->assertSame(1, $after['players'][$seat]['missed_turns']);
        $this->assertSame($other->id, $after['players'][$after['current_player']]['user_id']);
    }

    public function test_crazy_player_who_keeps_missing_turns_forfeits_and_the_pot_is_settled(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('crazy');
        $this->acceptBet($room, $alice, $bob, 10);
        $this->readyAndStart($room, $alice, $bob);
        $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/start")->assertOk();

        // Bob never plays. Alice keeps the game alive by drawing and passing.
        for ($round = 0; $round < 12 && $room->fresh()->status === 'in_progress'; $round++) {
            $state = $room->fresh()->game_state;
            if ($state['players'][$state['current_player']]['user_id'] === $alice->id) {
                $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/draw-card")->assertOk();
                $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/yelegnm")->assertOk();
            } else {
                $this->travel(40)->seconds();
                $this->artisan('multiplayer:sweep')->assertSuccessful();
            }
        }

        $this->assertSettled($room, $alice, $bob, stake: 10, entryFee: 15);
        $this->assertTrue($room->fresh()->game_state['won_by_forfeit']);
    }

    public function test_leaving_a_running_crazy_game_forfeits_and_the_others_play_on(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('crazy');
        $carol = $this->user('carol');
        $room->addParticipant($carol);
        $this->as($carol)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        $this->readyAndStart($room, $alice, $bob);
        $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/start")->assertOk();

        $this->as($carol)->postJson(self::API . "/rooms/{$room->room_code}/leave")->assertOk();

        $state = $room->fresh()->game_state;
        $this->assertSame('playing', $state['phase']);
        $this->assertEqualsCanonicalizing([$alice->id, $bob->id], array_column($state['players'], 'user_id'));
        $this->assertContains($state['players'][$state['current_player']]['user_id'], [$alice->id, $bob->id]);
        $this->assertSame(104, count($state['deck']) + array_sum(array_map(fn ($p) => count($p['hand']), $state['players'])) + count($state['discard_pile']));

        // Carol's seat stays on record but she is free to play elsewhere.
        $this->assertSame('finished', $room->participants()->where('user_id', $carol->id)->value('status'));
        $this->as($carol)->getJson(self::API . '/my-active-room')->assertOk()->assertJsonPath('data', null);

        // When the next player leaves too, the last one standing wins.
        $this->as($bob)->postJson(self::API . "/rooms/{$room->room_code}/leave")->assertOk();
        $this->assertSame('completed', $room->fresh()->status);
        $this->assertSame($alice->id, (int) $room->fresh()->winner_user_id);
    }

    public function test_host_can_start_without_a_player_who_never_got_ready(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('crazy');
        $carol = $this->user('carol');
        $room->addParticipant($carol);
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        $this->as($bob)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();

        // Asked plainly, the host is told who is holding things up.
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/start")
            ->assertStatus(400)
            ->assertJsonPath('data.not_ready', ['carol']);

        // Only the host, once ready, may leave anyone out.
        $this->as($bob)->postJson(self::API . "/rooms/{$room->room_code}/start", ['without_unready' => true])->assertStatus(403);

        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/start", ['without_unready' => true])->assertOk();

        $room->refresh();
        $this->assertSame('in_progress', $room->status);
        $this->assertSame(2, (int) $room->current_players);
        $this->assertFalse($room->participants()->where('user_id', $carol->id)->exists());
        // Carol never paid in, so she has lost nothing and is free to play elsewhere.
        $this->assertSame(100, (int) $carol->fresh()->tokens_balance);
        $this->as($carol)->getJson(self::API . '/my-active-room')->assertOk()->assertJsonPath('data', null);
    }

    public function test_the_host_cannot_leave_everyone_out(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('crazy');
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();

        // One ready player is not a game.
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/start", ['without_unready' => true])->assertStatus(400);
        $this->assertSame('waiting', $room->fresh()->status);
    }

    public function test_pending_invitations_do_not_hold_up_the_start(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('crazy');
        $dan = $this->user('dan');
        MultiplayerParticipant::create(['room_id' => $room->id, 'user_id' => $dan->id, 'status' => 'invited', 'joined_at' => now()]);

        $this->readyAndStart($room, $alice, $bob);
        $this->assertSame('in_progress', $room->fresh()->status);
    }

    public function test_a_seated_player_is_told_which_game_and_can_leave_it_to_play_another(): void
    {
        [$running, , $bob] = $this->startedRoom('crazy');
        [$other] = $this->waitingRoom('codebreaker');

        // Joining any room while seated in a running game names that game...
        $this->as($bob)->postJson(self::API . "/rooms/{$other->room_code}/join")
            ->assertStatus(409)
            ->assertJsonPath('data.seated_elsewhere', true)
            ->assertJsonPath('data.room_code', $running->room_code)
            ->assertJsonPath('data.room_status', 'in_progress')
            ->assertJsonPath('data.game_slug', 'crazy');

        // ...and so does opening a new room.
        $this->as($bob)->postJson(self::API . '/rooms', [
            'game_id' => $other->game_id, 'room_name' => 'Mine', 'max_players' => 2, 'game_duration' => 'normal',
        ])->assertStatus(409)->assertJsonPath('data.room_code', $running->room_code);

        // Leaving the running game (before it was even dealt) frees the seat at once.
        $this->as($bob)->postJson(self::API . "/rooms/{$running->room_code}/leave")->assertOk();
        $this->as($bob)->getJson(self::API . '/my-active-room')->assertOk()->assertJsonPath('data', null);
        $this->as($bob)->postJson(self::API . "/rooms/{$other->room_code}/join")->assertOk();
    }

    public function test_codebreaker_ends_when_the_clock_runs_out_even_if_nobody_acts(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('codebreaker');
        $this->acceptBet($room, $alice, $bob, 10);
        $this->readyAndStart($room, $alice, $bob);
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();
        $this->as($bob)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();

        // Alice makes one wrong guess, Bob does nothing; both then go idle.
        $wrong = $this->wrongGuess($room->fresh()->game_state['secret_code']);
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/guess", ['guess' => $wrong])->assertOk();

        $this->travel(6)->minutes();
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/guess", ['guess' => $wrong])->assertStatus(400);

        $fresh = $room->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertNotNull($fresh->winner_user_id);
        $this->assertEquals(0, $alice->fresh()->locked_bet_tokens);
        $this->assertEquals(0, $bob->fresh()->locked_bet_tokens);
    }

    public function test_leaving_a_running_codebreaker_game_hands_the_pot_to_whoever_stays(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('codebreaker');
        $this->acceptBet($room, $alice, $bob, 10);
        $this->readyAndStart($room, $alice, $bob);
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();
        $this->as($bob)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();

        $this->as($bob)->postJson(self::API . "/rooms/{$room->room_code}/leave")->assertOk();
        $this->assertSame('in_progress', $room->fresh()->status);

        $secret = $room->fresh()->game_state['secret_code'];
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/guess", ['guess' => $secret])->assertOk();

        $this->assertSettled($room, $alice, $bob, stake: 10, entryFee: 5);
    }

    public function test_sweeper_closes_idle_waiting_rooms_and_refunds_everyone(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('codebreaker');
        $this->acceptBet($room, $alice, $bob, 10);
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        $this->assertSame(95, $alice->fresh()->tokens_balance);

        $this->artisan('multiplayer:sweep')->assertSuccessful();
        $this->assertSame('waiting', $room->fresh()->status, 'a fresh room is left alone');

        $this->travel(45)->minutes();
        $this->artisan('multiplayer:sweep')->assertSuccessful();

        $this->assertSame('cancelled', $room->fresh()->status);
        $this->assertSame(100, $alice->fresh()->tokens_balance);
        $this->assertSame(100, $bob->fresh()->tokens_balance);
        $this->assertEquals(0, $alice->fresh()->locked_bet_tokens);
        $this->assertEquals(0, $bob->fresh()->locked_bet_tokens);
        $this->as($alice)->getJson(self::API . '/my-active-room')->assertOk()->assertJsonPath('data', null);
    }

    // ---------------------------------------------------------------- lobby

    public function test_clients_cannot_report_their_own_score(): void
    {
        [$room, $alice] = $this->startedRoom('codebreaker');
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();

        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/progress", [
            'progress' => ['attempts' => 0], 'score' => 1000000000,
        ])->assertStatus(400);
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/finish", ['final_score' => 1000000000])
            ->assertStatus(400);

        $this->assertSame(0, $room->participants()->where('user_id', $alice->id)->value('score'));
    }

    public function test_host_cannot_start_until_everyone_is_ready(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('codebreaker');
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();

        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/start")->assertStatus(400);

        $this->as($bob)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/start")->assertOk();
    }

    public function test_ready_charges_the_entry_fee_once(): void
    {
        [$room, $alice] = $this->waitingRoom('codebreaker');

        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();

        $this->assertSame(95, $alice->fresh()->tokens_balance);
    }

    public function test_actions_for_a_room_are_refused_while_another_is_in_flight(): void
    {
        [$room, $alice] = $this->waitingRoom('codebreaker');

        // Simulate another request for the same room that has not finished yet.
        $inFlight = RoomLock::for($room->room_code);
        $this->assertTrue($inFlight->get());

        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertStatus(409);
        $this->assertSame(100, $alice->fresh()->tokens_balance);

        // Reads are never blocked.
        $this->as($alice)->getJson(self::API . "/rooms/{$room->room_code}")->assertOk();

        $inFlight->release();
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
    }

    public function test_lobby_actions_notify_the_room_and_only_on_success(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\RoomStateChanged::class]);
        [$room, $alice, $bob] = $this->waitingRoom('codebreaker');

        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        \Illuminate\Support\Facades\Event::assertDispatched(
            \App\Events\RoomStateChanged::class,
            fn ($event) => $event->roomCode === $room->room_code && $event->type === 'ready' && $event->userId === $alice->id
        );

        // A refused action and a read announce nothing.
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/start")->assertStatus(400);
        $this->as($bob)->getJson(self::API . "/rooms/{$room->room_code}")->assertOk();
        \Illuminate\Support\Facades\Event::assertDispatchedTimes(\App\Events\RoomStateChanged::class, 1);
    }

    public function test_private_room_can_be_previewed_and_joined_only_with_its_password(): void
    {
        [$room, $alice] = $this->waitingRoom('codebreaker');
        $room->update(['is_private' => true, 'password' => \Illuminate\Support\Facades\Hash::make('secret1')]);
        $carol = $this->user('carol');

        $preview = $this->as($carol)->getJson(self::API . "/rooms/{$room->room_code}")->assertOk();
        $this->assertTrue($preview->json('data.requires_password'));
        $this->assertSame([], $preview->json('data.participants'));
        $this->assertStringNotContainsString('password":"', $preview->getContent());

        $this->as($carol)->postJson(self::API . "/rooms/{$room->room_code}/join", ['password' => 'wrong'])->assertStatus(401);
        $this->as($carol)->postJson(self::API . "/rooms/{$room->room_code}/join", ['password' => 'secret1'])->assertOk();
    }

    public function test_history_reports_lifetime_totals_and_the_players_result(): void
    {
        [$room, $alice, $bob] = $this->startedRoom('codebreaker');
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();
        $this->as($bob)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/start")->assertOk();
        $secret = $room->fresh()->game_state['secret_code'];
        $this->as($bob)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/forfeit")->assertOk();
        $this->as($alice)->postJson(self::API . "/codebreaker/rooms/{$room->room_code}/guess", ['guess' => $secret])->assertOk();

        $this->as($alice)->getJson(self::API . '/history')
            ->assertOk()
            ->assertJsonPath('stats.total_games', 1)
            ->assertJsonPath('stats.total_wins', 1)
            ->assertJsonPath('data.0.betting_info.user_was_winner', true)
            ->assertJsonPath('data.0.leaderboard.0.user_id', $alice->id);

        $this->as($bob)->getJson(self::API . '/history')
            ->assertOk()
            ->assertJsonPath('stats.total_wins', 0)
            ->assertJsonPath('data.0.betting_info.user_was_winner', false);
    }

    public function test_leaving_before_the_game_refunds_fee_and_releases_stake(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('codebreaker');
        $this->acceptBet($room, $alice, $bob, 10);
        $this->as($bob)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        $this->assertSame(95, $bob->fresh()->tokens_balance);

        $this->as($bob)->postJson(self::API . "/rooms/{$room->room_code}/leave")->assertOk();

        $bob->refresh();
        $this->assertSame(100, $bob->tokens_balance);
        $this->assertEquals(0, $bob->locked_bet_tokens);
        $this->assertEquals(10, $room->fresh()->total_bet_pool);
    }

    public function test_pending_invitations_are_not_dealt_in_or_charged(): void
    {
        [$room, $alice, $bob] = $this->waitingRoom('crazy');
        $carol = $this->user('carol');
        MultiplayerParticipant::create([
            'room_id' => $room->id, 'user_id' => $carol->id, 'status' => 'invited', 'joined_at' => now(),
        ]);

        $this->acceptBet($room, $alice, $bob, 10);
        $this->assertEquals(0, $carol->fresh()->locked_bet_tokens);

        $this->readyAndStart($room, $alice, $bob);
        $this->as($alice)->postJson(self::API . "/crazy/rooms/{$room->room_code}/start")->assertOk();

        $this->assertCount(2, $room->fresh()->game_state['players']);
        $this->assertSame('invited', $room->participants()->where('user_id', $carol->id)->value('status'));
    }

    // -------------------------------------------------------------- helpers

    private function assertSettled(MultiplayerRoom $room, User $winner, User $loser, int $stake, int $entryFee): void
    {
        $room->refresh();
        $winner->refresh();
        $loser->refresh();

        $this->assertSame('completed', $room->status);
        $this->assertSame($winner->id, (int) $room->winner_user_id);
        $this->assertFalse($room->has_active_bets);

        // Each player paid one entry fee and one stake; the winner earned the pot once.
        $this->assertSame(100 - $entryFee - $stake, $winner->tokens_balance);
        $this->assertSame(100 - $entryFee - $stake, $loser->tokens_balance);
        $this->assertSame($stake * 2, $winner->earned_tokens_balance);
        $this->assertSame(0, $loser->earned_tokens_balance);

        $this->assertEquals(0, $winner->locked_bet_tokens);
        $this->assertEquals(0, $loser->locked_bet_tokens);
        $this->assertSame(1, $winner->transactions()->where('type', 'prize')->count());
    }

    private function wrongGuess(string $secret): string
    {
        foreach (['0123', '4567', '8901'] as $candidate) {
            if ($candidate !== $secret) {
                return $candidate;
            }
        }

        return '2345';
    }

    /** @return array{0: MultiplayerRoom, 1: User, 2: User} */
    private function waitingRoom(string $slug): array
    {
        $game = Game::where('slug', $slug)->firstOrFail();
        $alice = $this->user('alice');
        $bob = $this->user('bob');

        $room = MultiplayerRoom::create([
            'host_user_id' => $alice->id,
            'game_id' => $game->id,
            'room_name' => 'Test room',
            'max_players' => 4,
            'current_players' => 0,
            'status' => 'waiting',
        ]);
        $room->addParticipant($alice, true);
        $room->addParticipant($bob);

        return [$room->fresh(), $alice, $bob];
    }

    /** @return array{0: MultiplayerRoom, 1: User, 2: User} */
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

    private function acceptBet(MultiplayerRoom $room, User $proposer, User $other, int $amount): void
    {
        $this->as($proposer)->postJson(self::API . "/rooms/{$room->room_code}/propose-bet", ['bet_amount' => $amount])->assertOk();
        $this->as($other)->postJson(self::API . "/rooms/{$room->room_code}/respond-bet", ['response' => 'accept'])
            ->assertOk()
            ->assertJsonPath('data.final_status', 'accepted');
    }
}
