<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\MultiplayerRoom;
use App\Models\User;
use App\Multiplayer\GameRuleException;
use App\Multiplayer\Games\AyaJibo;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Aya Jibo: walk the village, do chores, the hyena pounces on whoever it finds,
 * bodies are reported, the bell calls a meeting, and the village votes. You see
 * only who is at your place; the winning side splits a pool real players fund.
 */
class AyaJiboTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1/multiplayer';
    private Carbon $now;
    private AyaJibo $game;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
        $this->now = Carbon::parse('2026-12-09 20:00:00');
        Carbon::setTestNow($this->now);
        $this->game = new AyaJibo();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A table of humans 1..n plus computer villagers who stand still unless told otherwise. */
    private function fresh(int $humans = 2, int $hyena = 1): array
    {
        $players = array_map(fn ($i) => ['user_id' => $i, 'username' => "p{$i}"], range(1, $humans));
        $state = $this->game->start($players, $this->now);
        foreach ($state['players'] as $player) {
            $state['_secret']['roles'][$player['user_id']] = AyaJibo::VILLAGER;
        }
        $state['_secret']['roles'][$hyena] = AyaJibo::HYENA;
        $state['_secret']['cooldown'] = [$hyena => $this->ms(AyaJibo::FIRST_COOLDOWN_MS / 1000)];
        $state['tasks']['total'] = (count($state['players']) - 1) * AyaJibo::TASKS_EACH;

        return $this->freezeBots($state);
    }

    private function freezeBots(array $state): array
    {
        foreach (array_keys($state['_secret']['bots']) as $id) {
            $state['_secret']['bots'][$id]['next'] = $this->ms(3600);
        }

        return $state;
    }

    private function ms(float $seconds): int
    {
        return (int) ($this->now->getTimestampMs() + $seconds * 1000);
    }

    private function at(float $seconds): Carbon
    {
        return Carbon::createFromTimestampMs($this->ms($seconds));
    }

    /** Put someone at a place, already there. */
    private function place(array $state, int $id, string $place): array
    {
        $state['_secret']['pos'][$id] = ['place' => $place, 'path' => [$place], 'depart' => $this->ms(0), 'arrive' => $this->ms(0)];

        return $state;
    }

    private function act(array $state, int $id, string $action, array $data, float $seconds): array
    {
        Carbon::setTestNow($this->at($seconds));
        $state = $this->game->act($state, $id, $action, $data, $this->at($seconds));
        unset($state['_announce']);

        return $state;
    }

    private function bots(array $state): array
    {
        return array_values(array_filter(array_column($state['players'], 'user_id'), fn ($id) => $id < 0));
    }

    public function test_the_table_is_filled_and_roles_and_places_stay_secret(): void
    {
        $state = $this->game->start([['user_id' => 1, 'username' => 'p1'], ['user_id' => 2, 'username' => 'p2']], $this->now);

        $this->assertSame('playing', $state['phase']);
        $this->assertCount(6, $state['players']);
        $this->assertSame(['hyena' => 1, 'villager' => 5], array_count_values($state['_secret']['roles']));
        $this->assertSame(5 * AyaJibo::TASKS_EACH, $state['tasks']['total']);
        $this->assertSame(2, $this->game->start(array_map(fn ($i) => ['user_id' => $i, 'username' => "p{$i}"], range(1, 7)), $this->now)['hyena_count']);

        $view = $this->game->view($state, 1);
        $this->assertArrayNotHasKey('_secret', $view);
        $this->assertNull($view['roles']);
        $this->assertCount(AyaJibo::TASKS_EACH, $view['you']['tasks']);
        // Everyone starts together at the Demera, so everyone is in sight.
        $this->assertCount(5, $view['people']);
    }

    public function test_walking_takes_time_along_the_paths_and_you_see_only_your_place(): void
    {
        $state = $this->fresh();
        $this->assertSame(['well', 'coffee'], AyaJibo::route('well', 'coffee'));
        $this->assertSame(['well', 'bonfire', 'market'], AyaJibo::route('well', 'market'));

        $state = $this->act($state, 2, 'move', ['place' => 'well'], 1);
        $pos = $state['_secret']['pos'][2];
        $this->assertSame(['bonfire', 'well'], $pos['path']);
        $this->assertGreaterThan($this->ms(2), $pos['arrive']);

        // No new orders until you get there.
        try {
            $this->act($state, 2, 'move', ['place' => 'river'], 1.5);
            $this->fail('moved while walking');
        } catch (GameRuleException) {
        }

        Carbon::setTestNow($this->at(10));
        $view = $this->game->view($state, 2);
        $this->assertSame([], $view['people'], 'nobody else is at the well');

        // Back at the Demera, the one who walked away is gone from sight.
        $this->assertNotContains(2, array_column($this->game->view($state, 1)['people'], 'user_id'));
    }

    public function test_chores_need_the_place_and_a_moment_and_finishing_them_all_wins(): void
    {
        $state = $this->fresh(3, 3);
        $task = $state['_secret']['tasks'][2][0];
        $state = $this->place($state, 2, $task['place'] === 'mill' ? 'well' : 'mill');

        try {
            $this->act($state, 2, 'task', ['index' => 0], 5);
            $this->fail('did a chore from the wrong place');
        } catch (GameRuleException) {
        }

        $state = $this->place($state, 2, $task['place']);
        try {
            $this->act($state, 2, 'task', ['index' => 0], 1);
            $this->fail('finished a chore too fast');
        } catch (GameRuleException) {
        }

        $state['tasks']['done'] = $state['tasks']['total'] - 1;
        $over = $this->act($state, 2, 'task', ['index' => 0], 4);
        $this->assertSame('finished', $over['phase']);
        $this->assertSame('villagers', $over['winner_team']);
        $this->assertSame('chores', $over['end_reason']);
        $this->assertEqualsCanonicalizing([1, 2], $this->game->result($over)['winners']);

        // The hyena only pretends.
        $hyenaTask = $state['_secret']['tasks'][3][0];
        $state = $this->place($state, 3, $hyenaTask['place']);
        $this->expectException(GameRuleException::class);
        $this->act($state, 3, 'task', ['index' => 0], 4);
    }

    public function test_the_hyena_pounces_at_its_place_and_the_death_stays_hidden_until_found(): void
    {
        [$a, $b] = [-1, -2];
        $state = $this->fresh(2, 1);
        $state = $this->place($state, 1, 'river');
        $state = $this->place($state, 2, 'river');
        $state = $this->place($state, $a, 'river');
        $state = $this->place($state, $b, 'mill');

        // Too early: the first chance comes after a while.
        try {
            $this->act($state, 1, 'pounce', ['target' => 2], 2);
            $this->fail('pounced before the cooldown');
        } catch (GameRuleException) {
        }
        try {
            $this->act($state, 1, 'pounce', ['target' => $b], 20);
            $this->fail('pounced on someone elsewhere');
        } catch (GameRuleException) {
        }

        $state = $this->act($state, 1, 'pounce', ['target' => 2], 20);
        $this->assertFalse($state['_secret']['alive'][2]);
        $this->assertSame([$a], $state['_secret']['kills'][0]['witnesses']);

        Carbon::setTestNow($this->at(21));
        // The victim is a ghost; at the river the body is seen; at the mill it is not.
        $this->assertTrue($this->game->view($state, 2)['you']['ghost']);
        $this->assertCount(1, $this->game->view($state, $a)['bodies']);
        $this->assertSame([], $this->game->view($state, $b)['bodies']);
        $this->assertNull($state['players'][1]['fallen_round'], 'nobody knows yet');

        // The next chance is a while off.
        $state = $this->place($state, 1, 'mill');
        $this->expectException(GameRuleException::class);
        $this->act($state, 1, 'pounce', ['target' => $b], 25);
    }

    public function test_a_report_calls_the_meeting_where_the_village_votes(): void
    {
        $state = $this->fresh(3, 3);
        $bots = $this->bots($state);
        $state = $this->place($state, 3, 'river');
        $state = $this->place($state, $bots[0], 'river');
        $state = $this->act($state, 3, 'pounce', ['target' => $bots[0]], 20);

        $state = $this->place($state, 1, 'river');
        $meeting = $this->act($state, 1, 'report', [], 22);
        $this->assertSame('meeting', $meeting['phase']);
        $this->assertSame($bots[0], $meeting['meeting']['victim']);
        $this->assertSame([$bots[0]], $meeting['meeting']['fallen']);
        $this->assertSame(1, $meeting['players'][3]['fallen_round']);
        // The computer villagers who are left each say something.
        $this->assertCount(2, $meeting['chat']);

        // Two people vote the hyena; the computer villagers follow them.
        $voted = $this->act($meeting, 1, 'vote', ['target' => 3], 25);
        $voted = $this->act($voted, 2, 'vote', ['target' => 3], 25);
        $voted = $this->act($voted, 3, 'vote', ['target' => 1], 25);
        $this->assertSame('verdict', $voted['phase']);
        $this->assertSame(3, $voted['verdict']['ejected']);
        $this->assertTrue($voted['players'][2]['was_hyena']);

        $over = $this->game->tick($voted, $this->at(25 + AyaJibo::VERDICT));
        $this->assertSame('villagers', $over['winner_team']);
        $this->assertSame('caught', $over['end_reason']);
    }

    public function test_after_the_verdict_everyone_gathers_at_the_demera_again(): void
    {
        $state = $this->fresh(3, 3);
        $state = $this->place($state, 1, 'mill');
        $state = $this->act($state, 2, 'move', ['place' => 'well'], 16);
        Carbon::setTestNow($this->at(30));
        $state = $this->place($state, 2, 'bonfire');
        $meeting = $this->act($state, 2, 'bell', [], 30);
        $this->assertSame('bell', $meeting['meeting']['reason']);
        $this->assertSame([2], $meeting['bells_used']);

        $left = $meeting['play_left_ms'];
        $verdict = $this->game->tick($meeting, $this->at(30 + AyaJibo::MEETING));
        $this->assertSame('verdict', $verdict['phase']);
        $back = $this->game->tick($verdict, $this->at(30 + AyaJibo::MEETING + AyaJibo::VERDICT));
        $this->assertSame('playing', $back['phase']);
        $this->assertSame('bonfire', $back['_secret']['pos'][1]['place']);
        // The night clock picked up where it stopped.
        $this->assertSame($this->ms(30 + AyaJibo::MEETING + AyaJibo::VERDICT) + $left, Carbon::parse($back['deadline'])->getTimestampMs());

        // One bell each.
        $back = $this->freezeBots($back);
        $this->expectException(GameRuleException::class);
        $this->act($back, 2, 'bell', [], 30 + AyaJibo::MEETING + AyaJibo::VERDICT + 20);
    }

    public function test_a_computer_hyena_takes_a_lone_villager_and_a_computer_villager_reports_it(): void
    {
        $state = $this->fresh(2, -1);
        $bots = $this->bots($state);
        $state = $this->place($state, -1, 'granary');
        $state = $this->place($state, 2, 'granary');
        $state['_secret']['cooldown'][-1] = $this->ms(0);
        $state['_secret']['bots'][-1]['next'] = $this->ms(5);

        $after = $this->game->tick($state, $this->at(6));
        $this->assertFalse($after['_secret']['alive'][2]);
        $this->assertSame('none', $after['_announce'], 'a hunt out of sight wakes nobody');

        // A computer villager walks in and finds the body.
        $after = $this->place($after, $bots[1], 'granary');
        $after['_secret']['bots'][$bots[1]]['next'] = $this->ms(7);
        $after['_secret']['bots'][-1]['next'] = $this->ms(3600);
        $met = $this->game->tick($after, $this->at(8));
        $this->assertSame('meeting', $met['phase']);
        $this->assertSame($bots[1], $met['meeting']['caller']);
        $this->assertSame('all', $met['_announce']);
    }

    public function test_nightfall_gives_the_village_to_the_hyenas(): void
    {
        $state = $this->fresh();
        $over = $this->game->tick($state, $this->at(AyaJibo::PLAY_SECONDS + 1));
        $this->assertSame('hyenas', $over['winner_team']);
        $this->assertSame('night', $over['end_reason']);
    }

    public function test_a_fire_must_be_put_out_or_chores_are_lost(): void
    {
        $state = $this->fresh(3, 3);
        $state['tasks']['done'] = 10;

        // Not at the very start, and never by a villager.
        try {
            $this->act($state, 3, 'sabotage', [], 5);
            $this->fail('fire too early');
        } catch (GameRuleException) {
        }
        try {
            $this->act($state, 1, 'sabotage', [], 40);
            $this->fail('a villager started a fire');
        } catch (GameRuleException) {
        }

        // (The computer villagers stand still, so only people put fires out here.)
        $burning = $this->freezeBots($this->act($state, 3, 'sabotage', [], 40));
        $fire = $burning['fire'];
        $this->assertNotNull($fire);
        $this->assertNotSame('bonfire', $fire['place']);
        $this->assertSame($this->ms(40 + AyaJibo::FIRE_MS / 1000), $fire['ends_at']);

        // No bell while it burns.
        $atDemera = $this->place($burning, 2, 'bonfire');
        try {
            $this->act($atDemera, 2, 'bell', [], 41);
            $this->fail('rang the bell during a fire');
        } catch (GameRuleException) {
        }

        // Someone gets there and puts it out.
        $there = $this->place($burning, 1, $fire['place']);
        $out = $this->act($there, 1, 'douse', [], 45);
        $this->assertNull($out['fire']);
        $this->assertSame(10, $out['tasks']['done']);

        // Nobody comes: it burns out and takes a fifth of the chores.
        $burnt = $this->game->tick($this->freezeBots($burning), $this->at(40 + AyaJibo::FIRE_MS / 1000 + 1));
        $this->assertNull($burnt['fire']);
        $lost = (int) ceil($state['tasks']['total'] * AyaJibo::FIRE_LOSS);
        $this->assertSame(10 - $lost, $burnt['tasks']['done']);
        $this->assertSame($fire['place'], $burnt['burned']['place']);
    }

    public function test_a_computer_villager_runs_to_put_out_a_fire(): void
    {
        $state = $this->fresh(2, 1);
        $burning = $this->act($state, 1, 'sabotage', [], 40);
        $runner = collect($burning['_secret']['bots'])->filter(fn ($bot) => $bot['fire'])->keys()->first();
        $this->assertNotNull($runner, 'someone was sent');

        // Give the runner the next turns, everyone else stays still.
        $after = $this->game->tick($burning, $this->at(40 + 30));
        $this->assertNull($after['fire']);
        $this->assertNull($after['burned']);
    }

    public function test_a_body_comes_with_a_thread_of_someones_colour(): void
    {
        $seen = [];
        for ($i = 0; $i < 25; $i++) {
            $state = $this->fresh(3, 3);
            $state = $this->place($state, 3, 'river');
            $state = $this->place($state, 2, 'river');
            $state = $this->act($state, 3, 'pounce', ['target' => 2], 20);
            $state = $this->place($state, 1, 'river');
            $meeting = $this->act($state, 1, 'report', [], 22);
            $seen[] = $meeting['meeting']['clue'] === $meeting['players'][2]['colour'];
        }
        // Nobody else was at the river, so the thread is always the hyena's.
        $this->assertSame([true], array_values(array_unique($seen)));
    }

    public function test_walking_tells_only_the_two_places_involved(): void
    {
        $state = $this->fresh();
        Carbon::setTestNow($this->at(1));
        $moved = $this->game->act($state, 2, 'move', ['place' => 'mill'], $this->at(1));
        $this->assertSame(['bonfire', 'mill'], $moved['_announce']);
    }

    public function test_the_chat_is_cleaned_paced_and_only_for_the_living(): void
    {
        $state = $this->fresh(2, 1);
        $state = $this->place($state, 2, 'bonfire');
        $meeting = $this->act($state, 2, 'bell', [], 20);

        $said = $this->act($meeting, 2, 'say', ['text' => '  p1 is a  shit hyena  '], 21);
        $last = end($said['chat']);
        $this->assertSame('p1 is a **** hyena', $last['text']);

        foreach ([['text' => 'again'], ['text' => str_repeat('a', AyaJibo::CHAT_MAX + 1)], ['text' => '   ']] as $i => $payload) {
            try {
                $this->act($said, 2, 'say', $payload, $i === 0 ? 21 : 30);
                $this->fail('accepted ' . json_encode($payload));
            } catch (GameRuleException) {
            }
        }

        $this->assertSame('Assholes and Scunthorpe stay', AyaJibo::clean('Assholes and Scunthorpe stay'));
    }

    public function test_the_winning_side_splits_a_pool_only_when_three_people_played(): void
    {
        [$room, $alice, $bob, $carol] = $this->startedRoom(['alice', 'bob', 'carol']);
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk()->assertJsonPath('data.state.phase', 'playing');

        // Carol is the hyena; the village is one chore from Meskel and Alice is at it.
        $this->finishByChore($room, $alice, $carol);
        $this->as($alice)->getJson("{$base}/state")->assertOk();

        $this->assertSame(15, $alice->fresh()->earned_tokens_balance);
        $this->assertSame(15, $bob->fresh()->earned_tokens_balance);
        $this->assertSame(0, $carol->fresh()->earned_tokens_balance);

        // Two people with four computer villagers: nobody is paid.
        [$small, $dave, $erin] = $this->startedRoom(['dave', 'erin']);
        $this->as($dave)->postJson(self::API . "/play/rooms/{$small->room_code}/start")->assertOk();
        $this->finishByChore($small, $dave, $erin);
        $this->assertSame(0, $dave->fresh()->earned_tokens_balance);
    }

    public function test_a_chat_message_can_be_reported_once_but_not_your_own(): void
    {
        [$room, $alice, $bob] = $this->startedRoom(['alice', 'bob']);
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk();

        $room->refresh();
        $state = $room->game_state;
        $state['chat'][] = ['id' => 7, 'user_id' => $bob->id, 'name' => 'bob', 'text' => 'rude words', 'round' => 1, 'at' => now()->toISOString()];
        $room->update(['game_state' => $state]);

        $this->as($alice)->postJson("{$base}/report", ['message_id' => 7])->assertOk();
        $this->as($alice)->postJson("{$base}/report", ['message_id' => 7])->assertOk();
        $this->assertSame(1, DB::table('multiplayer_chat_reports')->count());
        $this->as($bob)->postJson("{$base}/report", ['message_id' => 7])->assertStatus(422);
        $this->as($alice)->postJson("{$base}/report", ['message_id' => 99])->assertStatus(404);
    }

    /** Make $hyena the hyena and let $worker finish the village's last chore over HTTP. */
    private function finishByChore(MultiplayerRoom $room, User $worker, User $hyena): void
    {
        $room->refresh();
        $state = $room->game_state;
        foreach ($state['players'] as $player) {
            $state['_secret']['roles'][$player['user_id']] = AyaJibo::VILLAGER;
        }
        $state['_secret']['roles'][$hyena->id] = AyaJibo::HYENA;
        $state = $this->freezeBots($state);
        $state['tasks']['done'] = $state['tasks']['total'] - 1;
        $place = $state['_secret']['tasks'][$worker->id][0]['place'];
        $state['_secret']['pos'][$worker->id] = ['place' => $place, 'path' => [$place], 'depart' => $this->ms(-10), 'arrive' => $this->ms(-10)];
        $room->update(['game_state' => $state]);

        $this->as($worker)->postJson(self::API . "/play/rooms/{$room->room_code}/action", ['type' => 'task', 'data' => ['index' => 0]])
            ->assertOk()
            ->assertJsonPath('data.state.winner_team', 'villagers');
    }

    /** @return array{0: MultiplayerRoom, ...User} */
    private function startedRoom(array $names): array
    {
        $users = array_map(fn ($name) => $this->user($name), $names);
        $room = MultiplayerRoom::create([
            'host_user_id' => $users[0]->id, 'game_id' => Game::where('slug', 'aya-jibo')->firstOrFail()->id,
            'room_name' => 'Village', 'max_players' => 8, 'current_players' => 0, 'status' => 'waiting',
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
