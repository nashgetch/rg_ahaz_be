<?php

declare(strict_types=1);

namespace App\Multiplayer\Games;

use App\Multiplayer\Contracts\MultiplayerGame;
use App\Multiplayer\GameRuleException;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Aksumite: four highland houses grow small kingdoms on one map.
 *
 * Everyone plays the same turn at once: moves land the moment they are
 * made, and the turn ends when every person has tapped "End turn" or the
 * clock runs out. Computer houses fill the empty corners and play at the
 * start of each turn.
 *
 * Conflict is light: a raid pushes the weaker unit back or sends it home,
 * nobody is killed, and a capital can never be taken. After the last turn
 * the house with the most prosperity wins.
 *
 * The map is made from a seed and is the same quarter turned four times, so
 * every corner starts alike. Each house sees only what its units and cities
 * can see; what it has seen once stays on its map.
 */
final class Aksumite implements MultiplayerGame
{
    public const SIZE = 9;
    public const TABLE = 4;
    public const TURNS = 18;
    public const TURN_SECONDS = 40;
    public const START_COINS = 5;
    public const MAX_LEVEL = 5;

    /** One house per corner, in seat order. Landscapes and trades, never peoples. */
    public const HOUSES = ['bunna', 'amole', 'tana', 'dega'];

    /** What each house knows from the start. */
    public const HOUSE_TECH = ['bunna' => 'coffee', 'amole' => 'horses', 'tana' => 'tankwa', 'dega' => 'climbing'];

    /** The capitals, one per seat: the same spot turned a quarter each time. */
    public const CORNERS = [[1, 1], [7, 1], [7, 7], [1, 7]];

    public const UNITS = [
        'guard' => ['cost' => 2, 'move' => 1, 'strength' => 2, 'tech' => null],
        'rider' => ['cost' => 3, 'move' => 2, 'strength' => 2, 'tech' => 'horses'],
        'shield' => ['cost' => 5, 'move' => 1, 'strength' => 4, 'tech' => 'iron'],
    ];

    public const TECHS = [
        'coffee' => ['tier' => 1, 'needs' => null],
        'horses' => ['tier' => 1, 'needs' => null],
        'climbing' => ['tier' => 1, 'needs' => null],
        'tankwa' => ['tier' => 1, 'needs' => null],
        'trade' => ['tier' => 2, 'needs' => 'horses'],
        'mining' => ['tier' => 2, 'needs' => 'climbing'],
        'stone' => ['tier' => 2, 'needs' => 'climbing'],
        'geez' => ['tier' => 2, 'needs' => 'coffee'],
        'iron' => ['tier' => 3, 'needs' => 'mining'],
    ];

    public const TIER_COST = [1 => 4, 2 => 7, 3 => 10];

    /** What can be gathered, where, for how much, and how much a city grows from it. */
    public const RESOURCES = [
        'teff' => ['terrain' => 'field', 'cost' => 2, 'pop' => 1, 'tech' => null],
        'coffee' => ['terrain' => 'forest', 'cost' => 2, 'pop' => 1, 'tech' => 'coffee'],
        'fish' => ['terrain' => 'water', 'cost' => 2, 'pop' => 1, 'tech' => 'tankwa'],
        'salt' => ['terrain' => 'salt', 'cost' => 3, 'pop' => 2, 'tech' => 'trade'],
        'gold' => ['terrain' => 'mountain', 'cost' => 5, 'pop' => 2, 'tech' => 'mining'],
    ];

    public const BUILDINGS = [
        'market' => ['cost' => 5, 'tech' => 'trade', 'points' => 3],
        'stela' => ['cost' => 6, 'tech' => 'stone', 'points' => 8],
        'great' => ['cost' => 15, 'tech' => 'stone', 'points' => 25],
    ];

    /** Prosperity: what each thing is worth at the end. */
    public const POINTS = ['level' => 5, 'land' => 1, 'tech' => 2, 'geez' => 6, 'explored_per' => 6];

    /** Aksumite-era places, for the cities. */
    private const CAPITAL_NAMES = ['Yeha', 'Adulis', 'Matara', 'Qohaito'];
    private const VILLAGE_NAMES = ['Dungur', 'Gobedra', 'Hawulti', 'Wuqro', 'Kaskase', 'Haltet', 'Beta Samati', 'Ona Nagast'];

    private const BOT_NAMES = ['Ezana', 'Kaleb', 'Saba', 'Gebre', 'Wazeba', 'Selam'];

    /** The order a computer house learns things in. */
    private const BOT_TECHS = ['horses', 'coffee', 'climbing', 'trade', 'stone', 'mining', 'tankwa', 'geez', 'iron'];

    public static function slug(): string
    {
        return 'aksumite';
    }

    public function minPlayers(): int
    {
        return 2;
    }

    public function maxPlayers(): int
    {
        return self::TABLE;
    }

    // ------------------------------------------------------------- start

    public function start(array $players, CarbonInterface $now, array $options = []): array
    {
        $humans = array_values(array_map(fn ($player) => [
            'user_id' => (int) $player['user_id'],
            'username' => $player['username'],
            'bot' => false,
        ], $players));

        // Two people face each other across the map; computer houses take the other corners.
        $seatOrder = [0, 2, 1, 3];
        $seats = array_fill(0, self::TABLE, null);
        foreach ($humans as $i => $human) {
            $seats[$seatOrder[$i]] = $human;
        }
        $taken = array_column($humans, 'username');
        $botNames = array_values(array_filter(self::BOT_NAMES, fn ($name) => !in_array($name, $taken, true)));
        $b = 0;
        foreach ($seats as $seat => $player) {
            if ($player === null) {
                $seats[$seat] = ['user_id' => -($b + 1), 'username' => $botNames[$b] ?? 'House ' . ($seat + 1), 'bot' => true];
                $b++;
            }
        }

        $seed = (int) ($options['seed'] ?? random_int(1, PHP_INT_MAX >> 1));
        [$tiles, $villages] = $this->makeMap($seed);

        $state = [
            'game' => self::slug(),
            'phase' => 'playing',
            'turn' => 0,
            'turns' => self::TURNS,
            'turn_seconds' => self::TURN_SECONDS,
            'size' => self::SIZE,
            'deadline' => null,
            'end_reason' => null,
            'final' => null,
            'players' => [],
            '_secret' => [
                'seed' => $seed,
                'tiles' => $tiles,
                'cities' => [],
                'units' => [],
                'territory' => [],
                'explored' => [],
                'next_id' => 1,
                'log' => [],
            ],
        ];

        foreach ($seats as $seat => $player) {
            $house = self::HOUSES[$seat];
            $state['players'][] = $player + [
                'seat' => $seat,
                'house' => $house,
                'human' => !$player['bot'],
                'out' => false,
                'ended' => false,
                'coins' => self::START_COINS,
                'techs' => [self::HOUSE_TECH[$house]],
            ];
            $state['_secret']['explored'][$seat] = str_repeat('0', self::SIZE * self::SIZE);
        }

        // A capital and a guard in every corner.
        foreach (self::CORNERS as $seat => [$x, $y]) {
            $id = $this->newCity($state, $x, $y, self::CAPITAL_NAMES[$seat], 1, true);
            $this->takeCity($state, $id, $seat);
            $this->newUnit($state, $seat, 'guard', $x, $y);
        }

        // Neutral villages, and Aksum itself in the middle.
        $names = self::VILLAGE_NAMES;
        foreach ($villages as $i => [$x, $y]) {
            $this->newCity($state, $x, $y, $names[$i % count($names)], 1, false);
        }
        $this->newCity($state, 4, 4, 'Aksum', 2, false);

        return $this->beginTurn($state, $this->ms($now));
    }

