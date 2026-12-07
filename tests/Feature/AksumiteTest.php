<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\MultiplayerRoom;
use App\Models\User;
use App\Multiplayer\GameRuleException;
use App\Multiplayer\Games\Aksumite;
use Carbon\Carbon;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Aksumite: four highland houses on one map, everyone playing the same turn
 * at once. Units walk, claim villages and raid lightly; cities grow from
 * harvests; skills unlock more; prosperity after the last turn wins.
 */
class AksumiteTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1/multiplayer';
    private Carbon $now;
    private Aksumite $game;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
        $this->now = Carbon::parse('2026-12-10 18:00:00');
        Carbon::setTestNow($this->now);
        $this->game = new Aksumite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Two people (ids 1 and 2, in seats 0 and 2) and two computer houses. */
    private function fresh(int $humans = 2, int $seed = 4242): array
    {
        $players = array_map(fn ($i) => ['user_id' => $i, 'username' => "p{$i}"], range(1, $humans));

        return $this->game->start($players, $this->now, ['seed' => $seed]);
    }

    /** A bare map: every unit gone, every square an open field, the given units placed. */
    private function bare(array $state, array $units = []): array
    {
        foreach ($state['_secret']['tiles'] as $i => $tile) {
            $state['_secret']['tiles'][$i] = ['t' => 'field', 'r' => null, 'h' => false];
        }
        $state['_secret']['units'] = [];
        foreach ($units as $id => [$seat, $kind, $x, $y]) {
            $state['_secret']['units'][$id] = ['id' => $id, 'owner' => $seat, 'kind' => $kind, 'x' => $x, 'y' => $y, 'moved' => false, 'acted' => false];
        }
        $state['_secret']['next_id'] = 1000;

        return $state;
    }

    private function tile(array $state, int $x, int $y, string $t, ?string $r = null): array
    {
        $state['_secret']['tiles'][$y * Aksumite::SIZE + $x] = ['t' => $t, 'r' => $r, 'h' => false];

        return $state;
    }

    private function act(array $state, int $user, string $action, array $data = []): array
    {
        return $this->game->act($state, $user, $action, $data, $this->now);
    }

    private function refused(callable $move, string $why = ''): void
    {
        try {
            $move();
            $this->fail('The move should have been refused' . ($why ? ": {$why}" : '.'));
        } catch (GameRuleException) {
            $this->addToAssertionCount(1);
        }
    }

    private function cityNamed(array $state, string $name): array
    {
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['name'] === $name) {
                return $city;
            }
        }
        $this->fail("No city called {$name}.");
    }

    private function noCityAt(array $state, int $x, int $y): array
    {
        foreach ($state['_secret']['cities'] as $id => $city) {
            if ($city['x'] === $x && $city['y'] === $y) {
                unset($state['_secret']['cities'][$id]);
            }
        }

        return $state;
    }

    private function cityAt(array $state, int $x, int $y): array
    {
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['x'] === $x && $city['y'] === $y) {
                return $city;
            }
        }
        $this->fail("No city at {$x},{$y}.");
    }

    // ------------------------------------------------------------------- map

    public function test_the_map_is_the_same_quarter_turned_four_times(): void
    {
        foreach ([1, 77, 4242, 90001] as $seed) {
            $state = $this->fresh(2, $seed);
            $tiles = $state['_secret']['tiles'];
            for ($y = 0; $y < 9; $y++) {
                for ($x = 0; $x < 9; $x++) {
                    [$rx, $ry] = [8 - $y, $x];
                    $this->assertSame($tiles[$y * 9 + $x]['t'], $tiles[$ry * 9 + $rx]['t'], "seed {$seed} at {$x},{$y}");
                    $this->assertSame($tiles[$y * 9 + $x]['r'], $tiles[$ry * 9 + $rx]['r']);
                }
            }

            // Four capitals, eight villages and Aksum in the middle.
            $cities = $state['_secret']['cities'];
            $this->assertCount(4, array_filter($cities, fn ($c) => $c['capital']));
            $this->assertCount(13, $cities);
            $this->assertSame(2, $this->cityAt($state, 4, 4)['level']);

            // Every capital has teff and coffee beside it.
            foreach (Aksumite::CORNERS as [$cx, $cy]) {
                $near = [];
                for ($y = $cy - 1; $y <= $cy + 1; $y++) {
                    for ($x = $cx - 1; $x <= $cx + 1; $x++) {
                        $near[] = $tiles[$y * 9 + $x]['r'];
                    }
                }
                $this->assertContains('teff', $near);
                $this->assertContains('coffee', $near);
            }
        }
    }

    public function test_two_people_sit_opposite_and_computer_houses_fill_the_other_corners(): void
    {
        $state = $this->fresh();

        $this->assertSame([1, -1, 2, -2], array_column($state['players'], 'user_id'));
        $this->assertSame([false, true, false, true], array_column($state['players'], 'bot'));
        $this->assertSame(['bunna', 'amole', 'tana', 'dega'], array_column($state['players'], 'house'));
        $this->assertSame(['coffee'], $state['players'][0]['techs']);
        $this->assertSame(['tankwa'], $state['players'][2]['techs']);
        $this->assertSame(1, $state['turn']);
        $this->assertSame(Aksumite::START_COINS, $state['players'][0]['coins']);

        // Each person starts with a capital and a guard on it.
        foreach ([0, 2] as $seat) {
            [$x, $y] = Aksumite::CORNERS[$seat];
            $this->assertSame($seat, $this->cityAt($state, $x, $y)['owner']);
            $guard = array_values(array_filter($state['_secret']['units'], fn ($u) => $u['owner'] === $seat));
            $this->assertCount(1, $guard);
            $this->assertSame([$x, $y], [$guard[0]['x'], $guard[0]['y']]);
        }

        // The computer houses have already played their first turn.
        $this->assertTrue($state['players'][1]['ended']);
        $this->assertFalse($state['players'][0]['ended']);
    }

    public function test_each_house_sees_only_around_its_units_and_cities(): void
    {
        $state = $this->fresh();
        $view = $this->game->view($state, 1);

        // The far corner is unexplored; the capital and its neighbourhood are known.
        $this->assertNull($view['tiles'][8 * 9 + 8]);
        $this->assertNotNull($view['tiles'][1 * 9 + 1]);
        $this->assertTrue($view['tiles'][3 * 9 + 3]['v']);
        $this->assertNotContains(2, array_column($view['units'], 'owner'));
        $this->assertNotContains('Matara', array_column($view['cities'], 'name'));

        // Coins are private; scores are public.
        $this->assertSame(Aksumite::START_COINS, $view['you']['coins']);
        $this->assertArrayNotHasKey('coins', $view['players'][2]);
        $this->assertArrayHasKey('score', $view['players'][2]);
        $this->assertArrayNotHasKey('_secret', $view);

        // Walking out reveals more, and it stays revealed.
        $this->assertNull($view['tiles'][5 * 9 + 5]);
        $state = $this->bare($state, [10 => [0, 'guard', 3, 3]]);
        $state = $this->act($state, 1, 'move', ['unit' => 10, 'x' => 4, 'y' => 4]);
        $this->assertNotNull($this->game->view($state, 1)['tiles'][5 * 9 + 5]);
        $state = $this->act($state, 1, 'end');
        $state = $this->act($state, 2, 'end');
        $state['_secret']['units'][10]['x'] = 3;
        $state['_secret']['units'][10]['y'] = 3;
        $this->assertNotNull($this->game->view($state, 1)['tiles'][5 * 9 + 5]);
        $this->assertFalse($this->game->view($this->act($state, 1, 'end'), 1)['tiles'][5 * 9 + 5]['v']);
    }

    // ----------------------------------------------------------------- moves

    public function test_a_unit_moves_within_reach_once_per_turn(): void
    {
        $state = $this->bare($this->fresh(), [10 => [0, 'guard', 3, 3], 11 => [0, 'rider', 5, 5]]);
        $state = $this->tile($state, 4, 3, 'water');
        $state = $this->tile($state, 2, 3, 'mountain');
        foreach ([4, 5, 6] as $y) {
            $state = $this->tile($state, 6, $y, 'forest');
        }

        $reach = $this->game->view($state, 1)['you']['reach'];
        $guard = $reach->{10};
        $this->assertContains([4, 4], $guard);
        $this->assertNotContains([4, 3], $guard, 'water');
        $this->assertNotContains([2, 3], $guard, 'mountain without Highland Paths');
        $this->assertCount(6, $guard);

        // A rider goes two squares, but a forest stops it.
        $rider = $reach->{11};
        $this->assertContains([3, 5], $rider);
        $this->assertContains([6, 5], $rider);
        $this->assertNotContains([7, 5], $rider);

        $this->refused(fn () => $this->act($state, 1, 'move', ['unit' => 10, 'x' => 5, 'y' => 5]), 'too far');
        $this->refused(fn () => $this->act($state, 1, 'move', ['unit' => 10, 'x' => 4, 'y' => 3]), 'water');
        $this->refused(fn () => $this->act($state, 2, 'move', ['unit' => 10, 'x' => 4, 'y' => 4]), 'not theirs');

        $state = $this->act($state, 1, 'move', ['unit' => 10, 'x' => 4, 'y' => 4]);
        $this->refused(fn () => $this->act($state, 1, 'move', ['unit' => 10, 'x' => 5, 'y' => 4]), 'twice');

        // Highland Paths opens the mountains.
        $state['players'][0]['techs'][] = 'climbing';
        $state['_secret']['units'][10] = ['id' => 10, 'owner' => 0, 'kind' => 'guard', 'x' => 3, 'y' => 3, 'moved' => false, 'acted' => false];
        $this->act($state, 1, 'move', ['unit' => 10, 'x' => 2, 'y' => 3]);
    }

    public function test_claiming_a_village_makes_it_a_city_with_land(): void
    {
        $state = $this->fresh();
        $village = $this->cityAt($state, 4, 4);
        $state = $this->noCityAt($this->bare($state, [10 => [0, 'guard', 3, 3]]), 3, 3);

        $this->refused(fn () => $this->act($state, 1, 'claim', ['unit' => 10]), 'nothing here');
        $state = $this->act($state, 1, 'move', ['unit' => 10, 'x' => 4, 'y' => 4]);
        $state = $this->act($state, 1, 'claim', ['unit' => 10]);

        $this->assertSame(0, $state['_secret']['cities'][$village['id']]['owner']);
        $this->assertSame($village['id'], $state['_secret']['territory'][5 * 9 + 5]);
        $this->assertSame('claim', end($state['_secret']['log'])['kind']);
        // A second city: more income, room for more units, dearer skills.
        $view = $this->game->view($state, 1);
        $this->assertSame(1 + 1 + 2, $view['you']['income']);
        $this->assertSame(Aksumite::TIER_COST[1] + 1, $view['you']['tech_costs']['horses']);
    }

    public function test_a_rival_city_must_be_held_a_turn_and_a_capital_never_falls(): void
    {
        $state = $this->fresh();
        $village = $this->cityAt($state, 4, 4);
        $state['_secret']['cities'][$village['id']]['owner'] = 2;
        [$cx, $cy] = Aksumite::CORNERS[2];
        $state = $this->bare($state, [10 => [0, 'guard', 3, 3], 11 => [0, 'rider', $cx - 2, $cy]]);

        $state = $this->act($state, 1, 'move', ['unit' => 10, 'x' => 4, 'y' => 4]);
        $this->refused(fn () => $this->act($state, 1, 'claim', ['unit' => 10]), 'must hold it first');

        // Next turn, still standing there: it falls.
        $state['_secret']['units'][10]['moved'] = false;
        $state = $this->act($state, 1, 'claim', ['unit' => 10]);
        $this->assertSame(0, $state['_secret']['cities'][$village['id']]['owner']);
        $this->assertSame('capture', end($state['_secret']['log'])['kind']);

        $state = $this->act($state, 1, 'move', ['unit' => 11, 'x' => $cx, 'y' => $cy]);
        $state['_secret']['units'][11]['moved'] = false;
        $this->refused(fn () => $this->act($state, 1, 'claim', ['unit' => 11]), 'a capital');
    }

    public function test_a_raid_pushes_back_sends_home_or_is_held(): void
    {
        // Two guards side by side: even strength, so the defender holds.
        $state = $this->bare($this->fresh(), [10 => [0, 'guard', 4, 4], 20 => [2, 'guard', 5, 4]]);
        $held = $this->act($state, 1, 'raid', ['unit' => 10, 'x' => 5, 'y' => 4]);
        $this->assertSame([5, 4], [$held['_secret']['units'][20]['x'], $held['_secret']['units'][20]['y']]);
        $this->assertSame('held', end($held['_secret']['log'])['kind']);
        $this->refused(fn () => $this->act($held, 1, 'move', ['unit' => 10, 'x' => 3, 'y' => 4]), 'a raid uses the turn');

        // A friend beside the target tips it: pushed straight back, the raider steps in.
        $state['_secret']['units'][11] = ['id' => 11, 'owner' => 0, 'kind' => 'guard', 'x' => 5, 'y' => 5, 'moved' => false, 'acted' => false];
        $this->assertTrue($this->game->view($state, 1)['you']['raids']->{10}[0]['wins']);
        $pushed = $this->act($state, 1, 'raid', ['unit' => 10, 'x' => 5, 'y' => 4]);
        $this->assertSame([6, 4], [$pushed['_secret']['units'][20]['x'], $pushed['_secret']['units'][20]['y']]);
        $this->assertSame([5, 4], [$pushed['_secret']['units'][10]['x'], $pushed['_secret']['units'][10]['y']]);
        $this->assertSame('pushed', end($pushed['_secret']['log'])['kind']);

        // Nowhere to be pushed (water behind): sent home to its capital.
        $blocked = $this->tile($state, 6, 4, 'water');
        $home = $this->act($blocked, 1, 'raid', ['unit' => 10, 'x' => 5, 'y' => 4]);
        $this->assertSame(Aksumite::CORNERS[2], [$home['_secret']['units'][20]['x'], $home['_secret']['units'][20]['y']]);
        $this->assertSame('home', end($home['_secret']['log'])['kind']);

        // A guard in its own forest city stands firm against a lone shield-bearer? 4 > 2+1+1: no.
        $state = $this->bare($this->fresh(), [10 => [0, 'shield', 4, 3], 20 => [2, 'guard', 4, 4]]);
        $state['_secret']['cities'][$this->cityAt($state, 4, 4)['id']]['owner'] = 2;
        $state = $this->tile($state, 4, 4, 'forest');
        $this->assertSame('held', end($this->act($state, 1, 'raid', ['unit' => 10, 'x' => 4, 'y' => 4])['_secret']['log'])['kind']);

        $this->refused(fn () => $this->act($state, 1, 'raid', ['unit' => 10, 'x' => 4, 'y' => 6]), 'not a neighbour');
    }

    // --------------------------------------------------------------- growth

    public function test_harvest_grows_a_city_and_needs_the_skill(): void
    {
        $state = $this->fresh();
        $capital = $this->cityAt($state, 1, 1);
        $state = $this->tile($state, 0, 0, 'field', 'teff');
        $state = $this->tile($state, 2, 0, 'mountain', 'gold');
        $state = $this->tile($state, 0, 2, 'forest', 'coffee');
        $state['players'][0]['coins'] = 20;

        $state = $this->act($state, 1, 'harvest', ['x' => 0, 'y' => 0]);
        $this->assertSame(1, $state['_secret']['cities'][$capital['id']]['pop']);
        $this->refused(fn () => $this->act($state, 1, 'harvest', ['x' => 0, 'y' => 0]), 'already gathered');
        $this->refused(fn () => $this->act($state, 1, 'harvest', ['x' => 2, 'y' => 0]), 'gold needs Mining');
        $this->refused(fn () => $this->act($state, 1, 'harvest', ['x' => 7, 'y' => 7]), 'not your land');

        // Bunna knows coffee from the start: the second harvest makes level 2.
        $state = $this->act($state, 1, 'harvest', ['x' => 0, 'y' => 2]);
        $city = $state['_secret']['cities'][$capital['id']];
        $this->assertSame([2, 0], [$city['level'], $city['pop']]);
        $this->assertSame('level', end($state['_secret']['log'])['kind']);
        $this->assertSame(16, $state['players'][0]['coins']);
    }

    public function test_skills_need_their_parent_and_units_need_their_skill_and_room(): void
    {
        $state = $this->bare($this->fresh());
        $capital = $this->cityAt($state, 1, 1);
        $state['players'][0]['coins'] = 30;

        $this->refused(fn () => $this->act($state, 1, 'research', ['tech' => 'trade']), 'needs Horses');
        $this->refused(fn () => $this->act($state, 1, 'train', ['city' => $capital['id'], 'kind' => 'rider']), 'needs Horses');
        $state = $this->act($state, 1, 'research', ['tech' => 'horses']);
        $this->assertSame(26, $state['players'][0]['coins']);
        $state = $this->act($state, 1, 'research', ['tech' => 'trade']);
        $this->assertSame(19, $state['players'][0]['coins']);

        $state = $this->act($state, 1, 'train', ['city' => $capital['id'], 'kind' => 'rider']);
        $this->refused(fn () => $this->act($state, 1, 'train', ['city' => $capital['id'], 'kind' => 'guard']), 'the city square is taken');
        $rider = array_key_last($state['_secret']['units']);
        $this->assertTrue($state['_secret']['units'][$rider]['moved'], 'a new unit waits a turn');

        // A level 1 city feeds two units.
        $state['_secret']['units'][$rider]['x'] = 2;
        $state = $this->act($state, 1, 'train', ['city' => $capital['id'], 'kind' => 'guard']);
        $last = array_key_last($state['_secret']['units']);
        $state['_secret']['units'][$last]['x'] = 0;
        $this->refused(fn () => $this->act($state, 1, 'train', ['city' => $capital['id'], 'kind' => 'guard']), 'no room for a third');

        $state = $this->act($state, 1, 'build', ['city' => $capital['id'], 'kind' => 'market']);
        $this->assertTrue($state['_secret']['cities'][$capital['id']]['market']);
        $this->refused(fn () => $this->act($state, 1, 'build', ['city' => $capital['id'], 'kind' => 'stela']), 'needs Stonework');
    }

    // ----------------------------------------------------------------- turns

    public function test_the_turn_ends_when_everyone_has_ended_and_pays_income(): void
    {
        $state = $this->fresh();

        $state = $this->act($state, 1, 'end');
        $this->assertSame(1, $state['turn']);
        $this->refused(fn () => $this->act($state, 1, 'research', ['tech' => 'horses']), 'already ended');

        $state = $this->act($state, 2, 'end');
        $this->assertSame(2, $state['turn']);
        $this->assertFalse($state['players'][0]['ended']);
        // A level 1 capital pays 1, plus 1 for being the capital.
        $this->assertSame(Aksumite::START_COINS + 2, $state['players'][0]['coins']);
        $this->assertSame($this->now->copy()->addSeconds(Aksumite::TURN_SECONDS)->toISOString(), $state['deadline']);
    }

    public function test_the_clock_ends_a_turn_and_computer_houses_play(): void
    {
        $state = $this->fresh();
        $this->assertSame($state, $this->game->tick($state, $this->now->copy()->addSeconds(10)));

        $later = $this->now->copy()->addSeconds(Aksumite::TURN_SECONDS + 1);
        $this->refused(fn () => $this->game->act($state, 1, 'end', [], $later), 'too late');

        // A few turns in, the computer houses have spread out.
        for ($i = 1; $i <= 4; $i++) {
            $state = $this->game->tick($state, $this->now->copy()->addSeconds((Aksumite::TURN_SECONDS + 1) * $i));
        }
        $this->assertSame(5, $state['turn']);
        $bot = $state['_secret']['units'];
        $away = array_filter($bot, fn ($u) => $u['owner'] === 1 && [$u['x'], $u['y']] !== Aksumite::CORNERS[1]);
        $this->assertNotEmpty($away);
    }

    public function test_the_game_ends_after_the_last_turn_and_the_most_prosperous_house_wins(): void
    {
        $state = $this->fresh();
        for ($turn = 1; $turn <= Aksumite::TURNS; $turn++) {
            $state = $this->act($state, 1, 'end');
            $state = $this->act($state, 2, 'end');
        }

        $this->assertSame('finished', $state['phase']);
        $this->assertSame('turns', $state['end_reason']);
        $result = $this->game->result($state);
        $this->assertSame(2, $result['humans']);
        $this->assertCount(2, $result['ranking']);

        // Idle people lose to busy computer houses: no person wins, so nobody is paid.
        $best = max(array_column($state['final'], 'total'));
        $this->assertGreaterThan($state['final'][0]['total'], $best);
        $this->assertNull($result['winner']);
        $this->assertSame([], $result['winners']);

        // Everything shows once it is over.
        $view = $this->game->view($state, 1);
        $this->assertNotNull($view['tiles'][80]);
        $this->assertSame($state['final'][2]['total'], $view['players'][2]['score']);
    }

    /** Random legal moves from what the view offers, over whole games: never an error. */
    public function test_whole_games_of_random_moves_play_through(): void
    {
        foreach ([3, 19, 808] as $seed) {
            mt_srand($seed);
            $state = $this->fresh(2, $seed);
            $guard = 0;
            while ($state['phase'] === 'playing' && $guard++ < 2000) {
                foreach ([1, 2] as $user) {
                    if ($state['phase'] !== 'playing') {
                        break;
                    }
                    $view = $this->game->view($state, $user);
                    if ($view['you']['ended']) {
                        continue;
                    }
                    $options = [['end', []]];
                    foreach ((array) $view['you']['reach'] as $unit => $spots) {
                        foreach ($spots as [$x, $y]) {
                            $options[] = ['move', ['unit' => (int) $unit, 'x' => $x, 'y' => $y]];
                        }
                    }
                    foreach ((array) $view['you']['raids'] as $unit => $targets) {
                        foreach ($targets as $target) {
                            $options[] = ['raid', ['unit' => (int) $unit, 'x' => $target['x'], 'y' => $target['y']]];
                        }
                    }
                    foreach ($view['you']['claims'] as $unit) {
                        $options[] = ['claim', ['unit' => $unit]];
                    }
                    foreach ($view['cities'] as $city) {
                        if ($city['owner'] === $view['you']['seat']) {
                            $options[] = ['train', ['city' => $city['id'], 'kind' => array_rand(Aksumite::UNITS)]];
                            $options[] = ['build', ['city' => $city['id'], 'kind' => array_rand(Aksumite::BUILDINGS)]];
                        }
                    }
                    foreach ($view['tiles'] as $i => $tile) {
                        if ($tile && $tile['r'] && $tile['o'] === $view['you']['seat'] && !$tile['h']) {
                            $options[] = ['harvest', ['x' => $i % 9, 'y' => intdiv($i, 9)]];
                        }
                    }
                    $options[] = ['research', ['tech' => array_rand(Aksumite::TECHS)]];

                    // Mostly act; sometimes end the turn.
                    [$action, $data] = mt_rand(1, 6) === 1 ? $options[0] : $options[mt_rand(0, count($options) - 1)];
                    try {
                        $state = $this->act($state, $user, $action, $data);
                    } catch (GameRuleException) {
                        // Not enough coins, no room, and so on: fine.
                    }
                }
            }

            $this->assertSame('finished', $state['phase'], "seed {$seed}");
            // Units never share a square and never stand in water.
            $spots = [];
            foreach ($state['_secret']['units'] as $unit) {
                $key = "{$unit['x']},{$unit['y']}";
                $this->assertArrayNotHasKey($key, $spots);
                $spots[$key] = true;
                $this->assertNotSame('water', $state['_secret']['tiles'][$unit['y'] * 9 + $unit['x']]['t']);
            }
            $this->assertNotNull($this->game->result($state));
        }
    }

    public function test_leaving_hands_the_house_to_a_computer_and_the_last_to_leave_ends_it(): void
    {
        $state = $this->fresh();
        $state = $this->act($state, 2, 'end');

        // Person 1 leaves: a computer takes over, and the turn moves on since 2 was done.
        $state = $this->game->forfeit($state, 1, $this->now);
        $this->assertTrue($state['players'][0]['out']);
        $this->assertTrue($state['players'][0]['bot']);
        $this->assertSame(2, $state['turn']);

        $state = $this->game->forfeit($state, 2, $this->now);
        $this->assertSame('finished', $state['phase']);
        $this->assertSame('empty', $state['end_reason']);
        $this->assertNull($this->game->result($state)['winner']);
    }

    // ------------------------------------------------------------- the room

    public function test_the_winner_takes_ten_tokens_for_each_person_who_played(): void
    {
        [$room, $alice, $bob] = $this->startedRoom(['alice', 'bob']);
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk()
            ->assertJsonPath('data.state.phase', 'playing')
            ->assertJsonPath('data.state.you.house', 'bunna');

        // Alice's house has grown far beyond everyone; the last turn is ending.
        $room->refresh();
        $state = $room->game_state;
        $state['turn'] = Aksumite::TURNS;
        foreach ($state['_secret']['cities'] as $id => $city) {
            if ($city['owner'] === 0) {
                $state['_secret']['cities'][$id]['level'] = 5;
                $state['_secret']['cities'][$id]['great'] = true;
            }
        }
        $room->update(['game_state' => $state]);

        $this->as($alice)->postJson("{$base}/action", ['type' => 'end'])->assertOk();
        $this->as($bob)->postJson("{$base}/action", ['type' => 'end'])->assertOk()
            ->assertJsonPath('data.room_status', 'completed')
            ->assertJsonPath('data.result.winner_user_id', $alice->id);

        $this->assertSame(20, $alice->fresh()->earned_tokens_balance);
        $this->assertSame(0, $bob->fresh()->earned_tokens_balance);
    }

    private function startedRoom(array $names): array
    {
        $users = array_map(fn ($name) => $this->user($name), $names);
        $room = MultiplayerRoom::create([
            'host_user_id' => $users[0]->id, 'game_id' => Game::where('slug', 'aksumite')->firstOrFail()->id,
            'room_name' => 'Highlands', 'max_players' => 4, 'current_players' => 0, 'status' => 'waiting',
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
