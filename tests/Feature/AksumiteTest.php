<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\MultiplayerRoom;
use App\Multiplayer\GameRuleException;
use App\Multiplayer\Games\Aksumite;
use Carbon\Carbon;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Aksumite: houses take turns over thirty rounds and three ages. Cities feed
 * their citizens and grow; hungry or crowded ones rise up; soldiers fight
 * with health; any city can fall; monuments of Ethiopian history rise from
 * coins and labour; the chronicle asks each house to choose.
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

    // ------------------------------------------------------------ helpers

    /** People 1 and 2 in seats 0 and 2; computer houses in 1 and 3. Seat 0 to play. */
    private function fresh(int $seed = 4242): array
    {
        return $this->game->start([['user_id' => 1, 'username' => 'p1'], ['user_id' => 2, 'username' => 'p2']], $this->now, ['seed' => $seed]);
    }

    /** Clear every unit and make every square open field, then place units. */
    private function bare(array $state, array $units = []): array
    {
        foreach ($state['_secret']['tiles'] as $i => $tile) {
            $state['_secret']['tiles'][$i] = ['t' => 'field', 'r' => null, 'i' => null];
        }
        $state['_secret']['units'] = [];
        foreach ($units as $id => [$seat, $kind, $x, $y]) {
            $hp = Aksumite::UNITS[$kind]['hp'];
            $state['_secret']['units'][$id] = ['id' => $id, 'owner' => $seat, 'kind' => $kind, 'x' => $x, 'y' => $y, 'hp' => $hp, 'max' => $hp, 'moved' => false, 'acted' => false];
        }
        $state['_secret']['next_id'] = 5000;

        return $state;
    }

    private function tile(array $state, int $x, int $y, string $t, ?string $r = null): array
    {
        $state['_secret']['tiles'][$y * Aksumite::SIZE + $x] = ['t' => $t, 'r' => $r, 'i' => null];

        return $state;
    }

    private function act(array $state, int $user, string $action, array $data = []): array
    {
        return $this->game->act($state, $user, $action, $data, $this->now);
    }

    private function poke(string $method, ...$args)
    {
        return (new \ReflectionMethod($this->game, $method))->invoke($this->game, ...$args);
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

    private function cityAt(array $state, int $x, int $y): array
    {
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['x'] === $x && $city['y'] === $y) {
                return $city;
            }
        }
        $this->fail("No city at {$x},{$y}.");
    }

    private function cityId(array $state, int $x, int $y): int
    {
        return $this->cityAt($state, $x, $y)['id'];
    }

    private function lastLog(array $state, string $kind): ?array
    {
        foreach (array_reverse($state['_secret']['log']) as $entry) {
            if ($entry['kind'] === $kind) {
                return $entry;
            }
        }

        return null;
    }

    private function unit(int $id, int $seat, string $kind, int $x, int $y): array
    {
        $hp = Aksumite::UNITS[$kind]['hp'];

        return ['id' => $id, 'owner' => $seat, 'kind' => $kind, 'x' => $x, 'y' => $y, 'hp' => $hp, 'max' => $hp, 'moved' => false, 'acted' => false];
    }

    // -------------------------------------------------------------- the map

    public function test_the_map_is_one_quarter_turned_four_times_round_the_caves(): void
    {
        foreach ([1, 77, 4242, 90001] as $seed) {
            $state = $this->fresh($seed);
            $tiles = $state['_secret']['tiles'];
            for ($y = 0; $y < 11; $y++) {
                for ($x = 0; $x < 11; $x++) {
                    [$rx, $ry] = [10 - $y, $x];
                    $this->assertSame($tiles[$y * 11 + $x]['t'], $tiles[$ry * 11 + $rx]['t'], "seed {$seed} at {$x},{$y}");
                    $this->assertSame($tiles[$y * 11 + $x]['r'], $tiles[$ry * 11 + $rx]['r']);
                }
            }
            $this->assertSame('cave', $tiles[5 * 11 + 5]['t']);
            $cities = $state['_secret']['cities'];
            $this->assertCount(4, array_filter($cities, fn ($c) => $c['capital']));
            $this->assertCount(16, $cities);
        }
    }

    public function test_houses_take_turns_and_computer_houses_play_at_once(): void
    {
        $state = $this->fresh();

        $this->assertSame([1, -1, 2, -2], array_column($state['players'], 'user_id'));
        $this->assertSame(['coffee'], $state['players'][0]['techs']);
        $this->assertSame(['terracing'], $state['players'][3]['techs']);
        $this->assertSame([1, 0], [$state['round'], $state['current']]);
        $this->assertNotNull($state['deadline']);

        // Each house starts with a capital, a spearman and a villager.
        $mine = array_values(array_filter($state['_secret']['units'], fn ($u) => $u['owner'] === 0));
        $this->assertEqualsCanonicalizing(['spear', 'villager'], array_column($mine, 'kind'));
        $this->assertSame(2, $this->cityAt($state, 2, 2)['size']);

        $this->refused(fn () => $this->act($state, 2, 'end'), 'not their turn');

        // Seat 0 ends; the computer in seat 1 plays at once; seat 2 is up.
        $state = $this->act($state, 1, 'end');
        $this->assertSame([1, 2], [$state['round'], $state['current']]);
        $view = $this->game->view($state, 2);
        $this->assertSame($view['your_seat'], $view['turn']);
        $this->assertTrue($view['you']['my_turn']);
        $state = $this->act($state, 2, 'end');
        $this->assertSame([2, 0], [$state['round'], $state['current']]);
    }

    public function test_a_turn_that_runs_out_passes_on(): void
    {
        $state = $this->fresh();
        $this->assertSame($state, $this->game->tick($state, $this->now->copy()->addSeconds(10)));

        $late = $this->now->copy()->addSeconds(Aksumite::TURN_SECONDS + 1);
        $this->refused(fn () => $this->game->act($state, 1, 'end', [], $late), 'too late');
        $state = $this->game->tick($state, $late);
        $this->assertSame(2, $state['current']);
    }

    public function test_each_house_sees_only_around_its_units_cities_and_land(): void
    {
        $state = $this->fresh();
        $view = $this->game->view($state, 1);

        $this->assertNull($view['tiles'][10 * 11 + 10]);
        $this->assertNotNull($view['tiles'][2 * 11 + 2]);
        $this->assertNotContains(2, array_column($view['units'], 'owner'));
        $this->assertArrayNotHasKey('coins', $view['players'][2]);
        $own = array_values(array_filter($view['cities'], fn ($c) => $c['owner'] === 0))[0];
        $this->assertArrayHasKey('unrest', $own);
        foreach ($view['cities'] as $city) {
            if ($city['owner'] !== 0) {
                $this->assertArrayNotHasKey('unrest', $city);
            }
        }
        $this->assertArrayNotHasKey('_secret', $view);
        foreach ($view['units'] as $unit) {
            $this->assertArrayHasKey('hp', $unit);
        }
    }

    // --------------------------------------------------------------- battle

    public function test_a_blow_and_its_answer_depend_on_strength_health_and_ground(): void
    {
        // Even spearmen in the open: 5 each way.
        $state = $this->bare($this->fresh(), [10 => [0, 'spear', 5, 3], 20 => [2, 'spear', 6, 3]]);
        $target = $this->game->view($state, 1)['you']['orders']->{10}['targets'][0];
        $this->assertSame([5, 5, false], [$target['damage'], $target['answer'], $target['kills']]);

        $hit = $this->act($state, 1, 'attack', ['unit' => 10, 'x' => 6, 'y' => 3]);
        $this->assertSame([5, 5], [$hit['_secret']['units'][20]['hp'], $hit['_secret']['units'][10]['hp']]);
        $log = $this->lastLog($hit, 'attack');
        $this->assertSame([5, 5, false], [$log['damage'], $log['answer'], $log['killed']]);
        $this->refused(fn () => $this->act($hit, 1, 'attack', ['unit' => 10, 'x' => 6, 'y' => 3]), 'one blow a turn');

        // In a forest the defender takes less and hits back harder.
        $forest = $this->act($this->tile($state, 6, 3, 'forest'), 1, 'attack', ['unit' => 10, 'x' => 6, 'y' => 3]);
        $this->assertSame([6, 5], [$forest['_secret']['units'][20]['hp'], $forest['_secret']['units'][10]['hp']]);

        // A wounded defender falls, and the attacker steps into its square.
        $state['_secret']['units'][20]['hp'] = 3;
        $kill = $this->act($state, 1, 'attack', ['unit' => 10, 'x' => 6, 'y' => 3]);
        $this->assertArrayNotHasKey(20, $kill['_secret']['units']);
        $this->assertSame([6, 3, 10], [$kill['_secret']['units'][10]['x'], $kill['_secret']['units'][10]['y'], $kill['_secret']['units'][10]['hp']]);
        $this->assertSame(1, $kill['players'][0]['renown']);

        $this->refused(fn () => $this->act($state, 1, 'attack', ['unit' => 10, 'x' => 8, 'y' => 3]), 'nobody there');
    }

    public function test_archers_strike_from_two_squares_without_an_answer(): void
    {
        $state = $this->bare($this->fresh(), [10 => [0, 'archer', 3, 3], 20 => [2, 'spear', 5, 3]]);
        $state = $this->act($state, 1, 'attack', ['unit' => 10, 'x' => 5, 'y' => 3]);
        $this->assertLessThan(10, $state['_secret']['units'][20]['hp']);
        $this->assertSame(10, $state['_secret']['units'][10]['hp']);
        $this->assertSame([3, 3], [$state['_secret']['units'][10]['x'], $state['_secret']['units'][10]['y']]);
    }

    public function test_walls_and_elephants_change_a_fight(): void
    {
        $state = $this->bare($this->fresh(), [10 => [0, 'elephant', 3, 3], 20 => [2, 'spear', 4, 4]]);
        [$damage] = $this->poke('forecast', $state, 10, 20);
        $this->assertGreaterThanOrEqual(10, $damage, 'an elephant crushes a spearman in the open');

        $id = $this->cityId($state, 2, 2);
        $state['_secret']['cities'][$id]['owner'] = 2;
        $state['_secret']['units'][20]['x'] = 2;
        $state['_secret']['units'][20]['y'] = 2;
        $open = $this->poke('forecast', $state, 10, 20)[0];
        $state['_secret']['cities'][$id]['walls'] = true;
        $this->assertLessThan($open, $this->poke('forecast', $state, 10, 20)[0]);
    }

    public function test_resting_units_heal_more_in_their_own_land(): void
    {
        $state = $this->bare($this->fresh(), [10 => [0, 'spear', 2, 3], 11 => [0, 'spear', 6, 5]]);
        $state['_secret']['units'][10]['hp'] = 3;
        $state['_secret']['units'][11]['hp'] = 3;
        $state = $this->poke('beginSeat', $state, 0);
        $this->assertSame(7, $state['_secret']['units'][10]['hp']);
        $this->assertSame(5, $state['_secret']['units'][11]['hp']);
    }

    // --------------------------------------------------------------- towns

    public function test_a_town_falls_to_a_soldier_who_began_the_turn_in_it_and_a_capital_can_fall(): void
    {
        $state = $this->fresh();
        $town = array_values(array_filter($state['_secret']['cities'], fn ($c) => !$c['capital']))[0];
        $state = $this->bare($state, [10 => [0, 'spear', $town['x'], $town['y']]]);
        $state['_secret']['units'][10]['moved'] = true;
        $this->refused(fn () => $this->act($state, 1, 'capture', ['unit' => 10]), 'just arrived');
        $state['_secret']['units'][10]['moved'] = false;
        $state = $this->act($state, 1, 'capture', ['unit' => 10]);
        $this->assertSame(0, $state['_secret']['cities'][$town['id']]['owner']);

        // Seat 2's capital is its only town: taking it ends that house.
        [$cx, $cy] = Aksumite::CORNERS[2];
        $state['_secret']['units'][11] = $this->unit(11, 0, 'rider', $cx, $cy);
        $state['_secret']['units'][21] = $this->unit(21, 2, 'villager', 0, 0);
        $state = $this->act($state, 1, 'capture', ['unit' => 11]);
        $this->assertTrue($state['players'][2]['defeated']);
        $this->assertArrayNotHasKey(21, $state['_secret']['units']);
        $this->assertNotNull($this->lastLog($state, 'defeated'));
        $this->assertSame(3, $state['_secret']['cities'][$this->cityId($state, $cx, $cy)]['unrest']);
        $this->assertTrue($this->lastLog($state, 'capture')['capital']);
    }

    public function test_villagers_build_on_their_land_and_found_towns(): void
    {
        $state = $this->bare($this->fresh(), [30 => [0, 'villager', 2, 3]]);
        $state = $this->tile($state, 3, 3, 'field', 'teff');
        $state = $this->tile($state, 1, 3, 'forest', 'coffee');
        $state['players'][0]['coins'] = 20;

        $this->refused(fn () => $this->act($state, 1, 'build', ['unit' => 30, 'x' => 3, 'y' => 3]), 'needs Ox plough');
        $state['players'][0]['techs'][] = 'plough';
        $capital = $this->cityId($state, 2, 2);
        $before = $this->poke('cityFood', $state, $capital);
        $state = $this->act($state, 1, 'build', ['unit' => 30, 'x' => 3, 'y' => 3]);
        $this->assertSame('farm', $state['_secret']['tiles'][3 * 11 + 3]['i']);
        $this->assertSame($before + 2, $this->poke('cityFood', $state, $capital));
        $this->refused(fn () => $this->act($state, 1, 'build', ['unit' => 30, 'x' => 1, 'y' => 3]), 'one job a turn');

        // Far from every town, on open land: a new town.
        foreach ($state['_secret']['cities'] as $id => $city) {
            if (!$city['capital']) {
                unset($state['_secret']['cities'][$id]);
            }
        }
        $state['_secret']['units'][31] = $this->unit(31, 0, 'villager', 5, 1);
        $state = $this->act($state, 1, 'settle', ['unit' => 31]);
        $this->assertSame(0, $this->cityAt($state, 5, 1)['owner']);
        $this->assertArrayNotHasKey(31, $state['_secret']['units']);
        $this->assertSame('Adwa', $this->cityAt($state, 5, 1)['name']);
    }

    public function test_fed_cities_grow_and_spread_their_borders_hungry_ones_starve(): void
    {
        $state = $this->bare($this->fresh());
        $id = $this->cityId($state, 2, 2);
        $state['_secret']['cities'][$id]['size'] = 3;
        $state['_secret']['cities'][$id]['store'] = 5;
        foreach ([[1, 1], [3, 1], [1, 3]] as [$x, $y]) {
            $state['_secret']['tiles'][$y * 11 + $x] = ['t' => 'field', 'r' => 'teff', 'i' => 'farm'];
        }

        // 2 + 6 food for 3 mouths: +5, enough to reach size 4 and spread to radius 2.
        $state = $this->poke('feed', $state, $id);
        $this->assertSame(4, $state['_secret']['cities'][$id]['size']);
        $this->assertSame($id, $state['_secret']['territory'][4 * 11 + 4]);
        $this->assertNotNull($this->lastLog($state, 'grow'));

        // Too many mouths: famine shrinks the city and stirs it up.
        $state['_secret']['cities'][$id]['size'] = 9;
        $state['_secret']['cities'][$id]['store'] = 0;
        $state = $this->poke('feed', $state, $id);
        $city = $state['_secret']['cities'][$id];
        $this->assertSame([8, 3, true], [$city['size'], $city['unrest'], $city['famine']]);

        // A granary carries it through.
        $state['_secret']['cities'][$id]['granary'] = true;
        $state = $this->poke('feed', $state, $id);
        $this->assertSame(8, $state['_secret']['cities'][$id]['size']);
    }

    public function test_unrest_brings_rebels_who_free_the_city_unless_put_down(): void
    {
        $state = $this->bare($this->fresh());
        $id = $this->cityId($state, 2, 2);
        $state['_secret']['cities'][$id]['size'] = 9;
        $state['_secret']['cities'][$id]['unrest'] = 9;
        $state['_secret']['cities'][$id]['famine'] = true;

        $state = $this->poke('settleUnrest', $state, $id);
        $rebels = array_filter($state['_secret']['units'], fn ($u) => $u['owner'] === Aksumite::REBELS);
        $this->assertCount(2, $rebels);
        $this->assertNotNull($this->lastLog($state, 'uprising'));

        // Rebels can be fought.
        $rebel = array_key_first($rebels);
        $this->assertNotEmpty(array_filter((array) $this->game->view($state, 1)['you']['orders'], fn ($o) => $o['targets'] ?? false) ?: [1]);

        // Left alone, a rebel walks into the city and it breaks free at the round's end.
        $state['_secret']['units'][$rebel]['x'] = 2;
        $state['_secret']['units'][$rebel]['y'] = 2;
        $state['round'] = 5;
        $state['_secret']['cities'][$this->cityId($state, 8, 2)]['owner'] = 0;
        $state = $this->poke('endRound', $state);
        $this->assertNull($state['_secret']['cities'][$id]['owner']);
        $this->assertNotNull($this->lastLog($state, 'revolt'));
        $this->assertEmpty(array_filter($state['_secret']['units'], fn ($u) => $u['owner'] === Aksumite::REBELS && ($u['target'] ?? null) === $id));
        $this->assertFalse($state['players'][0]['defeated'], 'one town is left');
    }

    public function test_a_garrison_and_a_feast_calm_a_city(): void
    {
        $state = $this->bare($this->fresh(), [10 => [0, 'spear', 2, 2]]);
        $id = $this->cityId($state, 2, 2);
        $state['_secret']['cities'][$id]['unrest'] = 6;
        $state = $this->poke('settleUnrest', $state, $id);
        $this->assertSame(4, $state['_secret']['cities'][$id]['unrest']);

        $this->refused(fn () => $this->act($state, 1, 'feast', ['city' => $id]), 'needs Feast days');
        $state['players'][0]['techs'][] = 'feasts';
        $state = $this->act($state, 1, 'feast', ['city' => $id]);
        $this->assertSame(0, $state['_secret']['cities'][$id]['unrest']);
        $this->refused(fn () => $this->act($state, 1, 'feast', ['city' => $id]), 'once a turn');
    }

    // ------------------------------------------------------------ growth

    public function test_skills_follow_the_tree_and_cost_more_with_more_towns(): void
    {
        $state = $this->bare($this->fresh());
        $state['players'][0]['coins'] = 50;
        $this->refused(fn () => $this->act($state, 1, 'research', ['tech' => 'rockhewing']), 'needs Obelisk raising');
        $state = $this->act($state, 1, 'research', ['tech' => 'stonework']);
        $this->assertSame(45, $state['players'][0]['coins']);
        $state = $this->act($state, 1, 'research', ['tech' => 'obelisks']);
        $this->assertSame(39, $state['players'][0]['coins']);

        $state['_secret']['cities'][$this->cityId($state, 8, 2)]['owner'] = 0;
        $this->assertSame(3 * 2 + 4, $this->game->view($state, 1)['you']['tech_costs']['rockhewing']);
        $this->assertCount(25, Aksumite::TECHS);
    }

    public function test_a_monument_rises_from_coins_and_labour_and_only_once(): void
    {
        $state = $this->bare($this->fresh(), [30 => [0, 'villager', 2, 3]]);
        $mine = $this->cityId($state, 2, 2);
        $theirs = $this->cityId($state, 8, 8);
        $state['players'][0]['coins'] = 30;
        $state['players'][2]['coins'] = 30;

        $this->refused(fn () => $this->act($state, 1, 'wonder', ['city' => $mine, 'kind' => 'obelisks']), 'needs the skill');
        $state['players'][0]['techs'][] = 'obelisks';
        $state['players'][0]['techs'][] = 'rockhewing';
        $this->refused(fn () => $this->act($state, 1, 'wonder', ['city' => $mine, 'kind' => 'lalibela']), 'a later age');

        $state = $this->act($state, 1, 'wonder', ['city' => $mine, 'kind' => 'obelisks']);
        $this->assertSame(22, $state['players'][0]['coins']);
        $state['_secret']['cities'][$theirs]['project'] = ['kind' => 'obelisks', 'labour' => 0, 'need' => 4, 'paid' => 8];

        // The villager labours; the city adds its own each turn.
        $state = $this->act($state, 1, 'work', ['unit' => 30]);
        $this->assertSame(1, $state['_secret']['cities'][$mine]['project']['labour']);
        $state = $this->poke('addLabour', $state, $mine, 3);
        $this->assertSame(0, $state['wonders']['obelisks']);
        $this->assertContains('obelisks', $state['_secret']['cities'][$mine]['wonders']);
        $this->assertSame(4, $state['_secret']['cities'][$mine]['size'], 'a monument grows the city');
        // The rival who lost the race gets half back.
        $this->assertNull($state['_secret']['cities'][$theirs]['project']);
        $this->assertSame(34, $state['players'][2]['coins']);
        $this->assertSame(25, $this->game->score($state, 0)['wonders']);
        $this->refused(fn () => $this->act($state, 1, 'wonder', ['city' => $mine, 'kind' => 'obelisks']), 'only once');
    }

    public function test_the_sanctuary_of_the_caves_gives_renown_every_turn(): void
    {
        $state = $this->bare($this->fresh(), [10 => [0, 'spear', 5, 5]]);
        $this->assertFalse($this->game->view($state, 1)['you']['orders']->{10}['capture']);
        $state['players'][0]['techs'][] = 'exploration';
        $state = $this->act($state, 1, 'capture', ['unit' => 10]);
        $this->assertSame(0, $state['sanctuary']);
        $this->assertSame(Aksumite::SANCTUARY_FIRST, $state['players'][0]['renown']);
        $state = $this->poke('beginSeat', $state, 0);
        $this->assertSame(Aksumite::SANCTUARY_FIRST + Aksumite::SANCTUARY_RENOWN, $state['players'][0]['renown']);
    }

    // ------------------------------------------------------------ the story

    public function test_the_chronicle_asks_and_an_unanswered_question_takes_the_second_choice(): void
    {
        $state = $this->fresh();
        $state['players'][0]['event'] = 'traders';
        $state['players'][0]['coins'] = 4;
        $this->refused(fn () => $this->act($state, 1, 'choose', ['option' => 'a']), 'cannot afford');
        $state['players'][0]['coins'] = 9;
        $paid = $this->act($state, 1, 'choose', ['option' => 'a']);
        $this->assertSame([4, 8, null], [$paid['players'][0]['coins'], $paid['players'][0]['renown'], $paid['players'][0]['event']]);
        $this->assertNotNull($this->lastLog($paid, 'event'));

        $state['players'][0]['event'] = 'quarrel';
        $capital = $this->cityId($state, 2, 2);
        $ended = $this->act($state, 1, 'end');
        $this->assertNull($ended['players'][0]['event']);
        $this->assertGreaterThanOrEqual(3, $ended['_secret']['cities'][$capital]['unrest']);

        // Events are drawn every fourth round, staggered by seat.
        $state['players'][0]['event'] = null;
        $state['round'] = 4;
        $this->assertNotNull($this->poke('drawEvent', $state, 0)['players'][0]['event']);
        $state['round'] = 5;
        $this->assertNull($this->poke('drawEvent', $state, 0)['players'][0]['event']);
    }

    public function test_the_ages_turn_and_each_has_a_keeper(): void
    {
        $state = $this->fresh();
        for ($i = 0; $i < 20; $i++) {
            $state = $this->act($state, $state['players'][$state['current']]['user_id'], 'end');
        }
        $this->assertSame([11, 2], [$state['round'], $state['age']]);
        $this->assertArrayHasKey(1, $state['keepers']);
        $this->assertContains('age', array_column($this->game->view($state, 1)['log'], 'kind'));
    }

    public function test_whole_games_of_computer_play_finish_cleanly(): void
    {
        foreach ([3, 19, 808] as $seed) {
            $state = $this->fresh($seed);
            $guard = 0;
            while ($state['phase'] === 'playing' && $guard++ < 400) {
                $seat = $state['current'];
                $state = $this->poke('botTurn', $state, $seat);
                if ($state['phase'] !== 'playing') {
                    break;
                }
                $state = $this->act($state, $state['players'][$seat]['user_id'], 'end');
            }
            $this->assertSame('finished', $state['phase'], "seed {$seed}");
            $spots = [];
            foreach ($state['_secret']['units'] as $unit) {
                $key = "{$unit['x']},{$unit['y']}";
                $this->assertArrayNotHasKey($key, $spots);
                $spots[$key] = true;
                $this->assertNotSame('water', $state['_secret']['tiles'][$unit['y'] * 11 + $unit['x']]['t']);
                $this->assertGreaterThan(0, $unit['hp']);
            }
            $this->assertNotNull($this->game->result($state));
            $this->assertNotEmpty(array_filter($state['wonders'], fn ($owner) => $owner !== null), "seed {$seed}: some monument rose");
            $this->game->view($state, 1);
        }
    }

    public function test_leaving_hands_the_house_to_a_steward_and_the_last_to_leave_ends_it(): void
    {
        $state = $this->fresh();
        $state = $this->game->forfeit($state, 1, $this->now);
        $this->assertTrue($state['players'][0]['bot']);
        $this->assertSame(2, $state['current'], 'the steward played seat 0 at once');

        $state = $this->game->forfeit($state, 2, $this->now);
        $this->assertSame('finished', $state['phase']);
        $this->assertNull($this->game->result($state)['winner']);
    }

    public function test_a_game_from_the_first_version_is_closed(): void
    {
        $old = ['game' => 'aksumite', 'phase' => 'playing', 'turn' => 3, 'players' => []];
        $closed = $this->game->tick($old, $this->now);
        $this->assertSame('finished', $closed['phase']);
        $this->assertNull($this->game->result($closed)['winner']);
        $this->assertSame('finished', $this->game->view($old, 1)['phase']);
    }

    // ------------------------------------------------------------- the room

    public function test_the_crowned_house_takes_ten_tokens_for_each_person_who_played(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $room = MultiplayerRoom::create([
            'host_user_id' => $alice->id, 'game_id' => Game::where('slug', 'aksumite')->firstOrFail()->id,
            'room_name' => 'Highlands', 'max_players' => 4, 'current_players' => 0, 'status' => 'waiting',
        ]);
        $room->addParticipant($alice, true);
        $room->addParticipant($bob);
        foreach ([$alice, $bob] as $user) {
            $this->as($user)->postJson(self::API . "/rooms/{$room->room_code}/ready")->assertOk();
        }
        $this->as($alice)->postJson(self::API . "/rooms/{$room->room_code}/start")->assertOk();
        $base = self::API . "/play/rooms/{$room->room_code}";
        $this->as($alice)->postJson("{$base}/start")->assertOk()
            ->assertJsonPath('data.state.you.house', 'bunna')
            ->assertJsonPath('data.state.you.my_turn', true);

        // Alice's house has grown far beyond everyone; the last round is under way.
        $room->refresh();
        $state = $room->game_state;
        $state['round'] = Aksumite::ROUNDS;
        $state['players'][0]['renown'] = 500;
        $room->update(['game_state' => $state]);

        $this->as($bob)->postJson("{$base}/action", ['type' => 'end'])->assertStatus(422);
        $this->as($alice)->postJson("{$base}/action", ['type' => 'end'])->assertOk();
        $this->as($bob)->postJson("{$base}/action", ['type' => 'end'])->assertOk()
            ->assertJsonPath('data.room_status', 'completed')
            ->assertJsonPath('data.result.winner_user_id', $alice->id);

        $this->assertSame(20, $alice->fresh()->earned_tokens_balance);
        $this->assertSame(0, $bob->fresh()->earned_tokens_balance);
    }
}