    /**
     * One quarter of the map, turned four times. Returns the tiles and the
     * neutral villages. Rolled again until every village and the middle can
     * be walked to from the capital.
     *
     * @return array{0: array<int, array>, 1: array<int, array{0:int,1:int}>}
     */
    private function makeMap(int $seed): array
    {
        $random = new Randomizer(new Mt19937($seed));

        for ($attempt = 0; $attempt < 60; $attempt++) {
            $quarter = [];
            // The capital's own ring: fields, one with teff and one coffee forest.
            $ring = [];
            for ($y = 0; $y <= 2; $y++) {
                for ($x = 0; $x <= 2; $x++) {
                    if ([$x, $y] !== [1, 1]) {
                        $ring[] = [$x, $y];
                    }
                }
            }
            $ring = $random->shuffleArray($ring);
            foreach ($ring as $i => [$x, $y]) {
                $quarter["$x,$y"] = match ($i) {
                    0 => ['t' => 'field', 'r' => 'teff'],
                    1 => ['t' => 'forest', 'r' => 'coffee'],
                    2, 3 => ['t' => $random->getInt(0, 1) ? 'forest' : 'field', 'r' => null],
                    default => ['t' => 'field', 'r' => null],
                };
            }
            $quarter['1,1'] = ['t' => 'field', 'r' => null];

            // The rest of the quarter: a lake, a salt flat, a mountain, two villages.
            $rest = [];
            for ($y = 0; $y <= 4; $y++) {
                for ($x = 0; $x <= 3; $x++) {
                    if (!isset($quarter["$x,$y"])) {
                        $rest[] = [$x, $y];
                    }
                }
            }
            $rest = $random->shuffleArray($rest);
            $villages = [];
            foreach ($rest as $i => [$x, $y]) {
                $quarter["$x,$y"] = match (true) {
                    $i === 0 => ['t' => 'water', 'r' => 'fish'],
                    $i === 1 => ['t' => 'salt', 'r' => 'salt'],
                    $i === 2 => ['t' => 'mountain', 'r' => 'gold'],
                    $i <= 4 => ['t' => 'field', 'r' => null, 'village' => true],
                    default => $this->rollTile($random),
                };
                if (!empty($quarter["$x,$y"]['village'])) {
                    $villages[] = [$x, $y];
                }
            }

            // Turn the quarter round the middle.
            $tiles = array_fill(0, self::SIZE * self::SIZE, null);
            $allVillages = [];
            foreach ($quarter as $key => $tile) {
                [$x, $y] = array_map('intval', explode(',', $key));
                for ($r = 0; $r < 4; $r++) {
                    $tiles[$this->idx($x, $y)] = ['t' => $tile['t'], 'r' => $tile['r'], 'h' => false];
                    [$x, $y] = [self::SIZE - 1 - $y, $x];
                }
            }
            foreach ($villages as [$x, $y]) {
                for ($r = 0; $r < 4; $r++) {
                    $allVillages[] = [$x, $y];
                    [$x, $y] = [self::SIZE - 1 - $y, $x];
                }
            }
            $tiles[$this->idx(4, 4)] = ['t' => 'field', 'r' => null, 'h' => false];

            if ($this->connected($tiles, [1, 1], array_merge($villages, [[4, 4]]))) {
                // Order the villages so each house's nearest two come out evenly named.
                return [$tiles, $allVillages];
            }
        }

        throw new \RuntimeException('Could not make an Aksumite map.');
    }

    private function rollTile(Randomizer $random): array
    {
        $roll = $random->getInt(1, 100);

        return match (true) {
            $roll <= 30 => ['t' => 'field', 'r' => $random->getInt(1, 100) <= 35 ? 'teff' : null],
            $roll <= 70 => ['t' => 'forest', 'r' => $random->getInt(1, 100) <= 40 ? 'coffee' : null],
            $roll <= 82 => ['t' => 'mountain', 'r' => null],
            $roll <= 92 => ['t' => 'water', 'r' => $random->getInt(1, 100) <= 50 ? 'fish' : null],
            default => ['t' => 'salt', 'r' => 'salt'],
        };
    }

    /** Can every target be walked to from the start without climbing or boats? */
    private function connected(array $tiles, array $from, array $targets): bool
    {
        $seen = [$this->idx(...$from) => true];
        $queue = [$from];
        while ($queue) {
            [$x, $y] = array_shift($queue);
            foreach ($this->around($x, $y) as [$nx, $ny]) {
                $i = $this->idx($nx, $ny);
                if (!isset($seen[$i]) && in_array($tiles[$i]['t'], ['field', 'forest', 'salt'], true)) {
                    $seen[$i] = true;
                    $queue[] = [$nx, $ny];
                }
            }
        }

        foreach ($targets as $target) {
            if (!isset($seen[$this->idx(...$target)])) {
                return false;
            }
        }

        return true;
    }

    // ------------------------------------------------------------- moves

