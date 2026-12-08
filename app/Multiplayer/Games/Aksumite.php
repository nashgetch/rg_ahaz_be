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
 * Aksumite: the chronicle of the crown.
 *
 * Aksum's king has died with no heir. Four highland houses take turns over
 * thirty rounds and three ages (the Obelisks, the Rock, the Castles) to grow
 * the most renowned house, and be crowned.
 *
 * Cities feed their citizens from the farms, fisheries and terraces villagers
 * build; fed cities grow and push their borders out; hungry, crowded or
 * conquered cities grow restless, and at the limit rebels rise against them.
 * Soldiers fight with health: damage and the counter-blow depend on strength,
 * defence and how hurt each side already is. Any city can fall, a capital too,
 * and a house with no city left is out. Monuments of Ethiopian history rise
 * from coins and villagers' labour, one of each per game. Every few turns a
 * chronicle event asks the house to choose.
 *
 * Computer houses fill the empty seats and take over for anyone who leaves.
 * Each house sees only around its units and cities.
 */
final class Aksumite implements MultiplayerGame
{
    public const VERSION = 2;
    public const SIZE = 11;
    public const TABLE = 4;
    public const ROUNDS = 30;
    public const TURN_SECONDS = 45;
    public const START_COINS = 5;
    public const MAX_SIZE = 10;
    public const REBELS = 4;
    /** Rounds on which an age begins. */
    public const AGES = [1 => 1, 2 => 11, 3 => 21];

    public const HOUSES = ['bunna', 'amole', 'tana', 'dega'];
    /** What each house knows from the start: its landscape's own craft. */
    public const HOUSE_TECH = ['bunna' => 'coffee', 'amole' => 'horses', 'tana' => 'tankwa', 'dega' => 'terracing'];
    public const CORNERS = [[2, 2], [8, 2], [8, 8], [2, 8]];
    public const CENTRE = [5, 5];

    public const UNITS = [
        'villager' => ['hp' => 6, 'attack' => 0, 'defence' => 1, 'move' => 1, 'range' => 1, 'cost' => 2, 'tech' => null],
        'spear' => ['hp' => 10, 'attack' => 2, 'defence' => 2, 'move' => 1, 'range' => 1, 'cost' => 2, 'tech' => null],
        'archer' => ['hp' => 10, 'attack' => 2, 'defence' => 1, 'move' => 1, 'range' => 2, 'cost' => 3, 'tech' => 'archery'],
        'rider' => ['hp' => 10, 'attack' => 2, 'defence' => 1, 'move' => 2, 'range' => 1, 'cost' => 3, 'tech' => 'horses'],
        'shield' => ['hp' => 15, 'attack' => 1, 'defence' => 3, 'move' => 1, 'range' => 1, 'cost' => 4, 'tech' => 'shields'],
        'elephant' => ['hp' => 20, 'attack' => 4, 'defence' => 3, 'move' => 1, 'range' => 1, 'cost' => 10, 'tech' => 'elephants'],
        'rebel' => ['hp' => 10, 'attack' => 2, 'defence' => 1, 'move' => 1, 'range' => 1, 'cost' => 0, 'tech' => 'never'],
    ];

    /** Five branches: each root opens two paths, each path one more step. */
    public const TECHS = [
        'plough' => ['tier' => 1, 'needs' => null],
        'tankwa' => ['tier' => 2, 'needs' => 'plough'],
        'granaries' => ['tier' => 3, 'needs' => 'tankwa'],
        'terracing' => ['tier' => 2, 'needs' => 'plough'],
        'feasts' => ['tier' => 3, 'needs' => 'terracing'],
        'coffee' => ['tier' => 1, 'needs' => null],
        'salt' => ['tier' => 2, 'needs' => 'coffee'],
        'redsea' => ['tier' => 3, 'needs' => 'salt'],
        'coinage' => ['tier' => 2, 'needs' => 'coffee'],
        'court' => ['tier' => 3, 'needs' => 'coinage'],
        'horses' => ['tier' => 1, 'needs' => null],
        'paths' => ['tier' => 2, 'needs' => 'horses'],
        'exploration' => ['tier' => 3, 'needs' => 'paths'],
        'cattle' => ['tier' => 2, 'needs' => 'horses'],
        'elephants' => ['tier' => 3, 'needs' => 'cattle'],
        'stonework' => ['tier' => 1, 'needs' => null],
        'obelisks' => ['tier' => 2, 'needs' => 'stonework'],
        'rockhewing' => ['tier' => 3, 'needs' => 'obelisks'],
        'masonry' => ['tier' => 2, 'needs' => 'stonework'],
        'fortress' => ['tier' => 3, 'needs' => 'masonry'],
        'archery' => ['tier' => 1, 'needs' => null],
        'shields' => ['tier' => 2, 'needs' => 'archery'],
        'ironwork' => ['tier' => 3, 'needs' => 'shields'],
        'geez' => ['tier' => 2, 'needs' => 'archery'],
        'chronicles' => ['tier' => 3, 'needs' => 'geez'],
    ];

    /** What villagers build on the land, on which resource, and what it yields each turn. */
    public const IMPROVEMENTS = [
        'farm' => ['on' => 'teff', 'tech' => 'plough', 'cost' => 2, 'food' => 2, 'coins' => 0],
        'pasture' => ['on' => 'cattle', 'tech' => 'cattle', 'cost' => 3, 'food' => 1, 'coins' => 1],
        'plantation' => ['on' => 'coffee', 'tech' => 'coffee', 'cost' => 2, 'food' => 0, 'coins' => 2],
        'fishery' => ['on' => 'fish', 'tech' => 'tankwa', 'cost' => 2, 'food' => 2, 'coins' => 0],
        'saltworks' => ['on' => 'salt', 'tech' => 'salt', 'cost' => 3, 'food' => 0, 'coins' => 2],
        'mine' => ['on' => 'gold', 'tech' => 'masonry', 'cost' => 4, 'food' => 0, 'coins' => 3],
        'terrace' => ['on' => 'slope', 'tech' => 'terracing', 'cost' => 3, 'food' => 2, 'coins' => 0],
    ];

    public const BUILDINGS = [
        'stela' => ['tech' => 'stonework', 'cost' => 4, 'renown' => 5],
        'market' => ['tech' => 'salt', 'cost' => 5, 'renown' => 1],
        'walls' => ['tech' => 'masonry', 'cost' => 5, 'renown' => 1],
        'granary' => ['tech' => 'granaries', 'cost' => 4, 'renown' => 1],
        'scriptorium' => ['tech' => 'geez', 'cost' => 5, 'renown' => 3],
    ];

    /** Monuments of Ethiopian history: one of each per game, raised with coins and labour. */
    public const WONDERS = [
        'obelisks' => ['tech' => 'obelisks', 'age' => 1, 'cost' => 8, 'labour' => 4, 'renown' => 25],
        'adulis' => ['tech' => 'redsea', 'age' => 1, 'cost' => 8, 'labour' => 4, 'renown' => 15],
        'lalibela' => ['tech' => 'rockhewing', 'age' => 2, 'cost' => 10, 'labour' => 6, 'renown' => 35],
        'fasil' => ['tech' => 'court', 'age' => 3, 'cost' => 10, 'labour' => 6, 'renown' => 30],
        'harar' => ['tech' => 'fortress', 'age' => 3, 'cost' => 10, 'labour' => 5, 'renown' => 25],
    ];

    /** The Sof Omar caves: whoever holds the sanctuary gains renown every turn. */
    public const SANCTUARY_RENOWN = 3;
    /** Computer houses leave other houses' towns alone until this round. */
    public const PEACE_ROUNDS = 8;
    public const SANCTUARY_FIRST = 10;

    /** Chronicle events, by the age they belong to (0: any). */
    public const EVENTS = [
        'traders' => 1, 'envoy' => 1, 'drought' => 0, 'locusts' => 0, 'festival' => 0, 'scholars' => 0,
        'rains' => 0, 'masons' => 2, 'travellers' => 2, 'bandits' => 2, 'caravan' => 3, 'quarrel' => 3,
    ];

    private const CAPITAL_NAMES = ['Yeha', 'Adulis', 'Matara', 'Qohaito'];
    private const TOWN_NAMES = ['Dungur', 'Gobedra', 'Hawulti', 'Wuqro', 'Kaskase', 'Haltet', 'Beta Samati', 'Ona Nagast', 'Debre Damo', 'Mai Adrasha', 'Seglamen', 'Addi Kawe', 'Hinzat', 'Melazo', 'Abba Pantelewon', 'Shire'];
    private const NEW_TOWNS = ['Adwa', 'Enda Mariam', 'Lasta', 'Tembien', 'Agame', 'Simien', 'Wag', 'Seraye', 'Hamasien', 'Akele Guzai', 'Raya', 'Ataye'];
    private const BOT_NAMES = ['Ezana', 'Kaleb', 'Saba', 'Gebre', 'Wazeba', 'Selam'];
    private const BOT_TECHS = ['plough', 'stonework', 'archery', 'coffee', 'horses', 'obelisks', 'shields', 'masonry', 'salt', 'terracing', 'tankwa', 'geez', 'coinage', 'cattle', 'paths', 'rockhewing', 'feasts', 'granaries', 'redsea', 'court', 'fortress', 'exploration', 'elephants', 'ironwork', 'chronicles'];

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

    // ============================================================== start

    public function start(array $players, CarbonInterface $now, array $options = []): array
    {
        $humans = array_values(array_map(fn ($player) => ['user_id' => (int) $player['user_id'], 'username' => $player['username'], 'bot' => false], $players));

        // People sit opposite each other first; computer houses take the other corners.
        $seats = array_fill(0, self::TABLE, null);
        foreach ($humans as $i => $human) {
            $seats[[0, 2, 1, 3][$i]] = $human;
        }
        $taken = array_column($humans, 'username');
        $names = array_values(array_filter(self::BOT_NAMES, fn ($name) => !in_array($name, $taken, true)));
        $b = 0;
        foreach ($seats as $seat => $player) {
            if ($player === null) {
                $seats[$seat] = ['user_id' => -($b + 1), 'username' => $names[$b] ?? 'House ' . ($seat + 1), 'bot' => true];
                $b++;
            }
        }

        $seed = (int) ($options['seed'] ?? random_int(1, PHP_INT_MAX >> 1));
        [$tiles, $towns] = $this->makeMap($seed);

        $state = [
            'game' => self::slug(),
            'v' => self::VERSION,
            'phase' => 'playing',
            'round' => 0,
            'rounds' => self::ROUNDS,
            'age' => 1,
            'current' => -1,
            'turn_seconds' => self::TURN_SECONDS,
            'size' => self::SIZE,
            'deadline' => null,
            'end_reason' => null,
            'winner_seat' => null,
            'final' => null,
            'keepers' => [],
            'wonders' => array_fill_keys(array_keys(self::WONDERS), null),
            'sanctuary' => null,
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
                'events_seen' => [],
            ],
        ];

