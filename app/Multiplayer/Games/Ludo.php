<?php

namespace App\Multiplayer\Games;

use App\Multiplayer\Contracts\MultiplayerGame;
use App\Multiplayer\GameRuleException;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Ludo for two to four players.
 *
 *  - Everyone has four tokens in their base. A six brings a token out onto
 *    its start square.
 *  - Roll, then move one token by the number rolled, clockwise round the
 *    52-square track, up your own home column and home.
 *  - Landing on an opponent's token sends it back to base, except on the
 *    eight safe squares (the four start squares and the four stars).
 *  - A six, a capture or bringing a token home earns another roll. Three
 *    sixes in a row ends the turn instead.
 *  - Home needs an exact roll. First player with all four tokens home wins.
 *
 * A token's position is its progress along its own route:
 *   -1        in base
 *   0 .. 50   on the shared track (0 is the player's start square)
 *   51 .. 55  in the player's home column
 *   56        home
 * The shared-track square is (start + progress) mod 52, where each colour
 * starts a quarter of the way round from the last.
 */
class Ludo implements MultiplayerGame
{
    public const HOME = 56;
    private const LAST_TRACK = 50;
    private const TRACK = 52;
    /** Shared-track squares where a token cannot be captured. */
    private const SAFE = [0, 8, 13, 21, 26, 34, 39, 47];
    /** Board corners used for 2, 3 and 4 players (two players sit opposite). */
    private const COLOURS = [2 => [0, 2], 3 => [0, 1, 2], 4 => [0, 1, 2, 3]];
    private const MAX_MISSED_TURNS = 3;
    private const STEP_SECONDS = 20;

    public static function slug(): string
    {
        return 'ludo';
    }

    public function minPlayers(): int
    {
        return 2;
    }

    public function maxPlayers(): int
    {
        return 4;
    }

    /** Overridden in tests to control the dice. */
    protected function rollDie(): int
    {
        return random_int(1, 6);
    }

    // ------------------------------------------------------------ contract

    public function start(array $players, CarbonInterface $now, array $options = []): array
    {
        $players = array_values($players);
        $colours = self::COLOURS[count($players)];

        $state = [
            'game' => self::slug(),
            'phase' => 'playing',
            'players' => array_map(fn ($player, $seat) => [
                'user_id' => (int) $player['user_id'],
                'username' => $player['username'],
                'colour' => $colours[$seat],
                'tokens' => [-1, -1, -1, -1],
                'out' => false,
                'missed_turns' => 0,
            ], $players, array_keys($players)),
            'turn' => 0,
            'stage' => 'roll',      // roll | move
            'die' => null,
            'sixes' => 0,           // sixes in a row this turn
            'move_count' => 0,
            'last_roll' => null,
            'last_move' => null,
            'winner' => null,
            'draw' => false,
        ];

        return $this->stampClock($state, $now);
    }

    public function act(array $state, int $userId, string $action, array $payload, CarbonInterface $now): array
    {
        $state = $this->tick($state, $now);

        if ($state['phase'] !== 'playing') {
            throw new GameRuleException('This game is over.');
        }

        $seat = $this->seat($state, $userId);
        if ($seat === null || $state['players'][$seat]['out']) {
            throw new GameRuleException('You are not playing in this game.');
        }
        if ($seat !== $state['turn']) {
            throw new GameRuleException('It is not your turn.');
        }

        $state['players'][$seat]['missed_turns'] = 0;

        if ($action === 'roll') {
            if ($state['stage'] !== 'roll') {
                throw new GameRuleException('You have already rolled. Move a token.');
            }

            return $this->roll($state, $seat, $now);
        }

        if ($action === 'move') {
            if ($state['stage'] !== 'move') {
                throw new GameRuleException('Roll the die first.');
            }

            $token = $payload['token'] ?? null;
            if (!is_int($token) || !in_array($token, $this->movable($state, $seat), true)) {
                throw new GameRuleException('That token cannot move.');
            }

            return $this->move($state, $seat, $token, $now);
        }

        throw new GameRuleException('Unknown action.');
    }

    public function tick(array $state, CarbonInterface $now): array
    {
        // A player who is away has their step played for them. Miss three
        // turns in a row and they are out of the game.
        for ($guard = 0; $guard < 60; $guard++) {
            if ($state['phase'] !== 'playing' || $now->lt(Carbon::parse($state['deadline']))) {
                break;
            }

            $seat = $state['turn'];
            $due = Carbon::parse($state['deadline']);

            if ($state['stage'] === 'roll') {
                // Counted once per turn, when the roll itself was missed.
                $state['players'][$seat]['missed_turns']++;

                if ($state['players'][$seat]['missed_turns'] >= self::MAX_MISSED_TURNS) {
                    $state = $this->forfeit($state, $state['players'][$seat]['user_id'], $due);
                    continue;
                }

                $state = $this->roll($state, $seat, $due, timedOut: true);
            } else {
                $movable = $this->movable($state, $seat);
                $state = $this->move($state, $seat, $movable[array_rand($movable)], $due, timedOut: true);
            }
        }

        return $state;
    }

    public function forfeit(array $state, int $userId, CarbonInterface $now): array
    {
        $seat = $this->seat($state, $userId);
        if ($seat === null || $state['phase'] !== 'playing' || $state['players'][$seat]['out']) {
            return $state;
        }

        $state['players'][$seat]['out'] = true;
        $state['players'][$seat]['tokens'] = [-1, -1, -1, -1];

        $active = $this->activeSeats($state);
        if (count($active) === 1) {
            return $this->finish($state, $active[0]);
        }

        return $state['turn'] === $seat ? $this->passTurn($state, $now) : $state;
    }

    public function view(array $state, int $userId): array
    {
        $seat = $this->seat($state, $userId);
        $myMove = $state['phase'] === 'playing' && $seat === $state['turn'];

        return $state + [
            'your_seat' => $seat,
            'turn_seconds' => self::STEP_SECONDS,
            'scores' => array_map(fn ($player) => $this->tokensHome($player), $state['players']),
            'legal_moves' => $myMove && $state['stage'] === 'move' ? $this->movable($state, $seat) : [],
            'can_roll' => $myMove && $state['stage'] === 'roll',
        ];
    }

    public function result(array $state): ?array
    {
        if ($state['phase'] !== 'finished') {
            return null;
        }

        // Winner first, then by tokens home and how far the rest have travelled;
        // players who left go last.
        $ranking = [];
        foreach ($state['players'] as $seat => $player) {
            $ranking[] = [
                'user_id' => $player['user_id'],
                'score' => $this->tokensHome($player),
                'order' => [$seat === $state['winner'] ? 0 : 1, $player['out'] ? 1 : 0, -$this->tokensHome($player), -array_sum($player['tokens'])],
            ];
        }
        usort($ranking, fn ($a, $b) => $a['order'] <=> $b['order']);

        return [
            'winner' => $state['winner'] === null ? null : $state['players'][$state['winner']]['user_id'],
            'ranking' => array_map(fn ($row) => ['user_id' => $row['user_id'], 'score' => $row['score']], $ranking),
        ];
    }

    // ---------------------------------------------------------------- rules

    private function roll(array $state, int $seat, CarbonInterface $now, bool $timedOut = false): array
    {
        $die = $this->rollDie();
        $state['die'] = $die;
        $state['sixes'] = $die === 6 ? $state['sixes'] + 1 : 0;
        $state['last_roll'] = ['seat' => $seat, 'die' => $die, 'timed_out' => $timedOut, 'number' => ($state['last_roll']['number'] ?? 0) + 1];

        // A third six in a row is too much luck: the turn is lost.
        if ($state['sixes'] >= 3) {
            $state['last_roll']['outcome'] = 'three_sixes';

            return $this->passTurn($state, $now);
        }

        $state['stage'] = 'move';
        if ($this->movable($state, $seat) === []) {
            $state['last_roll']['outcome'] = 'no_move';

            // A six with nothing to move still earns its re-roll.
            return $die === 6 ? $this->rollAgain($state, $now) : $this->passTurn($state, $now);
        }

        return $this->stampClock($state, $now);
    }

    private function move(array $state, int $seat, int $token, CarbonInterface $now, bool $timedOut = false): array
    {
        $from = $state['players'][$seat]['tokens'][$token];
        $to = $from === -1 ? 0 : $from + $state['die'];
        $state['players'][$seat]['tokens'][$token] = $to;

        // Capture: an opponent standing on the same shared square goes back to base.
        $captured = [];
        if ($to <= self::LAST_TRACK) {
            $square = $this->square($state, $seat, $to);

            if (!in_array($square, self::SAFE, true)) {
                foreach ($state['players'] as $otherSeat => $other) {
                    if ($otherSeat === $seat || $other['out']) {
                        continue;
                    }
                    foreach ($other['tokens'] as $index => $progress) {
                        if ($progress >= 0 && $progress <= self::LAST_TRACK && $this->square($state, $otherSeat, $progress) === $square) {
                            $state['players'][$otherSeat]['tokens'][$index] = -1;
                            $captured[] = ['seat' => $otherSeat, 'token' => $index];
                        }
                    }
                }
            }
        }

        $state['move_count']++;
        $state['last_move'] = [
            'seat' => $seat, 'token' => $token, 'from' => $from, 'to' => $to,
            'captured' => $captured, 'home' => $to === self::HOME, 'timed_out' => $timedOut, 'number' => $state['move_count'],
        ];

        if ($this->tokensHome($state['players'][$seat]) === 4) {
            return $this->finish($state, $seat);
        }

        $again = $state['die'] === 6 || $captured !== [] || $to === self::HOME;

        return $again ? $this->rollAgain($state, $now) : $this->passTurn($state, $now);
    }

    /** @return int[] indexes of the tokens the seat may move with the current die */
    private function movable(array $state, int $seat): array
    {
        $die = $state['die'];
        $tokens = [];

        foreach ($state['players'][$seat]['tokens'] as $index => $progress) {
            $leavesBase = $progress === -1 && $die === 6;
            $fits = $progress >= 0 && $progress < self::HOME && $progress + $die <= self::HOME;

            if ($leavesBase || $fits) {
                $tokens[] = $index;
            }
        }

        return $tokens;
    }

    private function square(array $state, int $seat, int $progress): int
    {
        return ($state['players'][$seat]['colour'] * 13 + $progress) % self::TRACK;
    }

    private function tokensHome(array $player): int
    {
        return count(array_filter($player['tokens'], fn ($progress) => $progress === self::HOME));
    }

    // ---------------------------------------------------------------- turns

    private function rollAgain(array $state, CarbonInterface $now): array
    {
        $state['stage'] = 'roll';
        $state['die'] = null;

        return $this->stampClock($state, $now);
    }

    private function passTurn(array $state, CarbonInterface $now): array
    {
        $seats = count($state['players']);
        $next = $state['turn'];

        do {
            $next = ($next + 1) % $seats;
        } while ($state['players'][$next]['out'] && $next !== $state['turn']);

        $state['turn'] = $next;
        $state['stage'] = 'roll';
        $state['die'] = null;
        $state['sixes'] = 0;

        return $this->stampClock($state, $now);
    }

    private function finish(array $state, ?int $winner): array
    {
        $state['phase'] = 'finished';
        $state['winner'] = $winner;
        $state['stage'] = 'roll';
        $state['die'] = null;
        $state['deadline'] = null;

        return $state;
    }

    private function stampClock(array $state, CarbonInterface $now): array
    {
        $state['deadline'] = $now->copy()->addSeconds(self::STEP_SECONDS)->toISOString();

        return $state;
    }

    private function activeSeats(array $state): array
    {
        return array_keys(array_filter($state['players'], fn ($player) => !$player['out']));
    }

    private function seat(array $state, int $userId): ?int
    {
        foreach ($state['players'] as $seat => $player) {
            if ($player['user_id'] === $userId) {
                return $seat;
            }
        }

        return null;
    }
}