    public function act(array $state, int $userId, string $action, array $payload, CarbonInterface $now): array
    {
        if ($state['phase'] !== 'playing') {
            throw new GameRuleException('The game is over.');
        }
        if ($this->ms($now) >= $this->deadlineMs($state)) {
            throw new GameRuleException('That turn is over. A new one has begun.');
        }

        $seat = $this->seatOf($state, $userId);
        if ($seat === null || $state['players'][$seat]['out']) {
            throw new GameRuleException('You are not playing in this game.');
        }
        if ($state['players'][$seat]['ended'] && $action !== 'end') {
            throw new GameRuleException('You have ended your turn.');
        }

        $state = match ($action) {
            'move' => $this->move($state, $seat, (int) ($payload['unit'] ?? 0), (int) ($payload['x'] ?? -1), (int) ($payload['y'] ?? -1)),
            'raid' => $this->raid($state, $seat, (int) ($payload['unit'] ?? 0), (int) ($payload['x'] ?? -1), (int) ($payload['y'] ?? -1)),
            'claim' => $this->claim($state, $seat, (int) ($payload['unit'] ?? 0)),
            'train' => $this->train($state, $seat, (int) ($payload['city'] ?? 0), (string) ($payload['kind'] ?? '')),
            'harvest' => $this->harvest($state, $seat, (int) ($payload['x'] ?? -1), (int) ($payload['y'] ?? -1)),
            'research' => $this->research($state, $seat, (string) ($payload['tech'] ?? '')),
            'build' => $this->build($state, $seat, (int) ($payload['city'] ?? 0), (string) ($payload['kind'] ?? '')),
            'end' => $this->endTurn($state, $seat, $this->ms($now)),
            default => throw new GameRuleException('Unknown move.'),
        };

        return $this->reveal($state);
    }

    private function move(array $state, int $seat, int $unitId, int $x, int $y): array
    {
        $unit = $this->ownUnit($state, $seat, $unitId);
        if ($unit['moved'] || $unit['acted']) {
            throw new GameRuleException('That unit has already moved this turn.');
        }
        if (!in_array([$x, $y], $this->reach($state, $unitId), true)) {
            throw new GameRuleException('That unit cannot get there this turn.');
        }

        $state['_secret']['units'][$unitId]['x'] = $x;
        $state['_secret']['units'][$unitId]['y'] = $y;
        $state['_secret']['units'][$unitId]['moved'] = true;

        return $state;
    }

    /**
     * A light raid on a neighbouring unit. The stronger side wins: a beaten
     * defender is pushed back a step (or sent home when it cannot go back)
     * and the raider takes its place; a beaten raider simply stays put.
     */
    private function raid(array $state, int $seat, int $unitId, int $x, int $y): array
    {
        $unit = $this->ownUnit($state, $seat, $unitId);
        if ($unit['acted']) {
            throw new GameRuleException('That unit has already acted this turn.');
        }
        $targetId = $this->unitAt($state, $x, $y);
        $target = $targetId ? $state['_secret']['units'][$targetId] : null;
        if (!$target || $target['owner'] === $seat) {
            throw new GameRuleException('There is nobody there to raid.');
        }
        if (max(abs($unit['x'] - $x), abs($unit['y'] - $y)) !== 1) {
            throw new GameRuleException('Raids are only on a neighbouring square.');
        }

        $attack = $this->attackPower($state, $unitId, $targetId);
        $defence = $this->defencePower($state, $targetId);
        $won = $attack > $defence;

        $state['_secret']['units'][$unitId]['moved'] = true;
        $state['_secret']['units'][$unitId]['acted'] = true;

        if (!$won) {
            return $this->log($state, ['kind' => 'held', 'seat' => $seat, 'target' => $target['owner'], 'x' => $x, 'y' => $y, 'unit' => $unit['kind'], 'other' => $target['kind']]);
        }

        // Pushed straight back, if that square is open to it; otherwise home.
        $dx = $x - $unit['x'];
        $dy = $y - $unit['y'];
        $bx = $x + $dx;
        $by = $y + $dy;
        if ($this->inside($bx, $by) && $this->canStand($state, $target['owner'], $bx, $by)) {
            $state['_secret']['units'][$targetId]['x'] = $bx;
            $state['_secret']['units'][$targetId]['y'] = $by;
            $how = 'pushed';
        } else {
            [$state, $how] = $this->sendHome($state, $targetId);
        }

        // The raider steps into the square it cleared, if it can stand there.
        if ($this->canStand($state, $seat, $x, $y)) {
            $state['_secret']['units'][$unitId]['x'] = $x;
            $state['_secret']['units'][$unitId]['y'] = $y;
        }

        return $this->log($state, ['kind' => $how, 'seat' => $seat, 'target' => $target['owner'], 'x' => $x, 'y' => $y, 'unit' => $unit['kind'], 'other' => $target['kind']]);
    }

    /** Take the village or city the unit stands on. */
    private function claim(array $state, int $seat, int $unitId): array
    {
        $unit = $this->ownUnit($state, $seat, $unitId);
        if ($unit['acted']) {
            throw new GameRuleException('That unit has already acted this turn.');
        }
        $cityId = $this->cityAt($state, $unit['x'], $unit['y']);
        $city = $cityId ? $state['_secret']['cities'][$cityId] : null;
        if (!$city || $city['owner'] === $seat) {
            throw new GameRuleException('There is nothing to claim here.');
        }
        if ($city['capital']) {
            throw new GameRuleException('A capital cannot be taken.');
        }
        // Someone else's city must be held for a whole turn first.
        if ($city['owner'] !== null && $unit['moved']) {
            throw new GameRuleException('Hold the city until your next turn to take it.');
        }

        $from = $city['owner'];
        $state = $this->takeCity($state, $cityId, $seat);
        $state['_secret']['units'][$unitId]['moved'] = true;
        $state['_secret']['units'][$unitId]['acted'] = true;

        return $this->log($state, ['kind' => $from === null ? 'claim' : 'capture', 'seat' => $seat, 'target' => $from, 'x' => $unit['x'], 'y' => $unit['y'], 'city' => $city['name']]);
    }