        foreach ($seats as $seat => $player) {
            $house = self::HOUSES[$seat];
            $state['players'][] = $player + [
                'seat' => $seat,
                'house' => $house,
                'human' => !$player['bot'],
                'out' => false,
                'defeated' => false,
                'coins' => self::START_COINS,
                'techs' => [self::HOUSE_TECH[$house]],
                'renown' => 0,
                'event' => null,
                'trade' => 0,
            ];
            $state['_secret']['explored'][$seat] = str_repeat('0', self::SIZE * self::SIZE);
        }

        foreach (self::CORNERS as $seat => [$x, $y]) {
            $id = $this->newCity($state, $x, $y, self::CAPITAL_NAMES[$seat], 2, true);
            $state = $this->takeCity($state, $id, $seat, quiet: true);
            $this->newUnit($state, $seat, 'spear', $x, $y);
            [$vx, $vy] = $this->freeNear($state, $x, $y, $seat) ?? [$x, $y];
            $this->newUnit($state, $seat, 'villager', $vx, $vy);
        }
        foreach ($towns as $i => [$x, $y]) {
            $this->newCity($state, $x, $y, self::TOWN_NAMES[$i % count(self::TOWN_NAMES)], 1, false);
        }

        $state = $this->log($state, ['kind' => 'age', 'age' => 1, 'seat' => null, 'target' => null, 'x' => null, 'y' => null]);