    private function train(array $state, int $seat, int $cityId, string $kind): array
    {
        $city = $state['_secret']['cities'][$cityId] ?? null;
        if (!$city || $city['owner'] !== $seat) {
            throw new GameRuleException('That is not your city.');
        }
        $spec = self::UNITS[$kind] ?? null;
        if (!$spec) {
            throw new GameRuleException('Unknown unit.');
        }
        if ($spec['tech'] && !$this->knows($state, $seat, $spec['tech'])) {
            throw new GameRuleException('Learn ' . $this->techName($spec['tech']) . ' first.');
        }
        if ($this->unitAt($state, $city['x'], $city['y'])) {
            throw new GameRuleException('Move the unit out of the city first.');
        }
        if ($this->unitCount($state, $seat) >= $this->unitCap($state, $seat)) {
            throw new GameRuleException('Your cities cannot feed more units. Grow them first.');
        }
        $state = $this->pay($state, $seat, $spec['cost']);
        $this->newUnit($state, $seat, $kind, $city['x'], $city['y'], fresh: true);

        return $state;
    }

    private function harvest(array $state, int $seat, int $x, int $y): array
    {
        if (!$this->inside($x, $y)) {
            throw new GameRuleException('That is off the map.');
        }
        $tile = $state['_secret']['tiles'][$this->idx($x, $y)];
        $cityId = $state['_secret']['territory'][$this->idx($x, $y)] ?? null;
        if (!$cityId || $state['_secret']['cities'][$cityId]['owner'] !== $seat) {
            throw new GameRuleException('That land belongs to none of your cities.');
        }
        $spec = $tile['r'] ? self::RESOURCES[$tile['r']] : null;
        if (!$spec || $tile['h']) {
            throw new GameRuleException('There is nothing to gather there.');
        }
        if ($spec['tech'] && !$this->knows($state, $seat, $spec['tech'])) {
            throw new GameRuleException('Learn ' . $this->techName($spec['tech']) . ' first.');
        }

        $state = $this->pay($state, $seat, $spec['cost']);
        $state['_secret']['tiles'][$this->idx($x, $y)]['h'] = true;

        return $this->grow($state, $cityId, $spec['pop']);
    }

    private function research(array $state, int $seat, string $tech): array
    {
        $spec = self::TECHS[$tech] ?? null;
        if (!$spec) {
            throw new GameRuleException('Unknown skill.');
        }
        if ($this->knows($state, $seat, $tech)) {
            throw new GameRuleException('You know that already.');
        }
        if ($spec['needs'] && !$this->knows($state, $seat, $spec['needs'])) {
            throw new GameRuleException('Learn ' . $this->techName($spec['needs']) . ' first.');
        }
        $state = $this->pay($state, $seat, $this->techCost($state, $seat, $tech));
        $state['players'][$seat]['techs'][] = $tech;

        return $state;
    }

    private function build(array $state, int $seat, int $cityId, string $kind): array
    {
        $city = $state['_secret']['cities'][$cityId] ?? null;
        if (!$city || $city['owner'] !== $seat) {
            throw new GameRuleException('That is not your city.');
        }
        $spec = self::BUILDINGS[$kind] ?? null;
        if (!$spec) {
            throw new GameRuleException('Unknown building.');
        }
        if (!$this->knows($state, $seat, $spec['tech'])) {
            throw new GameRuleException('Learn ' . $this->techName($spec['tech']) . ' first.');
        }
        if ($city[$kind]) {
            throw new GameRuleException('This city has one already.');
        }
        if ($kind === 'great') {
            if (!$city['capital'] || $city['home'] !== $seat) {
                throw new GameRuleException('The Great Stela can only rise in your own capital.');
            }
        }

        $state = $this->pay($state, $seat, $spec['cost']);
        $state['_secret']['cities'][$cityId][$kind] = true;

        return $kind === 'great'
            ? $this->log($state, ['kind' => 'great', 'seat' => $seat, 'target' => null, 'x' => $city['x'], 'y' => $city['y'], 'city' => $city['name']])
            : $state;
    }

    private function endTurn(array $state, int $seat, int $t): array
    {
        $state['players'][$seat]['ended'] = true;

        foreach ($state['players'] as $player) {
            if (!$player['bot'] && !$player['out'] && !$player['ended']) {
                return $state;
            }
        }

        // Everyone is done: on to the next turn without waiting for the clock.
        return $this->beginTurn($state, $t);
    }

    // -------------------------------------------------------------- clock

    public function tick(array $state, CarbonInterface $now): array
    {
        if ($state['phase'] !== 'playing') {
            return $state;
        }
        $t = $this->ms($now);
        if ($t < $this->deadlineMs($state)) {
            return $state;
        }

        return $this->reveal($this->beginTurn($state, $t));
    }

    public function forfeit(array $state, int $userId, CarbonInterface $now): array
    {
        $seat = $this->seatOf($state, $userId);
        if ($seat === null || $state['phase'] !== 'playing' || $state['players'][$seat]['out']) {
            return $state;
        }

        // A computer steward runs the house for the rest of the game.
        $state['players'][$seat]['out'] = true;
        $state['players'][$seat]['bot'] = true;
        $state = $this->log($state, ['kind' => 'left', 'seat' => $seat, 'target' => null, 'x' => null, 'y' => null]);

        if (array_filter($state['players'], fn ($player) => !$player['bot']) === []) {
            return $this->finish($state, 'empty');
        }

        // The one who left may have been the last still to end the turn.
        foreach ($state['players'] as $player) {
            if (!$player['bot'] && !$player['ended']) {
                return $state;
            }
        }

        return $this->reveal($this->beginTurn($state, $this->ms($now)));
    }

    /** Close the turn that is on, pay everyone, and open the next (or end the game). */
    private function beginTurn(array $state, int $t): array
    {
        if ($state['turn'] >= self::TURNS) {
            return $this->finish($state, 'turns');
        }

        $state['turn']++;
        $state['deadline'] = $this->iso($t + self::TURN_SECONDS * 1000);

        foreach ($state['players'] as $seat => $player) {
            $state['players'][$seat]['ended'] = false;
            // The first turn is paid by the starting purse.
            if ($state['turn'] > 1) {
                $state['players'][$seat]['coins'] += $this->income($state, $seat);
            }
        }
        foreach ($state['_secret']['units'] as $id => $unit) {
            $state['_secret']['units'][$id]['moved'] = false;
            $state['_secret']['units'][$id]['acted'] = false;
        }

        foreach ($state['players'] as $seat => $player) {
            if ($player['bot']) {
                $state = $this->botTurn($state, $seat);
                $state['players'][$seat]['ended'] = true;
            }
        }

        return $this->reveal($state);
    }

    private function finish(array $state, string $why): array
    {
        $final = [];
        foreach ($state['players'] as $seat => $player) {
            $final[$seat] = $this->score($state, $seat);
        }

        $state['phase'] = 'finished';
        $state['end_reason'] = $why;
        $state['final'] = $final;
        $state['deadline'] = null;

        return $state;
    }

    public function result(array $state): ?array
    {
        if ($state['phase'] !== 'finished') {
            return null;
        }

        $rows = [];
        foreach ($state['players'] as $seat => $player) {
            $rows[] = [
                'user_id' => $player['user_id'],
                'score' => $state['final'][$seat]['total'],
                'human' => $player['human'],
                'out' => $player['out'],
                'seat' => $seat,
            ];
        }
        usort($rows, fn ($a, $b) => [$b['score'], $a['seat']] <=> [$a['score'], $b['seat']]);

        // The top house wins, if it was a person still at the table. Ties go to the earlier seat.
        $top = $rows[0];
        $winner = $top['human'] && !$top['out'] && $state['end_reason'] === 'turns' ? $top['user_id'] : null;

        return [
            'winner' => $winner,
            'winners' => $winner ? [$winner] : [],
            'humans' => count(array_filter($state['players'], fn ($player) => $player['human'])),
            'ranking' => array_values(array_map(
                fn ($row) => ['user_id' => $row['user_id'], 'score' => $row['score']],
                array_filter($rows, fn ($row) => $row['human'])
            )),
        ];
    }

    // --------------------------------------------------------------- view

    public function view(array $state, int $userId): array
    {
        $seat = $this->seatOf($state, $userId);
        $finished = $state['phase'] === 'finished';
        $sees = $seat === null || $finished ? null : $this->visible($state, $seat);
        $explored = $seat === null || $finished ? null : $state['_secret']['explored'][$seat];

        $tiles = [];
        foreach ($state['_secret']['tiles'] as $i => $tile) {
            if ($explored !== null && $explored[$i] !== '1') {
                $tiles[] = null;
                continue;
            }
            $cityId = $state['_secret']['territory'][$i] ?? null;
            $tiles[] = [
                't' => $tile['t'],
                'r' => $tile['r'],
                'h' => $tile['h'],
                'o' => $cityId ? $state['_secret']['cities'][$cityId]['owner'] : null,
                'v' => $sees === null || isset($sees[$i]),
            ];
        }

        $cities = [];
        foreach ($state['_secret']['cities'] as $city) {
            if ($explored !== null && $explored[$this->idx($city['x'], $city['y'])] !== '1') {
                continue;
            }
            $cities[] = [
                'id' => $city['id'], 'name' => $city['name'], 'x' => $city['x'], 'y' => $city['y'],
                'owner' => $city['owner'], 'level' => $city['level'], 'pop' => $city['pop'], 'need' => $city['level'] + 1,
                'capital' => $city['capital'], 'market' => $city['market'], 'stela' => $city['stela'], 'great' => $city['great'],
            ];
        }

        $units = [];
        foreach ($state['_secret']['units'] as $unit) {
            if ($sees !== null && !isset($sees[$this->idx($unit['x'], $unit['y'])])) {
                continue;
            }
            $units[] = ['id' => $unit['id'], 'owner' => $unit['owner'], 'kind' => $unit['kind'], 'x' => $unit['x'], 'y' => $unit['y']]
                + ($unit['owner'] === $seat ? ['moved' => $unit['moved'], 'acted' => $unit['acted']] : []);
        }

        $players = [];
        foreach ($state['players'] as $i => $player) {
            $players[] = [
                'user_id' => $player['user_id'],
                'username' => $player['username'],
                'bot' => $player['bot'],
                'human' => $player['human'],
                'seat' => $i,
                'house' => $player['house'],
                'out' => $player['out'],
                'ended' => $player['ended'],
                'score' => $finished ? $state['final'][$i]['total'] : $this->score($state, $i)['total'],
                'cities' => count(array_filter($state['_secret']['cities'], fn ($city) => $city['owner'] === $i)),
            ];
        }

        $view = [
            'game' => $state['game'],
            'phase' => $state['phase'],
            'turn' => $state['turn'],
            'turns' => $state['turns'],
            'turn_seconds' => $state['turn_seconds'],
            'phase_seconds' => $state['turn_seconds'],
            'deadline' => $state['deadline'],
            'now_ms' => $this->ms(Carbon::now()),
            'size' => $state['size'],
            'end_reason' => $state['end_reason'],
            'final' => $state['final'],
            'players' => $players,
            'tiles' => $tiles,
            'cities' => $cities,
            'units' => $units,
            'log' => $this->logFor($state, $seat, $sees),
            'rules' => $this->rules(),
        ];

        if ($seat !== null) {
            $view['you'] = $this->yours($state, $seat);
        }

        return $view;
    }

    /** What only this house knows: its purse, skills, and where its units may go. */
    private function yours(array $state, int $seat): array
    {
        $player = $state['players'][$seat];
        $reach = [];
        $raids = [];
        $claims = [];
        if ($state['phase'] === 'playing' && !$player['ended']) {
            foreach ($state['_secret']['units'] as $id => $unit) {
                if ($unit['owner'] !== $seat) {
                    continue;
                }
                if (!$unit['moved'] && !$unit['acted']) {
                    $reach[$id] = $this->reach($state, $id);
                }
                if (!$unit['acted']) {
                    foreach ($this->around($unit['x'], $unit['y']) as [$x, $y]) {
                        $other = $this->unitAt($state, $x, $y);
                        if ($other && $state['_secret']['units'][$other]['owner'] !== $seat) {
                            $raids[$id][] = ['x' => $x, 'y' => $y, 'wins' => $this->attackPower($state, $id, $other) > $this->defencePower($state, $other)];
                        }
                    }
                    if ($this->canClaim($state, $seat, $id)) {
                        $claims[] = $id;
                    }
                }
            }
        }

        $techCosts = [];
        foreach (array_keys(self::TECHS) as $tech) {
            $techCosts[$tech] = $this->techCost($state, $seat, $tech);
        }

        return [
            'seat' => $seat,
            'house' => $player['house'],
            'coins' => $player['coins'],
            'income' => $this->income($state, $seat),
            'techs' => $player['techs'],
            'tech_costs' => $techCosts,
            'units' => $this->unitCount($state, $seat),
            'unit_cap' => $this->unitCap($state, $seat),
            'ended' => $player['ended'],
            'out' => $player['out'],
            'reach' => (object) $reach,
            'raids' => (object) $raids,
            'claims' => $claims,
            'score' => $state['phase'] === 'finished' ? $state['final'][$seat] : $this->score($state, $seat),
        ];
    }