        return $this->reveal($this->nextTurn($state, $this->ms($now)));
    }

    /**
     * One quarter of the map (a pinwheel quarter, so the four fit round the
     * caves in the middle), turned four times. Rolled again until every town
     * and the caves can be walked to and towns are not crowded together.
     */
    private function makeMap(int $seed): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $n = self::SIZE - 1;

        for ($attempt = 0; $attempt < 200; $attempt++) {
            $quarter = [];
            $ring = [];
            for ($y = 1; $y <= 3; $y++) {
                for ($x = 1; $x <= 3; $x++) {
                    if ([$x, $y] !== [2, 2]) {
                        $ring[] = [$x, $y];
                    }
                }
            }
            foreach ($random->shuffleArray($ring) as $i => [$x, $y]) {
                $quarter["$x,$y"] = match ($i) {
                    0 => ['t' => 'field', 'r' => 'teff'],
                    1 => ['t' => 'forest', 'r' => 'coffee'],
                    2 => ['t' => 'field', 'r' => 'cattle'],
                    3 => ['t' => 'field', 'r' => 'teff'],
                    4 => ['t' => 'forest', 'r' => null],
                    default => ['t' => 'field', 'r' => null],
                };
            }
            $quarter['2,2'] = ['t' => 'field', 'r' => null];

            $rest = [];
            for ($y = 0; $y <= 5; $y++) {
                for ($x = 0; $x <= 4; $x++) {
                    if (!isset($quarter["$x,$y"])) {
                        $rest[] = [$x, $y];
                    }
                }
            }
            $towns = [];
            foreach ($random->shuffleArray($rest) as $i => [$x, $y]) {
                $quarter["$x,$y"] = match (true) {
                    $i === 0 => ['t' => 'water', 'r' => 'fish'],
                    $i === 1 => ['t' => 'water', 'r' => null],
                    $i === 2 => ['t' => 'salt', 'r' => 'salt'],
                    $i === 3 => ['t' => 'mountain', 'r' => 'gold'],
                    $i === 4 => ['t' => 'mountain', 'r' => null],
                    $i <= 7 => ['t' => 'field', 'r' => null, 'town' => true],
                    default => $this->rollTile($random),
                };
                if (!empty($quarter["$x,$y"]['town'])) {
                    $towns[] = [$x, $y];
                }
            }

            $tiles = array_fill(0, self::SIZE * self::SIZE, null);
            foreach ($quarter as $key => $tile) {
                [$x, $y] = array_map('intval', explode(',', $key));
                for ($r = 0; $r < 4; $r++) {
                    $tiles[$this->idx($x, $y)] = ['t' => $tile['t'], 'r' => $tile['r'], 'i' => null];
                    [$x, $y] = [$n - $y, $x];
                }
            }
            $tiles[$this->idx(...self::CENTRE)] = ['t' => 'cave', 'r' => null, 'i' => null];

            $allTowns = [];
            foreach ($towns as [$x, $y]) {
                for ($r = 0; $r < 4; $r++) {
                    $allTowns[] = [$x, $y];
                    [$x, $y] = [$n - $y, $x];
                }
            }

            // Every settlement two or more squares from every other.
            $places = array_merge($allTowns, self::CORNERS);
            $crowded = false;
            foreach ($places as $a => $p) {
                foreach ($places as $b => $q) {
                    if ($a < $b && $this->distance($p, $q) < 2) {
                        $crowded = true;
                    }
                }
            }
            if (!$crowded && $this->connected($tiles, self::CORNERS[0], array_merge($towns, [self::CENTRE]))) {
                // Name towns round the map so neighbours differ.
                usort($allTowns, fn ($a, $b) => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

                return [$tiles, $allTowns];
            }
        }

        throw new \RuntimeException('Could not make an Aksumite map.');
    }

    private function rollTile(Randomizer $random): array
    {
        $roll = $random->getInt(1, 100);

        return match (true) {
            $roll <= 22 => ['t' => 'field', 'r' => null],
            $roll <= 34 => ['t' => 'field', 'r' => 'teff'],
            $roll <= 42 => ['t' => 'field', 'r' => 'cattle'],
            $roll <= 58 => ['t' => 'forest', 'r' => null],
            $roll <= 68 => ['t' => 'forest', 'r' => 'coffee'],
            $roll <= 78 => ['t' => 'mountain', 'r' => null],
            $roll <= 84 => ['t' => 'mountain', 'r' => 'gold'],
            $roll <= 92 => ['t' => 'water', 'r' => 'fish'],
            default => ['t' => 'salt', 'r' => 'salt'],
        };
    }

    private function connected(array $tiles, array $from, array $targets): bool
    {
        $seen = [$this->idx(...$from) => true];
        $queue = [$from];
        while ($queue) {
            [$x, $y] = array_shift($queue);
            foreach ($this->around($x, $y) as [$nx, $ny]) {
                $i = $this->idx($nx, $ny);
                if (!isset($seen[$i]) && in_array($tiles[$i]['t'], ['field', 'forest', 'salt', 'cave'], true)) {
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

    // ============================================================== moves

    public function act(array $state, int $userId, string $action, array $payload, CarbonInterface $now): array
    {
        if (($state['v'] ?? 1) !== self::VERSION || $state['phase'] !== 'playing') {
            throw new GameRuleException('The game is over.');
        }
        $seat = $this->seatOf($state, $userId);
        if ($seat === null || $state['players'][$seat]['out'] || $state['players'][$seat]['defeated']) {
            throw new GameRuleException('You are not playing in this game.');
        }
        if ($state['current'] !== $seat) {
            throw new GameRuleException("It is not your turn.");
        }
        $t = $this->ms($now);
        if ($t >= $this->deadlineMs($state)) {
            throw new GameRuleException('Your turn ran out.');
        }

        $unit = (int) ($payload['unit'] ?? 0);
        $x = (int) ($payload['x'] ?? -1);
        $y = (int) ($payload['y'] ?? -1);
        $city = (int) ($payload['city'] ?? 0);

        $state = match ($action) {
            'move' => $this->move($state, $seat, $unit, $x, $y),
            'attack' => $this->attack($state, $seat, $unit, $x, $y),
            'capture' => $this->capture($state, $seat, $unit),
            'build' => $this->improve($state, $seat, $unit, $x, $y),
            'work' => $this->work($state, $seat, $unit),
            'settle' => $this->settle($state, $seat, $unit),
            'train' => $this->train($state, $seat, $city, (string) ($payload['kind'] ?? '')),
            'research' => $this->research($state, $seat, (string) ($payload['tech'] ?? '')),
            'construct' => $this->construct($state, $seat, $city, (string) ($payload['kind'] ?? '')),
            'wonder' => $this->beginWonder($state, $seat, $city, (string) ($payload['kind'] ?? '')),
            'feast' => $this->feast($state, $seat, $city),
            'choose' => $this->choose($state, $seat, (string) ($payload['option'] ?? '')),
            'end' => $this->nextTurn($this->closeTurn($state, $seat), $t),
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
     * A blow and its answer. Each side's force is its strength scaled by the
     * health it has left (the defender's also by the ground it holds); the
     * blow and the answer share 4.5 times the strength between them by force.
     * A melee attacker that kills steps into the square it cleared.
     */
    private function attack(array $state, int $seat, int $unitId, int $x, int $y): array
    {
        $unit = $this->ownUnit($state, $seat, $unitId);
        if ($unit['acted']) {
            throw new GameRuleException('That unit has already fought this turn.');
        }
        if (self::UNITS[$unit['kind']]['attack'] <= 0) {
            throw new GameRuleException('Villagers do not fight.');
        }
        $targetId = $this->unitAt($state, $x, $y);
        $target = $targetId ? $state['_secret']['units'][$targetId] : null;
        if (!$target || $target['owner'] === $seat) {
            throw new GameRuleException('There is nobody there to attack.');
        }
        $range = self::UNITS[$unit['kind']]['range'];
        if ($this->distance([$unit['x'], $unit['y']], [$x, $y]) > $range) {
            throw new GameRuleException('That is out of reach.');
        }

        return $this->fight($state, $unitId, $targetId);
    }

    private function fight(array $state, int $unitId, int $targetId): array
    {
        $unit = $state['_secret']['units'][$unitId];
        $target = $state['_secret']['units'][$targetId];
        [$damage, $answer] = $this->forecast($state, $unitId, $targetId);

        $state['_secret']['units'][$unitId]['moved'] = true;
        $state['_secret']['units'][$unitId]['acted'] = true;

        $killed = $target['hp'] - $damage <= 0;
        $died = false;
        if ($killed) {
            unset($state['_secret']['units'][$targetId]);
            if ($unit['owner'] !== self::REBELS) {
                $state['players'][$unit['owner']]['renown'] += 1;
            }
            // A melee attacker takes the square.
            $melee = self::UNITS[$unit['kind']]['range'] === 1;
            if ($melee && $this->canStand($state, $unit['owner'], $target['x'], $target['y'])) {
                $state['_secret']['units'][$unitId]['x'] = $target['x'];
                $state['_secret']['units'][$unitId]['y'] = $target['y'];
            }
        } else {
            $state['_secret']['units'][$targetId]['hp'] -= $damage;
            $answers = $this->distance([$unit['x'], $unit['y']], [$target['x'], $target['y']]) <= self::UNITS[$target['kind']]['range']
                && self::UNITS[$target['kind']]['attack'] > 0;
            if (!$answers) {
                $answer = 0;
            }
            if ($answer > 0) {
                $state['_secret']['units'][$unitId]['hp'] -= $answer;
                if ($state['_secret']['units'][$unitId]['hp'] <= 0) {
                    unset($state['_secret']['units'][$unitId]);
                    $died = true;
                    if ($target['owner'] !== self::REBELS) {
                        $state['players'][$target['owner']]['renown'] += 1;
                    }
                }
            }
        }

        return $this->log($state, [
            'kind' => 'attack', 'seat' => $unit['owner'], 'target' => $target['owner'],
            'x' => $target['x'], 'y' => $target['y'], 'fx' => $unit['x'], 'fy' => $unit['y'],
            'unit' => $unit['kind'], 'other' => $target['kind'],
            'damage' => $damage, 'answer' => $killed ? 0 : $answer, 'killed' => $killed, 'died' => $died,
        ]);
    }

    /** @return array{0:int, 1:int} the blow and the answer, before either lands */
    private function forecast(array $state, int $unitId, int $targetId): array
    {
        $unit = $state['_secret']['units'][$unitId];
        $target = $state['_secret']['units'][$targetId];
        $attack = $this->attackOf($state, $unit);
        $defence = self::UNITS[$target['kind']]['defence'];
        $attackForce = $attack * $unit['hp'] / $unit['max'];
        $defenceForce = $defence * $target['hp'] / $target['max'] * $this->ground($state, $target);
        $total = $attackForce + $defenceForce;
        if ($total <= 0) {
            return [0, 0];
        }

        return [
            (int) round($attackForce / $total * $attack * 4.5),
            (int) round($defenceForce / $total * $defence * 4.5),
        ];
    }

    private function attackOf(array $state, array $unit): float
    {
        $attack = (float) self::UNITS[$unit['kind']]['attack'];
        if ($unit['owner'] !== self::REBELS && in_array($unit['kind'], ['spear', 'shield'], true) && $this->knows($state, $unit['owner'], 'ironwork')) {
            $attack += 1;
        }

        return $attack;
    }

    /** How much the ground helps a defender: forest, mountain, own city, walls. */
    private function ground(array $state, array $unit): float
    {
        $cityId = $this->cityAt($state, $unit['x'], $unit['y']);
        if ($cityId && $state['_secret']['cities'][$cityId]['owner'] === $unit['owner']) {
            return $this->walled($state, $cityId) ? 2.5 : 1.5;
        }

        return in_array($this->tileAt($state, $unit['x'], $unit['y'])['t'], ['forest', 'mountain'], true) ? 1.5 : 1.0;
    }

    private function walled(array $state, int $cityId): bool
    {
        $city = $state['_secret']['cities'][$cityId];

        return $city['walls']
            || ($city['owner'] !== null && $state['wonders']['harar'] === $city['owner'])
            || ($city['capital'] && $city['owner'] !== null && $city['home'] === $city['owner'] && $state['wonders']['fasil'] === $city['owner']);
    }

    /** A soldier who began the turn in a town takes it, or the sanctuary of the caves. */
    private function capture(array $state, int $seat, int $unitId): array
    {
        $unit = $this->ownUnit($state, $seat, $unitId);
        if ($unit['kind'] === 'villager') {
            throw new GameRuleException('Only soldiers can take a town.');
        }
        if ($unit['moved'] || $unit['acted']) {
            throw new GameRuleException('A soldier must begin the turn there to take it.');
        }

        if ([$unit['x'], $unit['y']] === self::CENTRE) {
            if (!$this->knows($state, $seat, 'exploration')) {
                throw new GameRuleException('Learn Exploration to keep the sanctuary.');
            }
            if ($state['sanctuary'] === $seat) {
                throw new GameRuleException('The sanctuary is already yours.');
            }
            $first = $state['sanctuary'] === null && !in_array('sanctuary', $state['_secret']['events_seen'], true);
            $from = $state['sanctuary'];
            $state['sanctuary'] = $seat;
            $state['_secret']['events_seen'][] = 'sanctuary';
            if ($first) {
                $state['players'][$seat]['renown'] += self::SANCTUARY_FIRST;
            }
            $state['_secret']['units'][$unitId]['acted'] = true;
            $state['_secret']['units'][$unitId]['moved'] = true;

            return $this->log($state, ['kind' => 'sanctuary', 'seat' => $seat, 'target' => $from, 'x' => self::CENTRE[0], 'y' => self::CENTRE[1]]);
        }

        $cityId = $this->cityAt($state, $unit['x'], $unit['y']);
        $city = $cityId ? $state['_secret']['cities'][$cityId] : null;
        if (!$city || $city['owner'] === $seat) {
            throw new GameRuleException('There is nothing to take here.');
        }

        $from = $city['owner'];
        $state = $this->takeCity($state, $cityId, $seat);
        $state['_secret']['units'][$unitId]['acted'] = true;
        $state['_secret']['units'][$unitId]['moved'] = true;
        $state = $this->log($state, ['kind' => $from === null ? 'claim' : 'capture', 'seat' => $seat, 'target' => $from, 'x' => $city['x'], 'y' => $city['y'], 'city' => $city['name'], 'capital' => $city['capital'] && $city['home'] === $from]);

        return $from === null ? $state : $this->checkDefeat($state, $from);
    }

    /** A villager builds on its own square or a neighbouring one, in its house's land. */
    private function improve(array $state, int $seat, int $unitId, int $x, int $y): array
    {
        $unit = $this->ownUnit($state, $seat, $unitId);
        if ($unit['kind'] !== 'villager') {
            throw new GameRuleException('Only villagers build.');
        }
        if ($unit['acted']) {
            throw new GameRuleException('That villager has already worked this turn.');
        }
        if (!$this->inside($x, $y) || $this->distance([$unit['x'], $unit['y']], [$x, $y]) > 1) {
            throw new GameRuleException('Villagers build where they stand or right beside it.');
        }
        $kind = $this->improvementFor($state, $seat, $x, $y);
        if (!$kind) {
            throw new GameRuleException('There is nothing to build there.');
        }
        $spec = self::IMPROVEMENTS[$kind];
        if (!$this->knows($state, $seat, $spec['tech'])) {
            throw new GameRuleException('Learn ' . $spec['tech'] . ' first.');
        }
        $state = $this->pay($state, $seat, $spec['cost']);
        $state['_secret']['tiles'][$this->idx($x, $y)]['i'] = $kind;
        $state['_secret']['units'][$unitId]['acted'] = true;

        return $state;
    }

    /** What could be built on this square for this house, ignoring cost and skill. */
    private function improvementFor(array $state, int $seat, int $x, int $y): ?string
    {
        $i = $this->idx($x, $y);
        $tile = $state['_secret']['tiles'][$i];
        $cityId = $state['_secret']['territory'][$i] ?? null;
        if (!$cityId || $state['_secret']['cities'][$cityId]['owner'] !== $seat || $tile['i'] || $this->cityAt($state, $x, $y)) {
            return null;
        }
        $on = $tile['r'] ?? ($tile['t'] === 'mountain' ? 'slope' : null);
        foreach (self::IMPROVEMENTS as $kind => $spec) {
            if ($spec['on'] === $on) {
                return $kind;
            }
        }

        return null;
    }

    /** A villager labours on the monument rising in the city it stands in or beside. */
    private function work(array $state, int $seat, int $unitId): array
    {
        $unit = $this->ownUnit($state, $seat, $unitId);
        if ($unit['kind'] !== 'villager' || $unit['acted']) {
            throw new GameRuleException('That villager cannot work now.');
        }
        $cityId = $this->projectNear($state, $seat, $unit['x'], $unit['y']);
        if (!$cityId) {
            throw new GameRuleException('No monument is rising here.');
        }
        $state['_secret']['units'][$unitId]['acted'] = true;

        return $this->addLabour($state, $cityId, 1);
    }

    private function projectNear(array $state, int $seat, int $x, int $y): ?int
    {
        foreach ($state['_secret']['cities'] as $id => $city) {
            if ($city['owner'] === $seat && $city['project'] && $this->distance([$x, $y], [$city['x'], $city['y']]) <= 1) {
                return (int) $id;
            }
        }

        return null;
    }

    /** A villager founds a new town on open land away from other towns. */
    private function settle(array $state, int $seat, int $unitId): array
    {
        $unit = $this->ownUnit($state, $seat, $unitId);
        if ($unit['kind'] !== 'villager' || $unit['acted']) {
            throw new GameRuleException('Only a villager with work left can found a town.');
        }
        if (!$this->canSettle($state, $unit['x'], $unit['y'])) {
            throw new GameRuleException('A new town needs open land, three squares from any other.');
        }
        $state = $this->pay($state, $seat, 3);
        $founded = $state['_secret']['settled'] ?? 0;
        $state['_secret']['settled'] = $founded + 1;
        $id = $this->newCity($state, $unit['x'], $unit['y'], self::NEW_TOWNS[$founded % count(self::NEW_TOWNS)], 1, false);
        $state = $this->takeCity($state, $id, $seat, quiet: true);
        unset($state['_secret']['units'][$unitId]);

        return $this->log($state, ['kind' => 'settle', 'seat' => $seat, 'target' => null, 'x' => $unit['x'], 'y' => $unit['y'], 'city' => $state['_secret']['cities'][$id]['name']]);
    }

    private function canSettle(array $state, int $x, int $y): bool
    {
        $tile = $this->tileAt($state, $x, $y);
        if (!in_array($tile['t'], ['field', 'forest', 'salt'], true) || isset($state['_secret']['territory'][$this->idx($x, $y)])) {
            return false;
        }
        foreach ($state['_secret']['cities'] as $city) {
            if ($this->distance([$x, $y], [$city['x'], $city['y']]) < 3) {
                return false;
            }
        }

        return [$x, $y] !== self::CENTRE;
    }

    private function train(array $state, int $seat, int $cityId, string $kind): array
    {
        $city = $this->ownCity($state, $seat, $cityId);
        $spec = self::UNITS[$kind] ?? null;
        if (!$spec || $kind === 'rebel') {
            throw new GameRuleException('Unknown unit.');
        }
        if ($spec['tech'] && !$this->knows($state, $seat, $spec['tech'])) {
            throw new GameRuleException('Learn the skill first.');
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
            throw new GameRuleException('Learn the skill before it first.');
        }
        $state = $this->pay($state, $seat, $this->techCost($state, $seat, $tech));
        $state['players'][$seat]['techs'][] = $tech;

        return $state;
    }

    private function construct(array $state, int $seat, int $cityId, string $kind): array
    {
        $city = $this->ownCity($state, $seat, $cityId);
        $spec = self::BUILDINGS[$kind] ?? null;
        if (!$spec) {
            throw new GameRuleException('Unknown building.');
        }
        if (!$this->knows($state, $seat, $spec['tech'])) {
            throw new GameRuleException('Learn the skill first.');
        }
        if ($city[$kind]) {
            throw new GameRuleException('This city has one already.');
        }
        $state = $this->pay($state, $seat, $spec['cost']);
        $state['_secret']['cities'][$cityId][$kind] = true;

        return $state;
    }

    private function beginWonder(array $state, int $seat, int $cityId, string $kind): array
    {
        $city = $this->ownCity($state, $seat, $cityId);
        $spec = self::WONDERS[$kind] ?? null;
        if (!$spec) {
            throw new GameRuleException('Unknown monument.');
        }
        if (!$this->knows($state, $seat, $spec['tech'])) {
            throw new GameRuleException('Learn the skill first.');
        }
        if ($state['age'] < $spec['age']) {
            throw new GameRuleException('That monument belongs to a later age.');
        }
        if ($state['wonders'][$kind] !== null) {
            throw new GameRuleException('That monument already stands.');
        }
        if ($city['project']) {
            throw new GameRuleException('This city is already raising a monument.');
        }
        foreach ($state['_secret']['cities'] as $other) {
            if ($other['owner'] === $seat && ($other['project']['kind'] ?? null) === $kind) {
                throw new GameRuleException('You are raising that monument already.');
            }
        }
        $state = $this->pay($state, $seat, $spec['cost']);
        $state['_secret']['cities'][$cityId]['project'] = ['kind' => $kind, 'labour' => 0, 'need' => $spec['labour'], 'paid' => $spec['cost']];

        return $this->log($state, ['kind' => 'wonder_begun', 'seat' => $seat, 'target' => null, 'x' => $city['x'], 'y' => $city['y'], 'city' => $city['name'], 'wonder' => $kind]);
    }

    private function addLabour(array $state, int $cityId, int $amount): array
    {
        $city = &$state['_secret']['cities'][$cityId];
        if (!$city['project']) {
            unset($city);

            return $state;
        }
        $city['project']['labour'] += $amount;
        if ($city['project']['labour'] < $city['project']['need']) {
            unset($city);

            return $state;
        }

        $kind = $city['project']['kind'];
        $city['project'] = null;
        $city['wonders'][] = $kind;
        $seat = $city['owner'];
        $copy = $city;
        unset($city);

        $state['wonders'][$kind] = $seat;
        // Anyone else raising it loses the race; half their coins come back.
        foreach ($state['_secret']['cities'] as $id => $other) {
            if (($other['project']['kind'] ?? null) === $kind) {
                $state['players'][$other['owner']]['coins'] += intdiv($other['project']['paid'], 2);
                $state['_secret']['cities'][$id]['project'] = null;
            }
        }
        // A monument spreads the city's borders.
        $state = $this->grow($state, $cityId, 2);

        return $this->log($state, ['kind' => 'wonder', 'seat' => $seat, 'target' => null, 'x' => $copy['x'], 'y' => $copy['y'], 'city' => $copy['name'], 'wonder' => $kind]);
    }

    /** A feast calms a city, for coins. */
    private function feast(array $state, int $seat, int $cityId): array
    {
        $city = $this->ownCity($state, $seat, $cityId);
        if (!$this->knows($state, $seat, 'feasts')) {
            throw new GameRuleException('Learn Feast days first.');
        }
        if ($city['feasted']) {
            throw new GameRuleException('This city has feasted this turn.');
        }
        $state = $this->pay($state, $seat, 3);
        $state['_secret']['cities'][$cityId]['unrest'] = max(0, $city['unrest'] - 4);
        $state['_secret']['cities'][$cityId]['feasted'] = true;

        return $state;
    }

    // ============================================================= events

    private function choose(array $state, int $seat, string $option): array
    {
        $event = $state['players'][$seat]['event'];
        if (!$event) {
            throw new GameRuleException('There is nothing to decide.');
        }
        if (!in_array($option, ['a', 'b'], true)) {
            throw new GameRuleException('Choose one of the two.');
        }
        if ($option === 'a' && ($cost = $this->eventCost($event)) > $state['players'][$seat]['coins']) {
            throw new GameRuleException("You need {$cost} coins for that.");
        }

        return $this->resolveEvent($state, $seat, $event, $option);
    }

    private function eventCost(string $event): int
    {
        return ['traders' => 5, 'locusts' => 3, 'festival' => 4, 'scholars' => 3, 'masons' => 5, 'bandits' => 4, 'caravan' => 6, 'quarrel' => 6, 'envoy' => 3][$event] ?? 0;
    }

    private function resolveEvent(array $state, int $seat, string $event, string $option): array
    {
        $p = &$state['players'][$seat];
        $p['event'] = null;
        $cost = $option === 'a' ? $this->eventCost($event) : 0;
        $p['coins'] -= min($cost, $p['coins']);
        unset($p);
        $cities = $this->citiesOf($state, $seat);
        $capital = $this->capitalOf($state, $seat);

        $bump = function (array $state, ?int $cityId, int $by) {
            if ($cityId) {
                $state['_secret']['cities'][$cityId]['unrest'] = max(0, min(10, $state['_secret']['cities'][$cityId]['unrest'] + $by));
            }

            return $state;
        };

        switch ("{$event}:{$option}") {
            case 'traders:a': $state['players'][$seat]['renown'] += 8; break;
            case 'envoy:a': $state['players'][$seat]['renown'] += 5; break;
            case 'envoy:b': $state['players'][$seat]['coins'] += 6; break;
            case 'drought:a':
                foreach ($cities as $id) {
                    $state['_secret']['cities'][$id]['store'] = max(0, $state['_secret']['cities'][$id]['store'] - 3);
                }
                break;
            case 'drought:b':
                foreach ($cities as $id) {
                    $state = $bump($state, $id, 2);
                }
                break;
            case 'locusts:b':
                foreach ($state['_secret']['tiles'] as $i => $tile) {
                    $owner = $state['_secret']['territory'][$i] ?? null;
                    if (in_array($tile['i'], ['farm', 'pasture', 'terrace'], true) && $owner && $state['_secret']['cities'][$owner]['owner'] === $seat) {
                        $state['_secret']['tiles'][$i]['i'] = null;
                        break;
                    }
                }
                break;
            case 'festival:a':
                foreach ($cities as $id) {
                    $state = $bump($state, $id, -3);
                }
                break;
            case 'festival:b': $state = $bump($state, $capital, 1); break;
            case 'scholars:a':
                foreach ($this->openTechs($state, $seat) as $tech) {
                    $state['players'][$seat]['techs'][] = $tech;
                    break;
                }
                break;
            case 'rains:a':
                foreach ($cities as $id) {
                    $state['_secret']['cities'][$id]['store'] += 2;
                }
                break;
            case 'rains:b': $state['players'][$seat]['coins'] += 4; break;
            case 'masons:a':
                $project = null;
                foreach ($cities as $id) {
                    if ($state['_secret']['cities'][$id]['project']) {
                        $project = $id;
                    }
                }
                if ($project) {
                    $state = $this->addLabour($state, $project, 3);
                } else {
                    $state['players'][$seat]['renown'] += 4;
                }
                break;
            case 'travellers:a':
                if ($capital) {
                    $state['_secret']['cities'][$capital]['size'] = min(self::MAX_SIZE, $state['_secret']['cities'][$capital]['size'] + 1);
                    $state = $bump($state, $capital, 2);
                }
                break;
            case 'bandits:b':
                $weakest = null;
                foreach ($cities as $id) {
                    if (!$weakest || $state['_secret']['cities'][$id]['size'] < $state['_secret']['cities'][$weakest]['size']) {
                        $weakest = $id;
                    }
                }
                if ($weakest) {
                    $state = $this->spawnRebels($state, $weakest, 2);
                }
                break;
            case 'caravan:a': $state['players'][$seat]['trade'] += 2; break;
            case 'quarrel:b': $state = $bump($state, $capital, 4); break;
        }

        return $this->log($state, ['kind' => 'event', 'seat' => $seat, 'target' => null, 'x' => null, 'y' => null, 'event' => $event, 'option' => $option]);
    }

    private function drawEvent(array $state, int $seat): array
    {
        // Every fourth round for each house, staggered so the table is not all at once.
        if ($state['round'] < 3 || ($state['round'] + $seat) % 4 !== 0) {
            return $state;
        }
        $choices = array_keys(array_filter(self::EVENTS, fn ($age) => $age === 0 || $age === $state['age']));
        $pick = $choices[($state['_secret']['seed'] + $state['round'] * 7 + $seat * 13) % count($choices)];
        $state['players'][$seat]['event'] = $pick;

        return $state;
    }

    // ============================================================== turns

    public function tick(array $state, CarbonInterface $now): array
    {
        if (($state['v'] ?? 1) !== self::VERSION) {
            return $this->retire($state);
        }
        if ($state['phase'] !== 'playing') {
            return $state;
        }
        $t = $this->ms($now);
        if ($t < $this->deadlineMs($state)) {
            return $state;
        }

        return $this->reveal($this->nextTurn($this->closeTurn($state, $state['current']), $t));
    }

    public function forfeit(array $state, int $userId, CarbonInterface $now): array
    {
        $seat = $this->seatOf($state, $userId);
        if ($seat === null || $state['phase'] !== 'playing' || $state['players'][$seat]['out']) {
            return $state;
        }
        $state['players'][$seat]['out'] = true;
        $state['players'][$seat]['bot'] = true;
        $state = $this->log($state, ['kind' => 'left', 'seat' => $seat, 'target' => null, 'x' => null, 'y' => null]);

        if (array_filter($state['players'], fn ($player) => !$player['bot'] && !$player['defeated']) === []) {
            return $this->finish($state, 'empty');
        }
        if ($state['current'] === $seat) {
            // A steward plays the rest of this turn at once.
            $state = $this->botTurn($state, $seat);

            return $this->reveal($this->nextTurn($this->closeTurn($state, $seat), $this->ms($now)));
        }

        return $state;
    }

    /** An unanswered event takes its second choice when the turn closes. */
    private function closeTurn(array $state, int $seat): array
    {
        if ($seat >= 0 && $state['players'][$seat]['event']) {
            $state = $this->resolveEvent($state, $seat, $state['players'][$seat]['event'], 'b');
        }

        return $state;
    }

    /** Hand the turn on; computer houses play at once; stop at the next person (or the end). */
    private function nextTurn(array $state, int $t): array
    {
        for ($guard = 0; $guard < self::TABLE * (self::ROUNDS + 2); $guard++) {
            $state['current']++;
            if ($state['current'] >= self::TABLE || $state['round'] === 0) {
                if ($state['round'] > 0) {
                    $state = $this->endRound($state);
                    if ($state['phase'] !== 'playing') {
                        return $state;
                    }
                }
                $state['current'] = 0;
                $state['round']++;
                if ($state['round'] > self::ROUNDS) {
                    return $this->finish($state, 'rounds');
                }
                $state = $this->beginRound($state);
            }

            $seat = $state['current'];
            if ($state['players'][$seat]['defeated']) {
                continue;
            }
            $state = $this->beginSeat($state, $seat);
            if ($state['phase'] !== 'playing') {
                return $state;
            }
            if ($state['players'][$seat]['bot']) {
                $state = $this->closeTurn($this->botTurn($state, $seat), $seat);
                if ($state['phase'] !== 'playing') {
                    return $state;
                }
                continue;
            }

            $state['deadline'] = $this->iso($t + self::TURN_SECONDS * 1000);

            return $state;
        }

        return $this->finish($state, 'rounds');
    }

    private function beginRound(array $state): array
    {
        foreach (self::AGES as $age => $round) {
            if ($state['round'] === $round && $age > 1) {
                $state['age'] = $age;
                $state = $this->log($state, ['kind' => 'age', 'age' => $age, 'seat' => null, 'target' => null, 'x' => null, 'y' => null]);
            }
        }

        return $state;
    }

    /** The house's own turn begins: heal, feed, pay, settle unrest, draw the chronicle. */
    private function beginSeat(array $state, int $seat): array
    {
        foreach ($state['_secret']['units'] as $id => $unit) {
            if ($unit['owner'] !== $seat) {
                continue;
            }
            if (!$unit['moved'] && !$unit['acted'] && $unit['hp'] < $unit['max']) {
                $home = ($state['_secret']['territory'][$this->idx($unit['x'], $unit['y'])] ?? null);
                $heal = $home && $state['_secret']['cities'][$home]['owner'] === $seat ? 4 : 2;
                $state['_secret']['units'][$id]['hp'] = min($unit['max'], $unit['hp'] + $heal);
            }
            $state['_secret']['units'][$id]['moved'] = false;
            $state['_secret']['units'][$id]['acted'] = false;
        }

        $coins = $state['players'][$seat]['trade'];
        foreach ($this->citiesOf($state, $seat) as $cityId) {
            $state = $this->feed($state, $cityId);
            $coins += $this->cityCoins($state, $cityId);
            $state = $this->settleUnrest($state, $cityId);
            if ($state['_secret']['cities'][$cityId]['project'] ?? null) {
                $state = $this->addLabour($state, $cityId, 1);
            }
            $state['_secret']['cities'][$cityId]['feasted'] = false;
        }
        if ($state['wonders']['adulis'] === $seat) {
            $coins += 4;
        }
        $state['players'][$seat]['coins'] += $state['round'] === 1 ? 0 : $coins;

        // Renown that comes each turn.
        if ($state['sanctuary'] === $seat) {
            $state['players'][$seat]['renown'] += self::SANCTUARY_RENOWN;
        }
        if ($this->knows($state, $seat, 'chronicles')) {
            $state['players'][$seat]['renown'] += count(array_filter($state['wonders'], fn ($owner) => $owner === $seat));
        }

        return $this->drawEvent($state, $seat);
    }

    /** A city eats; a surplus is stored until it grows, a shortfall is famine. */
    private function feed(array $state, int $cityId): array
    {
        $city = $state['_secret']['cities'][$cityId];
        $net = $this->cityFood($state, $cityId) - $city['size'];
        $store = $city['store'] + $net;
        $famine = false;

        if ($store < 0) {
            if ($city['granary']) {
                $store = 0;
            } else {
                $famine = true;
                $store = 0;
                if ($city['size'] > 1) {
                    $state['_secret']['cities'][$cityId]['size']--;
                }
                $state['_secret']['cities'][$cityId]['unrest'] = min(10, $city['unrest'] + 3);
                $state = $this->log($state, ['kind' => 'famine', 'seat' => $city['owner'], 'target' => null, 'x' => $city['x'], 'y' => $city['y'], 'city' => $city['name']]);
            }
        }
        $state['_secret']['cities'][$cityId]['store'] = $store;
        $state['_secret']['cities'][$cityId]['famine'] = $famine;
        $state['_secret']['cities'][$cityId]['net'] = $net;

        if (!$famine && $store >= $this->growNeed($state['_secret']['cities'][$cityId])) {
            $state['_secret']['cities'][$cityId]['store'] = 0;
            $state = $this->grow($state, $cityId, 1);
        }

        return $state;
    }

    private function growNeed(array $city): int
    {
        return $city['size'] + 3;
    }

    private function grow(array $state, int $cityId, int $by): array
    {
        $city = $state['_secret']['cities'][$cityId];
        $size = min(self::MAX_SIZE, $city['size'] + $by);
        $state['_secret']['cities'][$cityId]['size'] = $size;
        if ($size === $city['size']) {
            return $state;
        }
        // Borders spread at size 4 and again at size 7.
        $radius = $size >= 7 ? 3 : ($size >= 4 ? 2 : 1);
        $state = $this->claimLand($state, $cityId, $radius);

        return $this->log($state, ['kind' => 'grow', 'seat' => $city['owner'], 'target' => null, 'x' => $city['x'], 'y' => $city['y'], 'city' => $city['name'], 'size' => $size]);
    }

    /**
     * Unrest moves each turn: crowding, a famine just suffered, a garrison,
     * a scriptorium, Lalibela. At ten, rebels rise.
     */
    private function settleUnrest(array $state, int $cityId): array
    {
        $city = $state['_secret']['cities'][$cityId];
        $seat = $city['owner'];
        $calm = 4 + ($city['scriptorium'] ? 2 : 0) + ($state['wonders']['lalibela'] === $seat ? 2 : 0);
        $change = max(0, $city['size'] - $calm);
        if (!$city['famine'] && $city['net'] >= 0) {
            $change -= 1;
        }
        $guard = $this->unitAt($state, $city['x'], $city['y']);
        if ($guard && $state['_secret']['units'][$guard]['owner'] === $seat && $state['_secret']['units'][$guard]['kind'] !== 'villager') {
            $change -= 1;
        }
        if ($city['scriptorium']) {
            $change -= 1;
        }
        if ($state['wonders']['lalibela'] === $seat) {
            $change -= 1;
        }
        $unrest = max(0, min(10, $city['unrest'] + $change));
        $state['_secret']['cities'][$cityId]['unrest'] = $unrest;

        if ($unrest >= 10) {
            $state['_secret']['cities'][$cityId]['unrest'] = 6;
            $state = $this->spawnRebels($state, $cityId, 2);
        }

        return $state;
    }

    private function spawnRebels(array $state, int $cityId, int $count): array
    {
        $city = $state['_secret']['cities'][$cityId];
        $spots = [];
        foreach ($this->around($city['x'], $city['y']) as [$x, $y]) {
            if ($this->canStand($state, self::REBELS, $x, $y)) {
                $spots[] = [$x, $y];
            }
        }
        if (!$spots && !$this->unitAt($state, $city['x'], $city['y'])) {
            $spots[] = [$city['x'], $city['y']];
        }
        foreach (array_slice($spots, 0, $count) as [$x, $y]) {
            $id = $this->newUnit($state, self::REBELS, 'rebel', $x, $y);
            $state['_secret']['units'][$id]['target'] = $cityId;
            $state['_secret']['units'][$id]['born'] = $state['round'];
        }

        return $this->log($state, ['kind' => 'uprising', 'seat' => $city['owner'], 'target' => null, 'x' => $city['x'], 'y' => $city['y'], 'city' => $city['name']]);
    }

    /** After every house has played: rebels march, and an age may close. */
    private function endRound(array $state): array
    {
        foreach (array_keys($state['_secret']['units']) as $id) {
            $unit = $state['_secret']['units'][$id] ?? null;
            if (!$unit || $unit['owner'] !== self::REBELS) {
                continue;
            }
            $state = $this->rebelTurn($state, (int) $id);
        }

        // The keeper of each age: whoever leads when it closes.
        if (in_array($state['round'], [10, 20, 30], true)) {
            $best = null;
            foreach ($state['players'] as $seat => $player) {
                if (!$player['defeated'] && ($best === null || $this->score($state, $seat)['total'] > $this->score($state, $best)['total'])) {
                    $best = $seat;
                }
            }
            if ($best !== null) {
                $state['players'][$best]['renown'] += 6;
                $state['keepers'][$state['age']] = $best;
                $state = $this->log($state, ['kind' => 'keeper', 'seat' => $best, 'target' => null, 'x' => null, 'y' => null, 'age' => $state['age']]);
            }
        }

        return $state;
    }

    private function rebelTurn(array $state, int $id): array
    {
        $unit = $state['_secret']['units'][$id];
        $cityId = $unit['target'];
        $city = $state['_secret']['cities'][$cityId] ?? null;
        // Rebels who never reach their city drift home after six rounds.
        if (!$city || $state['round'] - $unit['born'] >= 6 || $city['owner'] === null) {
            unset($state['_secret']['units'][$id]);

            return $state;
        }

        // In the city at the end of the round: it breaks free.
        if ([$unit['x'], $unit['y']] === [$city['x'], $city['y']]) {
            $from = $city['owner'];
            $state['_secret']['cities'][$cityId]['owner'] = null;
            $state['_secret']['cities'][$cityId]['unrest'] = 0;
            $state['_secret']['cities'][$cityId]['project'] = null;
            foreach ($state['_secret']['units'] as $other => $rebel) {
                if ($rebel['owner'] === self::REBELS && ($rebel['target'] ?? null) === $cityId) {
                    unset($state['_secret']['units'][$other]);
                }
            }
            $state = $this->log($state, ['kind' => 'revolt', 'seat' => $from, 'target' => null, 'x' => $city['x'], 'y' => $city['y'], 'city' => $city['name']]);

            return $this->checkDefeat($state, $from);
        }

        // Strike the weakest soldier in reach, else march on the city.
        $best = null;
        foreach ($this->around($unit['x'], $unit['y']) as [$x, $y]) {
            $other = $this->unitAt($state, $x, $y);
            if ($other && $state['_secret']['units'][$other]['owner'] !== self::REBELS) {
                $hp = $state['_secret']['units'][$other]['hp'];
                if ($best === null || $hp < $best[1]) {
                    $best = [$other, $hp];
                }
            }
        }
        if ($best) {
            return $this->fight($state, $id, $best[0]);
        }

        $step = null;
        foreach ($this->reach($state, $id) as $spot) {
            $d = $this->distance($spot, [$city['x'], $city['y']]);
            if ($step === null || $d < $step[1]) {
                $step = [$spot, $d];
            }
        }
        if ($step && $step[1] < $this->distance([$unit['x'], $unit['y']], [$city['x'], $city['y']])) {
            $state['_secret']['units'][$id]['x'] = $step[0][0];
            $state['_secret']['units'][$id]['y'] = $step[0][1];
        }

        return $state;
    }

    /** A house with no city left is out; if one house remains, it is crowned. */
    private function checkDefeat(array $state, ?int $seat): array
    {
        if ($seat === null || $seat === self::REBELS || $this->citiesOf($state, $seat)) {
            return $state;
        }
        $state['players'][$seat]['defeated'] = true;
        $state['players'][$seat]['event'] = null;
        foreach ($state['_secret']['units'] as $id => $unit) {
            if ($unit['owner'] === $seat) {
                unset($state['_secret']['units'][$id]);
            }
        }
        $state = $this->log($state, ['kind' => 'defeated', 'seat' => $seat, 'target' => null, 'x' => null, 'y' => null]);

        $standing = array_keys(array_filter($state['players'], fn ($player) => !$player['defeated']));
        if (count($standing) === 1) {
            $state['winner_seat'] = $standing[0];

            return $this->finish($state, 'conquest');
        }
        if (array_filter($state['players'], fn ($player) => !$player['bot'] && !$player['defeated']) === []) {
            return $this->finish($state, 'fallen');
        }

        return $state;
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
        if ($state['winner_seat'] === null && in_array($why, ['rounds'], true)) {
            $best = null;
            foreach ($final as $seat => $score) {
                if (!$state['players'][$seat]['defeated'] && ($best === null || $score['total'] > $final[$best]['total'])) {
                    $best = $seat;
                }
            }
            $state['winner_seat'] = $best;
        }

        return $this->log($state, ['kind' => 'crowned', 'seat' => $state['winner_seat'], 'target' => null, 'x' => null, 'y' => null]);
    }

    /** A game from the first version cannot go on: close it with no winner. */
    private function retire(array $state): array
    {
        return [
            'game' => self::slug(), 'v' => self::VERSION, 'phase' => 'finished', 'end_reason' => 'retired',
            'winner_seat' => null, 'final' => [], 'players' => [], 'round' => 0, 'rounds' => self::ROUNDS,
            '_secret' => ['units' => [], 'cities' => [], 'tiles' => [], 'territory' => [], 'explored' => [], 'log' => []],
        ];
    }

    public function result(array $state): ?array
    {
        if (($state['phase'] ?? null) !== 'finished') {
            return null;
        }
        if (($state['v'] ?? 1) !== self::VERSION || $state['end_reason'] === 'retired') {
            return ['winner' => null, 'winners' => [], 'humans' => 0, 'ranking' => []];
        }

        $rows = [];
        foreach ($state['players'] as $seat => $player) {
            if ($player['human']) {
                $rows[] = ['user_id' => $player['user_id'], 'score' => $state['final'][$seat]['total'], 'seat' => $seat];
            }
        }
        usort($rows, fn ($a, $b) => [$b['score'], $a['seat']] <=> [$a['score'], $b['seat']]);

        $top = $state['winner_seat'];
        $player = $top === null ? null : $state['players'][$top];
        $winner = $player && $player['human'] && !$player['out'] && in_array($state['end_reason'], ['rounds', 'conquest'], true)
            ? $player['user_id']
            : null;

        return [
            'winner' => $winner,
            'winners' => $winner ? [$winner] : [],
            'humans' => count(array_filter($state['players'], fn ($p) => $p['human'])),
            'ranking' => array_map(fn ($row) => ['user_id' => $row['user_id'], 'score' => $row['score']], $rows),
        ];
    }

    // =============================================================== view

    public function view(array $state, int $userId): array
    {
        if (($state['v'] ?? 1) !== self::VERSION) {
            $state = $this->retire($state);
        }
        $seat = $this->seatOf($state, $userId);
        $over = $state['phase'] === 'finished';
        $watching = $seat === null || $over || $state['players'][$seat]['defeated'];
        $sees = $watching ? null : $this->visible($state, $seat);
        $explored = $watching ? null : $state['_secret']['explored'][$seat];

        $tiles = [];
        foreach ($state['_secret']['tiles'] as $i => $tile) {
            if ($explored !== null && $explored[$i] !== '1') {
                $tiles[] = null;
                continue;
            }
            $cityId = $state['_secret']['territory'][$i] ?? null;
            $tiles[] = ['t' => $tile['t'], 'r' => $tile['r'], 'i' => $tile['i'], 'o' => $cityId ? $state['_secret']['cities'][$cityId]['owner'] : null, 'v' => $sees === null || isset($sees[$i])];
        }

        $cities = [];
        foreach ($state['_secret']['cities'] as $city) {
            if ($explored !== null && $explored[$this->idx($city['x'], $city['y'])] !== '1') {
                continue;
            }
            $mine = $city['owner'] !== null && $city['owner'] === $seat;
            $row = [
                'id' => $city['id'], 'name' => $city['name'], 'x' => $city['x'], 'y' => $city['y'], 'owner' => $city['owner'],
                'size' => $city['size'], 'capital' => $city['capital'] && $city['home'] === $city['owner'] && $city['owner'] !== null,
                'walled' => $this->walled($state, $city['id']), 'wonders' => $city['wonders'],
                'stela' => $city['stela'], 'market' => $city['market'], 'scriptorium' => $city['scriptorium'], 'granary' => $city['granary'], 'walls' => $city['walls'],
                'building' => $city['project']['kind'] ?? null,
                'restless' => $city['unrest'] >= 7,
            ];
            if ($mine || $over) {
                $row += [
                    'store' => $city['store'], 'need' => $this->growNeed($city), 'food' => $this->cityFood($state, $city['id']),
                    'coins' => $this->cityCoins($state, $city['id']), 'unrest' => $city['unrest'], 'project' => $city['project'], 'feasted' => $city['feasted'],
                ];
            }
            $cities[] = $row;
        }

        $units = [];
        foreach ($state['_secret']['units'] as $unit) {
            if ($sees !== null && !isset($sees[$this->idx($unit['x'], $unit['y'])])) {
                continue;
            }
            $units[] = ['id' => $unit['id'], 'owner' => $unit['owner'], 'kind' => $unit['kind'], 'x' => $unit['x'], 'y' => $unit['y'], 'hp' => $unit['hp'], 'max' => $unit['max']]
                + ($unit['owner'] === $seat ? ['moved' => $unit['moved'], 'acted' => $unit['acted']] : []);
        }

        $players = [];
        foreach ($state['players'] as $i => $player) {
            $players[] = [
                'user_id' => $player['user_id'], 'username' => $player['username'], 'bot' => $player['bot'], 'human' => $player['human'],
                'seat' => $i, 'house' => $player['house'], 'out' => $player['out'], 'defeated' => $player['defeated'],
                'score' => $over ? ($state['final'][$i]['total'] ?? 0) : $this->score($state, $i)['total'],
                'cities' => count($this->citiesOf($state, $i)),
            ];
        }

        $view = [
            'game' => $state['game'],
            'phase' => $state['phase'],
            'round' => $state['round'],
            'rounds' => $state['rounds'],
            'age' => $state['age'] ?? 1,
            'current' => $state['current'] ?? null,
            // The shared game screen reads these for "your turn".
            'turn' => $state['current'] ?? null,
            'your_seat' => $seat,
            'turn_seconds' => self::TURN_SECONDS,
            'phase_seconds' => self::TURN_SECONDS,
            'deadline' => $state['deadline'] ?? null,
            'now_ms' => $this->ms(Carbon::now()),
            'size' => self::SIZE,
            'centre' => self::CENTRE,
            'end_reason' => $state['end_reason'],
            'winner_seat' => $state['winner_seat'],
            'final' => $state['final'],
            'keepers' => $state['keepers'] ?? [],
            'wonders' => $state['wonders'] ?? [],
            'sanctuary' => $state['sanctuary'] ?? null,
            'players' => $players,
            'tiles' => $tiles,
            'cities' => $cities,
            'units' => $units,
            'log' => $this->logFor($state, $seat, $sees),
            'rules' => [
                'units' => self::UNITS, 'techs' => self::TECHS, 'improvements' => self::IMPROVEMENTS,
                'buildings' => self::BUILDINGS, 'wonders' => self::WONDERS, 'ages' => self::AGES,
            ],
        ];
        if ($seat !== null && $state['players'] !== []) {
            $view['you'] = $this->yours($state, $seat);
        }

        return $view;
    }

    /** Everything only this house may know, and what each of its units can do right now. */
    private function yours(array $state, int $seat): array
    {
        $player = $state['players'][$seat];
        $myTurn = $state['phase'] === 'playing' && $state['current'] === $seat;
        $orders = [];
        if ($myTurn) {
            foreach ($state['_secret']['units'] as $id => $unit) {
                if ($unit['owner'] !== $seat) {
                    continue;
                }
                $o = ['reach' => [], 'targets' => [], 'capture' => false, 'builds' => [], 'work' => false, 'settle' => false];
                if (!$unit['moved'] && !$unit['acted']) {
                    $o['reach'] = $this->reach($state, $id);
                }
                if (!$unit['acted']) {
                    if (self::UNITS[$unit['kind']]['attack'] > 0) {
                        $range = self::UNITS[$unit['kind']]['range'];
                        foreach ($state['_secret']['units'] as $otherId => $other) {
                            if ($other['owner'] !== $seat && $this->distance([$unit['x'], $unit['y']], [$other['x'], $other['y']]) <= $range) {
                                [$damage, $answer] = $this->forecast($state, $id, $otherId);
                                $answers = $this->distance([$unit['x'], $unit['y']], [$other['x'], $other['y']]) <= self::UNITS[$other['kind']]['range'] && self::UNITS[$other['kind']]['attack'] > 0;
                                $o['targets'][] = ['x' => $other['x'], 'y' => $other['y'], 'damage' => $damage, 'answer' => $damage >= $other['hp'] || !$answers ? 0 : $answer, 'kills' => $damage >= $other['hp']];
                            }
                        }
                        $o['capture'] = !$unit['moved'] && $this->capturable($state, $seat, $unit);
                    } else {
                        foreach (array_merge([[$unit['x'], $unit['y']]], $this->around($unit['x'], $unit['y'])) as [$x, $y]) {
                            if ($kind = $this->improvementFor($state, $seat, $x, $y)) {
                                $o['builds'][] = ['x' => $x, 'y' => $y, 'kind' => $kind];
                            }
                        }
                        $o['work'] = (bool) $this->projectNear($state, $seat, $unit['x'], $unit['y']);
                        $o['settle'] = $this->canSettle($state, $unit['x'], $unit['y']);
                    }
                }
                $orders[$id] = $o;
            }
        }

        $techCosts = [];
        foreach (array_keys(self::TECHS) as $tech) {
            $techCosts[$tech] = $this->techCost($state, $seat, $tech);
        }

        $income = $player['trade'] + ($state['wonders']['adulis'] === $seat ? 4 : 0);
        foreach ($this->citiesOf($state, $seat) as $cityId) {
            $income += $this->cityCoins($state, $cityId);
        }

        return [
            'seat' => $seat,
            'house' => $player['house'],
            'coins' => $player['coins'],
            'income' => $income,
            'techs' => $player['techs'],
            'tech_costs' => $techCosts,
            'units' => $this->unitCount($state, $seat),
            'unit_cap' => $this->unitCap($state, $seat),
            'my_turn' => $myTurn,
            'out' => $player['out'],
            'defeated' => $player['defeated'],
            'event' => $player['event'],
            'event_cost' => $player['event'] ? $this->eventCost($player['event']) : 0,
            'orders' => (object) $orders,
            'score' => $state['phase'] === 'finished' ? $state['final'][$seat] : $this->score($state, $seat),
        ];
    }

    private function capturable(array $state, int $seat, array $unit): bool
    {
        if ([$unit['x'], $unit['y']] === self::CENTRE) {
            return $this->knows($state, $seat, 'exploration') && $state['sanctuary'] !== $seat;
        }
        $cityId = $this->cityAt($state, $unit['x'], $unit['y']);

        return $cityId && $state['_secret']['cities'][$cityId]['owner'] !== $seat;
    }

    private function logFor(array $state, ?int $seat, ?array $sees): array
    {
        $global = ['age', 'wonder', 'keeper', 'defeated', 'left', 'crowned', 'sanctuary', 'capture'];
        $out = [];
        foreach ($state['_secret']['log'] as $entry) {
            if ($entry['kind'] === 'event' && $entry['seat'] !== $seat) {
                continue;
            }
            if ($sees === null || in_array($entry['kind'], $global, true) || $entry['seat'] === $seat || $entry['target'] === $seat
                || ($entry['x'] !== null && isset($sees[$this->idx($entry['x'], $entry['y'])]))) {
                $out[] = $entry;
            }
        }

        return array_slice($out, -16);
    }

    // =========================================================== computer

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

        // The chronicle: pay when it is cheap and helps, otherwise decline.
        if ($event = $state['players'][$seat]['event']) {
            $good = in_array($event, ['traders', 'festival', 'masons', 'caravan', 'quarrel', 'bandits', 'locusts', 'scholars', 'rains', 'travellers'], true);
            $option = $good && $state['players'][$seat]['coins'] >= $this->eventCost($event) + 2 ? 'a' : 'b';
            if ($event === 'envoy' || $event === 'drought') {
                $option = $event === 'drought' ? 'a' : 'b';
            }
            $state = $this->resolveEvent($state, $seat, $event, $option);
        }

        // Restless cities feast.
        foreach ($this->citiesOf($state, $seat) as $cityId) {
            if ($state['_secret']['cities'][$cityId]['unrest'] >= 7) {
                $try(fn ($s) => $this->feast($s, $seat, $cityId));
            }
        }

        // Soldiers: take, strike, march.
        $targeted = [];
        foreach (array_keys($state['_secret']['units']) as $id) {
            $unit = $state['_secret']['units'][$id] ?? null;
            if (!$unit || $unit['owner'] !== $seat || $unit['kind'] === 'villager') {
                continue;
            }
            if ($this->capturable($state, $seat, $unit)) {
                $try(fn ($s) => $this->capture($s, $seat, $id));
                continue;
            }
            if ($this->botStrike($state, $seat, $id, $try)) {
                continue;
            }
            $goal = $this->botGoal($state, $seat, $id, $targeted);
            if ($goal === null) {
                continue;
            }
            $targeted[] = $goal;
            $here = [$unit['x'], $unit['y']];
            if ($here === $goal) {
                continue;
            }
            $best = null;
            foreach ($this->reach($state, $id) as $spot) {
                $d = $this->distance($spot, $goal);
                if ($best === null || $d < $best[1]) {
                    $best = [$spot, $d];
                }
            }
            if ($best && $best[1] < $this->distance($here, $goal)) {
                $try(fn ($s) => $this->move($s, $seat, $id, $best[0][0], $best[0][1]));
                if (isset($state['_secret']['units'][$id])) {
                    $this->botStrike($state, $seat, $id, $try);
                }
            }
        }

        // Villagers: build, labour, walk to work, or found a town.
        foreach (array_keys($state['_secret']['units']) as $id) {
            $unit = $state['_secret']['units'][$id] ?? null;
            if (!$unit || $unit['owner'] !== $seat || $unit['kind'] !== 'villager') {
                continue;
            }
            if ($this->botBuild($state, $seat, $id, $try)) {
                continue;
            }
            if ($this->projectNear($state, $seat, $unit['x'], $unit['y']) && $try(fn ($s) => $this->work($s, $seat, $id))) {
                continue;
            }
            if ($this->canSettle($state, $unit['x'], $unit['y']) && $state['players'][$seat]['coins'] >= 5 && $try(fn ($s) => $this->settle($s, $seat, $id))) {
                continue;
            }
            $goal = $this->villagerGoal($state, $seat, $id);
            if ($goal) {
                $best = null;
                foreach ($this->reach($state, $id) as $spot) {
                    $d = $this->distance($spot, $goal);
                    if ($best === null || $d < $best[1]) {
                        $best = [$spot, $d];
                    }
                }
                if ($best && $best[1] < $this->distance([$unit['x'], $unit['y']], $goal)) {
                    $try(fn ($s) => $this->move($s, $seat, $id, $best[0][0], $best[0][1]));
                    $this->botBuild($state, $seat, $id, $try);
                }
            }
        }

        // Train: a villager for every city, soldiers to guard and grow.
        $cities = $this->citiesOf($state, $seat);
        $villagers = count(array_filter($state['_secret']['units'], fn ($u) => $u['owner'] === $seat && $u['kind'] === 'villager'));
        $soldiers = $this->unitCount($state, $seat) - $villagers;
        foreach ($cities as $cityId) {
            if ($villagers < count($cities) && $try(fn ($s) => $this->train($s, $seat, $cityId, 'villager'))) {
                $villagers++;
                continue;
            }
            if ($soldiers < count($cities) + 2) {
                foreach (['elephant', 'shield', 'rider', 'archer', 'spear'] as $kind) {
                    if ($try(fn ($s) => $this->train($s, $seat, $cityId, $kind))) {
                        $soldiers++;
                        break;
                    }
                }
            }
        }

        // Learn, then build, then a monument.
        foreach (self::BOT_TECHS as $tech) {
            if (!$this->knows($state, $seat, $tech) && $this->knows($state, $seat, self::TECHS[$tech]['needs'])) {
                if ($state['players'][$seat]['coins'] >= $this->techCost($state, $seat, $tech) + 1) {
                    $try(fn ($s) => $this->research($s, $seat, $tech));
                }
                break;
            }
        }
        $capital = $this->capitalOf($state, $seat) ?? ($cities[0] ?? null);
        if ($capital) {
            foreach (array_keys(self::WONDERS) as $kind) {
                if ($try(fn ($s) => $this->beginWonder($s, $seat, $capital, $kind))) {
                    break;
                }
            }
        }
        foreach ($cities as $cityId) {
            foreach (['granary', 'market', 'stela', 'scriptorium', 'walls'] as $kind) {
                if ($state['players'][$seat]['coins'] >= self::BUILDINGS[$kind]['cost'] + 3) {
                    $try(fn ($s) => $this->construct($s, $seat, $cityId, $kind));
                }
            }
        }

        return $state;
    }

    /** Strike the best target in reach if the blow is worth its answer. */
    private function botStrike(array &$state, int $seat, int $id, callable $try): bool
    {
        $unit = $state['_secret']['units'][$id] ?? null;
        if (!$unit || $unit['acted']) {
            return false;
        }
        $range = self::UNITS[$unit['kind']]['range'];
        $best = null;
        foreach ($state['_secret']['units'] as $otherId => $other) {
            if ($other['owner'] === $seat || $this->distance([$unit['x'], $unit['y']], [$other['x'], $other['y']]) > $range) {
                continue;
            }
            [$damage, $answer] = $this->forecast($state, $id, (int) $otherId);
            $value = ($damage >= $other['hp'] ? 10 : $damage) - ($damage >= $other['hp'] ? 0 : $answer) + ($other['owner'] === self::REBELS ? 2 : 0);
            if ($value > 0 && ($best === null || $value > $best[1])) {
                $best = [(int) $otherId, $value, $other['x'], $other['y']];
            }
        }

        return $best && $try(fn ($s) => $this->attack($s, $seat, $id, $best[2], $best[3]));
    }

    private function botBuild(array &$state, int $seat, int $id, callable $try): bool
    {
        $unit = $state['_secret']['units'][$id] ?? null;
        if (!$unit || $unit['acted']) {
            return false;
        }
        foreach (array_merge([[$unit['x'], $unit['y']]], $this->around($unit['x'], $unit['y'])) as [$x, $y]) {
            $kind = $this->improvementFor($state, $seat, $x, $y);
            if ($kind && $this->knows($state, $seat, self::IMPROVEMENTS[$kind]['tech']) && $try(fn ($s) => $this->improve($s, $seat, $id, $x, $y))) {
                return true;
            }
        }

        return false;
    }

    /** Rebels near home first, then the nearest town worth taking. */
    private function botGoal(array $state, int $seat, int $unitId, array $taken): ?array
    {
        $unit = $state['_secret']['units'][$unitId];
        $here = [$unit['x'], $unit['y']];
        $best = null;
        foreach ($state['_secret']['units'] as $other) {
            if ($other['owner'] === self::REBELS && $this->distance($here, [$other['x'], $other['y']]) <= 4) {
                return [$other['x'], $other['y']];
            }
        }
        foreach ($state['_secret']['cities'] as $city) {
            $spot = [$city['x'], $city['y']];
            if ($city['owner'] === $seat || in_array($spot, $taken, true)) {
                continue;
            }
            // The first rounds are for settling: no march on another house's town yet.
            if ($city['owner'] !== null && $state['round'] < self::PEACE_ROUNDS) {
                continue;
            }
            $guard = $this->unitAt($state, $city['x'], $city['y']);
            if ($guard && $state['_secret']['units'][$guard]['owner'] === $seat) {
                continue;
            }
            $d = $this->distance($here, $spot) + ($city['owner'] !== null ? 3 : 0) + ($this->walled($state, $city['id']) ? 3 : 0);
            if ($best === null || $d < $best[1]) {
                $best = [$spot, $d];
            }
        }
        if ($best === null && $this->knows($state, $seat, 'exploration') && $state['sanctuary'] !== $seat) {
            return self::CENTRE;
        }

        return $best[0] ?? null;
    }

    private function villagerGoal(array $state, int $seat, int $unitId): ?array
    {
        $unit = $state['_secret']['units'][$unitId];
        $best = null;
        foreach ($state['_secret']['tiles'] as $i => $tile) {
            $x = $i % self::SIZE;
            $y = intdiv($i, self::SIZE);
            $kind = $this->improvementFor($state, $seat, $x, $y);
            if ($kind && $this->knows($state, $seat, self::IMPROVEMENTS[$kind]['tech'])) {
                $d = $this->distance([$unit['x'], $unit['y']], [$x, $y]);
                if ($best === null || $d < $best[1]) {
                    $best = [[$x, $y], $d];
                }
            }
        }
        if ($best) {
            return $best[0];
        }
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['owner'] === $seat && $city['project']) {
                return [$city['x'], $city['y']];
            }
        }

        return null;
    }

    // ============================================================== rules

    private function reach(array $state, int $unitId): array
    {
        $unit = $state['_secret']['units'][$unitId];
        $steps = self::UNITS[$unit['kind']]['move'];
        $best = [$this->idx($unit['x'], $unit['y']) => $steps];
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
                $after = in_array($state['_secret']['tiles'][$i]['t'], ['forest', 'mountain'], true) ? 0 : $left - 1;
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

    private function canStand(array $state, int $seat, int $x, int $y): bool
    {
        return $this->passable($state, $seat, $x, $y) && !$this->unitAt($state, $x, $y);
    }

    private function passable(array $state, int $seat, int $x, int $y): bool
    {
        return match ($this->tileAt($state, $x, $y)['t']) {
            'field', 'forest', 'salt', 'cave' => true,
            'mountain' => $seat === self::REBELS || $this->knows($state, $seat, 'paths'),
            default => false,
        };
    }

    private function cityFood(array $state, int $cityId): int
    {
        $food = 2;
        foreach ($state['_secret']['territory'] as $i => $owner) {
            if ($owner === $cityId && ($kind = $state['_secret']['tiles'][$i]['i'])) {
                $food += self::IMPROVEMENTS[$kind]['food'];
            }
        }

        return $food;
    }

    private function cityCoins(array $state, int $cityId): int
    {
        $city = $state['_secret']['cities'][$cityId];
        $seat = $city['owner'];
        $coins = 1 + intdiv($city['size'], 2);
        $isCapital = $city['capital'] && $city['home'] === $seat;
        if ($isCapital) {
            $coins += 1 + ($this->knows($state, $seat, 'court') ? 3 : 0) + ($state['wonders']['fasil'] === $seat ? 3 : 0);
        }
        $coins += $city['market'] ? 2 : 0;
        $coins += $this->knows($state, $seat, 'coinage') ? 1 : 0;
        $coins += $state['wonders']['obelisks'] === $seat ? 1 : 0;
        foreach ($state['_secret']['territory'] as $i => $owner) {
            if ($owner === $cityId && ($kind = $state['_secret']['tiles'][$i]['i'])) {
                $coins += self::IMPROVEMENTS[$kind]['coins'];
            }
        }

        // A restless city pays half.
        return $city['unrest'] >= 7 ? intdiv($coins, 2) : $coins;
    }

    private function unitCap(array $state, int $seat): int
    {
        $cap = 0;
        foreach ($this->citiesOf($state, $seat) as $cityId) {
            $cap += $state['_secret']['cities'][$cityId]['size'] + 1;
        }

        return $cap;
    }

    private function unitCount(array $state, int $seat): int
    {
        return count(array_filter($state['_secret']['units'], fn ($unit) => $unit['owner'] === $seat));
    }

    private function techCost(array $state, int $seat, string $tech): int
    {
        return self::TECHS[$tech]['tier'] * max(1, count($this->citiesOf($state, $seat))) + 4;
    }

    /** @return string[] skills this house could learn next */
    private function openTechs(array $state, int $seat): array
    {
        $open = [];
        foreach (self::TECHS as $tech => $spec) {
            if (!$this->knows($state, $seat, $tech) && (!$spec['needs'] || $this->knows($state, $seat, $spec['needs']))) {
                $open[$tech] = $this->techCost($state, $seat, $tech);
            }
        }
        asort($open);

        return array_keys($open);
    }

    /** Renown: what the chroniclers count. */
    public function score(array $state, int $seat): array
    {
        $cities = 0;
        $buildings = 0;
        $wonders = 0;
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['owner'] !== $seat) {
                continue;
            }
            $cities += $city['size'] * 3;
            foreach (self::BUILDINGS as $kind => $spec) {
                $buildings += $city[$kind] ? $spec['renown'] : 0;
            }
        }
        foreach ($state['wonders'] as $kind => $owner) {
            $wonders += $owner === $seat ? self::WONDERS[$kind]['renown'] : 0;
        }
        $land = 0;
        foreach ($state['_secret']['territory'] as $cityId) {
            $land += $state['_secret']['cities'][$cityId]['owner'] === $seat ? 1 : 0;
        }
        $skills = count($state['players'][$seat]['techs']) * 2;
        $deeds = $state['players'][$seat]['renown'];
        $explored = intdiv(substr_count($state['_secret']['explored'][$seat] ?? '', '1'), 8);

        return [
            'total' => $cities + $land + $skills + $buildings + $wonders + $deeds + $explored,
            'cities' => $cities, 'land' => $land, 'skills' => $skills, 'buildings' => $buildings,
            'wonders' => $wonders, 'deeds' => $deeds, 'explored' => $explored,
        ];
    }

    // ============================================================== sight

    private function visible(array $state, int $seat): array
    {
        $sees = [];
        $far = $this->knows($state, $seat, 'exploration') ? 1 : 0;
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
                $look($unit['x'], $unit['y'], 1 + $far);
            }
        }
        foreach ($state['_secret']['cities'] as $city) {
            if ($city['owner'] === $seat) {
                $look($city['x'], $city['y'], 2);
            }
        }
        foreach ($state['_secret']['territory'] as $i => $cityId) {
            if ($state['_secret']['cities'][$cityId]['owner'] === $seat) {
                $sees[$i] = true;
            }
        }

        return $sees;
    }

    private function reveal(array $state): array
    {
        if (!isset($state['_secret']['explored'])) {
            return $state;
        }
        foreach ($state['players'] as $seat => $player) {
            $map = $state['_secret']['explored'][$seat];
            foreach (array_keys($this->visible($state, $seat)) as $i) {
                $map[$i] = '1';
            }
            $state['_secret']['explored'][$seat] = $map;
        }

        return $state;
    }

    // ============================================================ helpers

    private function newCity(array &$state, int $x, int $y, string $name, int $size, bool $capital): int
    {
        $id = $state['_secret']['next_id']++;
        $state['_secret']['cities'][$id] = [
            'id' => $id, 'name' => $name, 'x' => $x, 'y' => $y, 'owner' => null, 'home' => null,
            'size' => $size, 'store' => 0, 'net' => 0, 'unrest' => 0, 'famine' => false, 'feasted' => false, 'capital' => $capital,
            'stela' => false, 'market' => false, 'walls' => false, 'granary' => false, 'scriptorium' => false,
            'project' => null, 'wonders' => [],
        ];

        return $id;
    }

    private function takeCity(array &$state, int $cityId, int $seat, bool $quiet = false): array
    {
        $city = $state['_secret']['cities'][$cityId];
        $state['_secret']['cities'][$cityId]['owner'] = $seat;
        if ($city['capital'] && $city['home'] === null) {
            $state['_secret']['cities'][$cityId]['home'] = $seat;
        }
        if (!$quiet) {
            // A conquered town is uneasy; a project the old house began is lost.
            $state['_secret']['cities'][$cityId]['unrest'] = min(10, $city['unrest'] + ($city['owner'] === null ? 0 : 3));
            $state['_secret']['cities'][$cityId]['project'] = null;
        }
        $radius = $city['size'] >= 7 ? 3 : ($city['size'] >= 4 ? 2 : 1);

        return $this->claimLand($state, $cityId, $radius);
    }

    /** Spread a city's borders over unclaimed land within the radius. */
    private function claimLand(array $state, int $cityId, int $radius): array
    {
        $city = $state['_secret']['cities'][$cityId];
        for ($y = $city['y'] - $radius; $y <= $city['y'] + $radius; $y++) {
            for ($x = $city['x'] - $radius; $x <= $city['x'] + $radius; $x++) {
                if ($this->inside($x, $y) && [$x, $y] !== self::CENTRE) {
                    $state['_secret']['territory'][$this->idx($x, $y)] ??= $cityId;
                }
            }
        }

        return $state;
    }

    private function newUnit(array &$state, int $seat, string $kind, int $x, int $y, bool $fresh = false): int
    {
        $id = $state['_secret']['next_id']++;
        $hp = self::UNITS[$kind]['hp'];
        $state['_secret']['units'][$id] = ['id' => $id, 'owner' => $seat, 'kind' => $kind, 'x' => $x, 'y' => $y, 'hp' => $hp, 'max' => $hp, 'moved' => $fresh, 'acted' => $fresh];

        return $id;
    }

    private function freeNear(array $state, int $x, int $y, int $seat): ?array
    {
        foreach ($this->around($x, $y) as [$nx, $ny]) {
            if ($this->canStand($state, $seat, $nx, $ny) && !$this->cityAt($state, $nx, $ny)) {
                return [$nx, $ny];
            }
        }

        return null;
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
        $state['_secret']['log'][] = $entry + ['round' => $state['round'], 'id' => $state['_secret']['next_id']++];
        $state['_secret']['log'] = array_slice($state['_secret']['log'], -60);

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

    private function ownCity(array $state, int $seat, int $cityId): array
    {
        $city = $state['_secret']['cities'][$cityId] ?? null;
        if (!$city || $city['owner'] !== $seat) {
            throw new GameRuleException('That is not your city.');
        }

        return $city;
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

    private function tileAt(array $state, int $x, int $y): array
    {
        return $state['_secret']['tiles'][$this->idx($x, $y)];
    }

    /** @return int[] */
    private function citiesOf(array $state, int $seat): array
    {
        return array_values(array_map('intval', array_keys(array_filter($state['_secret']['cities'], fn ($city) => $city['owner'] === $seat))));
    }

    private function capitalOf(array $state, int $seat): ?int
    {
        foreach ($state['_secret']['cities'] as $id => $city) {
            if ($city['owner'] === $seat && $city['capital'] && $city['home'] === $seat) {
                return (int) $id;
            }
        }

        return null;
    }

    private function knows(array $state, ?int $seat, ?string $tech): bool
    {
        if ($tech === null) {
            return true;
        }
        if ($seat === null || $seat === self::REBELS) {
            return false;
        }

        return in_array($tech, $state['players'][$seat]['techs'], true);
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
        return !empty($state['deadline']) ? $this->ms(Carbon::parse($state['deadline'])) : PHP_INT_MAX;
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