    private function rules(): array
    {
        return [
            'units' => self::UNITS,
            'techs' => self::TECHS,
            'resources' => self::RESOURCES,
            'buildings' => self::BUILDINGS,
            'points' => self::POINTS,
        ];
    }

    /** Raids, captures and the like that this house was part of or could see. */
    private function logFor(array $state, ?int $seat, ?array $sees): array
    {
        $out = [];
        foreach ($state['_secret']['log'] as $entry) {
            $involved = $seat === null || $sees === null || $entry['seat'] === $seat || $entry['target'] === $seat
                || $entry['x'] === null || isset($sees[$this->idx($entry['x'], $entry['y'])])
                || in_array($entry['kind'], ['great', 'left'], true);
            if ($involved) {
                $out[] = $entry;
            }
        }

        return array_slice($out, -12);
    }

    // ---------------------------------------------------------- computer

    /** A computer house plays its whole turn at once: grow, learn, train, move, build. */
    private function botTurn(array $state, int $seat): array
    {
        $try = function (callable $move) use (&$state) {
            try {
                $state = $move($state);

                return true;
            } catch (GameRuleException) {
                return false;
            }
        };

        // Gather everything worth gathering in its lands.
        foreach ($state['_secret']['territory'] as $i => $cityId) {
            $tile = $state['_secret']['tiles'][$i];
            if ($state['_secret']['cities'][$cityId]['owner'] === $seat && $tile['r'] && !$tile['h']) {
                $try(fn ($s) => $this->harvest($s, $seat, $i % self::SIZE, intdiv($i, self::SIZE)));
            }
        }

        // Enough units to explore and claim, then learning.
        $wanted = min($this->unitCap($state, $seat), 1 + count($this->citiesOf($state, $seat)));
        foreach ($this->citiesOf($state, $seat) as $cityId) {
            if ($this->unitCount($state, $seat) >= $wanted) {
                break;
            }
            foreach (['shield', 'rider', 'guard'] as $kind) {
                if ($try(fn ($s) => $this->train($s, $seat, $cityId, $kind))) {
                    break;
                }
            }
        }
        foreach (self::BOT_TECHS as $tech) {
            if (!$this->knows($state, $seat, $tech) && $try(fn ($s) => $this->research($s, $seat, $tech))) {
                break;
            }
        }

        // Each unit: take what it stands on, raid a weaker neighbour, or head for the nearest prize.
        $targeted = [];
        foreach (array_keys($state['_secret']['units']) as $unitId) {
            $unit = $state['_secret']['units'][$unitId] ?? null;
            if (!$unit || $unit['owner'] !== $seat || $unit['acted']) {
                continue;
            }
            if ($this->canClaim($state, $seat, $unitId)) {
                $try(fn ($s) => $this->claim($s, $seat, $unitId));
                continue;
            }
            foreach ($this->around($unit['x'], $unit['y']) as [$x, $y]) {
                $other = $this->unitAt($state, $x, $y);
                if ($other && $state['_secret']['units'][$other]['owner'] !== $seat
                    && $this->attackPower($state, $unitId, $other) > $this->defencePower($state, $other)) {
                    $try(fn ($s) => $this->raid($s, $seat, $unitId, $x, $y));
                    continue 2;
                }
            }

            $goal = $this->botGoal($state, $seat, $unitId, $targeted);
            if ($goal === null) {
                continue;
            }
            $targeted[] = $goal;
            // Someone else's city is held where it stands; anything else, walk on.
            $here = [$unit['x'], $unit['y']];
            if ($here === $goal) {
                continue;
            }
            $best = null;
            foreach ($this->reach($state, $unitId) as $spot) {
                $d = $this->distance($spot, $goal);
                if ($best === null || $d < $best[1]) {
                    $best = [$spot, $d];
                }
            }
            if ($best && $best[1] < $this->distance($here, $goal)) {
                $try(fn ($s) => $this->move($s, $seat, $unitId, $best[0][0], $best[0][1]));
                if ($this->canClaim($state, $seat, $unitId)) {
                    $try(fn ($s) => $this->claim($s, $seat, $unitId));
                }
            }
        }

        // Spare coins go into the town.
        foreach ($this->citiesOf($state, $seat) as $cityId) {
            foreach (['great', 'stela', 'market'] as $kind) {
                $try(fn ($s) => $this->build($s, $seat, $cityId, $kind));
            }
        }

        return $state;
    }

    /** The nearest city this unit could take, that no other unit of the house is after. */
    private function botGoal(array $state, int $seat, int $unitId, array $taken): ?array
    {
        $unit = $state['_secret']['units'][$unitId];
        $best = null;
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['owner'] === $seat || $city['capital'] || in_array([$city['x'], $city['y']], $taken, true)) {
                continue;
            }
            $d = $this->distance([$unit['x'], $unit['y']], [$city['x'], $city['y']]) + ($city['owner'] !== null ? 2 : 0);
            if ($best === null || $d < $best[1]) {
                $best = [[$city['x'], $city['y']], $d];
            }
        }

        return $best === null ? [4, 4] : $best[0];
    }

    // ------------------------------------------------------------- rules

    /** Squares this unit can reach this turn: a forest stops it; mountains need Highland Paths. */
    private function reach(array $state, int $unitId): array
    {
        $unit = $state['_secret']['units'][$unitId];
        $steps = self::UNITS[$unit['kind']]['move'];
        $start = $this->idx($unit['x'], $unit['y']);
        $best = [$start => $steps];
        $queue = [[$unit['x'], $unit['y'], $steps]];
        $out = [];

        while ($queue) {
            [$x, $y, $left] = array_shift($queue);
            if ($left <= 0) {
                continue;
            }
            foreach ($this->around($x, $y) as [$nx, $ny]) {
                $i = $this->idx($nx, $ny);
                if (!$this->passable($state, $unit['owner'], $nx, $ny) || $this->unitAt($state, $nx, $ny)) {
                    continue;
                }
                $after = $state['_secret']['tiles'][$i]['t'] === 'forest' ? 0 : $left - 1;
                if (($best[$i] ?? -1) >= $after) {
                    continue;
                }
                $best[$i] = $after;
                $out[$i] = [$nx, $ny];
                $queue[] = [$nx, $ny, $after];
            }
        }

        ksort($out);

        return array_values($out);
    }

    private function canClaim(array $state, int $seat, int $unitId): bool
    {
        $unit = $state['_secret']['units'][$unitId];
        if ($unit['acted']) {
            return false;
        }
        $cityId = $this->cityAt($state, $unit['x'], $unit['y']);
        if (!$cityId) {
            return false;
        }
        $city = $state['_secret']['cities'][$cityId];

        return $city['owner'] !== $seat && !$city['capital'] && ($city['owner'] === null || !$unit['moved']);
    }

    /** A raider's strength, plus one for each other unit of its house beside the target (up to two). */
    private function attackPower(array $state, int $unitId, int $targetId): int
    {
        $unit = $state['_secret']['units'][$unitId];
        $target = $state['_secret']['units'][$targetId];
        $help = 0;
        foreach ($this->around($target['x'], $target['y']) as [$x, $y]) {
            $other = $this->unitAt($state, $x, $y);
            if ($other && $other !== $unitId && $state['_secret']['units'][$other]['owner'] === $unit['owner']) {
                $help++;
            }
        }

        return self::UNITS[$unit['kind']]['strength'] + min(2, $help);
    }

    /** A defender's strength, plus one in its own city and one in forest or on a mountain. */
    private function defencePower(array $state, int $unitId): int
    {
        $unit = $state['_secret']['units'][$unitId];
        $power = self::UNITS[$unit['kind']]['strength'];
        $cityId = $this->cityAt($state, $unit['x'], $unit['y']);
        if ($cityId && $state['_secret']['cities'][$cityId]['owner'] === $unit['owner']) {
            $power++;
        }
        if (in_array($state['_secret']['tiles'][$this->idx($unit['x'], $unit['y'])]['t'], ['forest', 'mountain'], true)) {
            $power++;
        }

        return $power;
    }

    /** Back to the capital, or the nearest open square to it. */
    private function sendHome(array $state, int $unitId): array
    {
        $unit = $state['_secret']['units'][$unitId];
        [$cx, $cy] = self::CORNERS[$unit['owner']];
        for ($r = 0; $r <= 2; $r++) {
            for ($y = $cy - $r; $y <= $cy + $r; $y++) {
                for ($x = $cx - $r; $x <= $cx + $r; $x++) {
                    if (max(abs($x - $cx), abs($y - $cy)) === $r && $this->inside($x, $y) && $this->canStand($state, $unit['owner'], $x, $y)) {
                        $state['_secret']['units'][$unitId]['x'] = $x;
                        $state['_secret']['units'][$unitId]['y'] = $y;
                        $state['_secret']['units'][$unitId]['acted'] = true;
                        $state['_secret']['units'][$unitId]['moved'] = true;

                        return [$state, 'home'];
                    }
                }
            }
        }

        // Nowhere to go: the unit scatters (the only way to lose one).
        unset($state['_secret']['units'][$unitId]);

        return [$state, 'scattered'];
    }

    private function canStand(array $state, int $seat, int $x, int $y): bool
    {
        return $this->passable($state, $seat, $x, $y) && !$this->unitAt($state, $x, $y);
    }

    private function passable(array $state, int $seat, int $x, int $y): bool
    {
        $t = $state['_secret']['tiles'][$this->idx($x, $y)]['t'];

        return match ($t) {
            'field', 'forest', 'salt' => true,
            'mountain' => $this->knows($state, $seat, 'climbing'),
            default => false,
        };
    }

    private function grow(array $state, int $cityId, int $pop): array
    {
        $city = &$state['_secret']['cities'][$cityId];
        $city['pop'] += $pop;
        while ($city['level'] < self::MAX_LEVEL && $city['pop'] >= $city['level'] + 1) {
            $city['pop'] -= $city['level'] + 1;
            $city['level']++;
            $grew = $city['level'];
        }
        if ($city['level'] >= self::MAX_LEVEL) {
            $city['pop'] = 0;
        }
        $copy = $city;
        unset($city);

        return isset($grew)
            ? $this->log($state, ['kind' => 'level', 'seat' => $copy['owner'], 'target' => null, 'x' => $copy['x'], 'y' => $copy['y'], 'city' => $copy['name'], 'level' => $grew])
            : $state;
    }

    private function income(array $state, int $seat): int
    {
        $coins = 0;
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['owner'] === $seat) {
                $coins += $city['level'] + ($city['capital'] && $city['home'] === $seat ? 1 : 0) + ($city['market'] ? 1 : 0);
            }
        }

        return $coins;
    }

    private function unitCap(array $state, int $seat): int
    {
        $cap = 0;
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['owner'] === $seat) {
                $cap += $city['level'] + 1;
            }
        }

        return $cap;
    }

    private function unitCount(array $state, int $seat): int
    {
        return count(array_filter($state['_secret']['units'], fn ($unit) => $unit['owner'] === $seat));
    }

    private function techCost(array $state, int $seat, string $tech): int
    {
        return self::TIER_COST[self::TECHS[$tech]['tier']] + max(0, count($this->citiesOf($state, $seat)) - 1);
    }

    /** @return array{total:int, levels:int, land:int, techs:int, buildings:int, explored:int} */
    public function score(array $state, int $seat): array
    {
        $levels = 0;
        $buildings = 0;
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['owner'] !== $seat) {
                continue;
            }
            $levels += $city['level'] * self::POINTS['level'];
            foreach (self::BUILDINGS as $kind => $spec) {
                $buildings += $city[$kind] ? $spec['points'] : 0;
            }
        }
        $land = 0;
        foreach ($state['_secret']['territory'] as $cityId) {
            $land += $state['_secret']['cities'][$cityId]['owner'] === $seat ? self::POINTS['land'] : 0;
        }
        $techs = count($state['players'][$seat]['techs']) * self::POINTS['tech']
            + ($this->knows($state, $seat, 'geez') ? self::POINTS['geez'] : 0);
        $explored = intdiv(substr_count($state['_secret']['explored'][$seat], '1'), self::POINTS['explored_per']);

        return [
            'total' => $levels + $land + $techs + $buildings + $explored,
            'levels' => $levels,
            'land' => $land,
            'techs' => $techs,
            'buildings' => $buildings,
            'explored' => $explored,
        ];
    }

    // -------------------------------------------------------------- sight

    /** @return array<int, true> squares this house can see now */
    private function visible(array $state, int $seat): array
    {
        $sees = [];
        $look = function (int $cx, int $cy, int $r) use (&$sees) {
            for ($y = $cy - $r; $y <= $cy + $r; $y++) {
                for ($x = $cx - $r; $x <= $cx + $r; $x++) {
                    if ($this->inside($x, $y)) {
                        $sees[$this->idx($x, $y)] = true;
                    }
                }
            }
        };
        foreach ($state['_secret']['units'] as $unit) {
            if ($unit['owner'] === $seat) {
                $look($unit['x'], $unit['y'], 1);
            }
        }
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['owner'] === $seat) {
                $look($city['x'], $city['y'], 2);
            }
        }

        return $sees;
    }

    private function reveal(array $state): array
    {
        foreach ($state['players'] as $seat => $player) {
            $map = $state['_secret']['explored'][$seat];
            foreach (array_keys($this->visible($state, $seat)) as $i) {
                $map[$i] = '1';
            }
            $state['_secret']['explored'][$seat] = $map;
        }

        return $state;
    }

    // ------------------------------------------------------------ helpers

    private function newCity(array &$state, int $x, int $y, string $name, int $level, bool $capital): int
    {
        $id = $state['_secret']['next_id']++;
        $state['_secret']['cities'][$id] = [
            'id' => $id, 'name' => $name, 'x' => $x, 'y' => $y,
            'owner' => null, 'home' => null, 'level' => $level, 'pop' => 0, 'capital' => $capital,
            'market' => false, 'stela' => false, 'great' => false,
        ];

        return $id;
    }

    /** A house takes a city: it is theirs, with the open land around it. */
    private function takeCity(array &$state, int $cityId, int $seat): array
    {
        $city = &$state['_secret']['cities'][$cityId];
        $city['owner'] = $seat;
        $city['home'] ??= $city['capital'] ? $seat : null;
        foreach (array_merge([[$city['x'], $city['y']]], $this->around($city['x'], $city['y'])) as [$x, $y]) {
            $state['_secret']['territory'][$this->idx($x, $y)] ??= $cityId;
        }
        unset($city);

        return $state;
    }

    private function newUnit(array &$state, int $seat, string $kind, int $x, int $y, bool $fresh = false): int
    {
        $id = $state['_secret']['next_id']++;
        // A unit trained this turn waits until the next to move.
        $state['_secret']['units'][$id] = ['id' => $id, 'owner' => $seat, 'kind' => $kind, 'x' => $x, 'y' => $y, 'moved' => $fresh, 'acted' => $fresh];

        return $id;
    }

    private function pay(array $state, int $seat, int $cost): array
    {
        if ($state['players'][$seat]['coins'] < $cost) {
            throw new GameRuleException("You need {$cost} coins for that.");
        }
        $state['players'][$seat]['coins'] -= $cost;

        return $state;
    }

    private function log(array $state, array $entry): array
    {
        $state['_secret']['log'][] = $entry + ['turn' => $state['turn'], 'id' => $state['_secret']['next_id']++];
        $state['_secret']['log'] = array_slice($state['_secret']['log'], -40);

        return $state;
    }

    private function ownUnit(array $state, int $seat, int $unitId): array
    {
        $unit = $state['_secret']['units'][$unitId] ?? null;
        if (!$unit || $unit['owner'] !== $seat) {
            throw new GameRuleException('That is not your unit.');
        }

        return $unit;
    }

    private function unitAt(array $state, int $x, int $y): ?int
    {
        foreach ($state['_secret']['units'] as $id => $unit) {
            if ($unit['x'] === $x && $unit['y'] === $y) {
                return (int) $id;
            }
        }

        return null;
    }

    private function cityAt(array $state, int $x, int $y): ?int
    {
        foreach ($state['_secret']['cities'] as $id => $city) {
            if ($city['x'] === $x && $city['y'] === $y) {
                return (int) $id;
            }
        }

        return null;
    }

    /** @return int[] */
    private function citiesOf(array $state, int $seat): array
    {
        return array_keys(array_filter($state['_secret']['cities'], fn ($city) => $city['owner'] === $seat));
    }

    private function knows(array $state, int $seat, string $tech): bool
    {
        return in_array($tech, $state['players'][$seat]['techs'], true);
    }

    private function techName(string $tech): string
    {
        return [
            'coffee' => 'Coffee', 'horses' => 'Horses', 'climbing' => 'Highland Paths', 'tankwa' => 'Tankwa Boats',
            'trade' => 'Salt Caravans', 'mining' => 'Mining', 'stone' => 'Stonework', 'geez' => "Ge'ez Script", 'iron' => 'Ironwork',
        ][$tech] ?? $tech;
    }

    private function seatOf(array $state, int $userId): ?int
    {
        foreach ($state['players'] as $seat => $player) {
            if ($player['user_id'] === $userId) {
                return $seat;
            }
        }

        return null;
    }

    /** The eight neighbours that are on the map. */
    private function around(int $x, int $y): array
    {
        $out = [];
        for ($dy = -1; $dy <= 1; $dy++) {
            for ($dx = -1; $dx <= 1; $dx++) {
                if (($dx || $dy) && $this->inside($x + $dx, $y + $dy)) {
                    $out[] = [$x + $dx, $y + $dy];
                }
            }
        }

        return $out;
    }

    private function distance(array $a, array $b): int
    {
        return max(abs($a[0] - $b[0]), abs($a[1] - $b[1]));
    }

    private function inside(int $x, int $y): bool
    {
        return $x >= 0 && $y >= 0 && $x < self::SIZE && $y < self::SIZE;
    }

    private function idx(int $x, int $y): int
    {
        return $y * self::SIZE + $x;
    }

    private function deadlineMs(array $state): int
    {
        return $state['deadline'] ? $this->ms(Carbon::parse($state['deadline'])) : PHP_INT_MAX;
    }

    private function ms(CarbonInterface $time): int
    {
        return (int) $time->getTimestampMs();
    }

    private function iso(int $ms): string
    {
        return Carbon::createFromTimestampMs($ms)->toISOString();
    }
}
