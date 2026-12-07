<?php

namespace App\Multiplayer\Games;

use App\Multiplayer\Contracts\MultiplayerGame;
use App\Multiplayer\GameRuleException;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Aya Jibo: on the eve of Meskel the village gets ready, but one or two of the
 * villagers are secretly hyenas (jibo). A real-time social-deduction game for
 * 2 to 8 people; empty seats are filled by computer villagers so a game always
 * has at least six.
 *
 * Playing: everyone walks around the village map (tap a place, you walk the
 * path there). Villagers do their chores at the places on their list. A hyena
 * can pounce on a villager standing at the same place. You only see who is at
 * your own place, so nobody else knows what happened at the river.
 * Anyone who finds a body reports it, or anyone at the Demera can ring the
 * bell once: the village meets, talks, and votes someone out (or skips).
 * The taken become ghosts: unseen, they can still finish their chores.
 *
 * The hyenas can also set a place on fire: someone has to run there and put it
 * out, or the village loses some of its chores. A body found comes with a
 * clue, a thread of cloth in someone's colour (usually the hyena's).
 *
 * Villagers win by finishing every chore (the Demera is raised) or voting out
 * every hyena. Hyenas win when they match the villagers left, or when night
 * falls before the Demera is ready.
 *
 * Everything secret (roles, who is alive, where people are, bodies) lives under
 * _secret; view() hands each player only what they could see from where they
 * stand. Computer villagers act on a schedule, worked out lazily by tick().
 */
class AyaJibo implements MultiplayerGame
{
    /** Playing time before nightfall, paused during meetings. */
    public const PLAY_SECONDS = 360;
    public const MEETING = 60;
    public const VERDICT = 6;
    public const MIN_TABLE = 6;
    public const TASKS_EACH = 5;

    /** Map units per second along a path. */
    public const SPEED = 95;
    /** A chore takes this long at its place before it counts. */
    public const TASK_MS = 2500;
    public const BOT_TASK_MS = 6000;
    public const COOLDOWN_MS = 22000;
    public const FIRST_COOLDOWN_MS = 12000;
    /** The bell cannot be rung this soon after the village scatters. */
    public const BELL_AFTER_MS = 15000;

    /** A fire burns this long before it costs the village chores. */
    public const FIRE_MS = 35000;
    /** The hyenas' first fire, and the wait between fires (from when one starts). */
    public const FIRST_FIRE_MS = 30000;
    public const FIRE_EVERY_MS = 70000;
    /** Share of all chores lost when a fire burns out. */
    public const FIRE_LOSS = 0.2;
    /** How often a clue points at the true hyena. */
    public const CLUE_TRUE_PERCENT = 70;

    /** Seat colours, as the clue names them (the same order the artwork uses). */
    public const CLOTH = ['red', 'gold', 'green', 'blue', 'purple', 'pink', 'teal', 'brown'];

    public const CHAT_MAX = 160;
    public const CHAT_KEEP = 80;
    public const CHAT_GAP_MS = 1500;

    public const VILLAGER = 'villager';
    public const HYENA = 'hyena';

    /** Where the places stand on the map (a 360 × 460 board), the Demera in the middle. */
    public const PLACES = [
        'bonfire' => [180, 230],
        'well' => [72, 88],
        'coffee' => [288, 88],
        'river' => [56, 252],
        'market' => [304, 252],
        'mill' => [86, 402],
        'granary' => [274, 402],
    ];

    /** The paths: spokes from the Demera, and a ring road round the village. */
    public const PATHS = [
        ['bonfire', 'well'], ['bonfire', 'coffee'], ['bonfire', 'river'],
        ['bonfire', 'market'], ['bonfire', 'mill'], ['bonfire', 'granary'],
        ['well', 'coffee'], ['coffee', 'market'], ['market', 'granary'],
        ['granary', 'mill'], ['mill', 'river'], ['river', 'well'],
    ];

    /** The chore done at each place. */
    public const CHORES = [
        'well' => 'water', 'river' => 'wash', 'mill' => 'grind', 'coffee' => 'roast',
        'granary' => 'grain', 'market' => 'spice', 'bonfire' => 'sticks',
    ];

    private const BOT_NAMES = ['Abebe', 'Almaz', 'Bekele', 'Tigist', 'Kebede', 'Mulu', 'Dawit', 'Hirut'];

    /** Words never shown in the village chat (matched as whole words, any case). */
    private const BLOCKED = [
        'fuck', 'fucking', 'shit', 'bitch', 'cunt', 'dick', 'pussy', 'whore', 'slut', 'bastard', 'asshole',
        'nigga', 'nigger', 'faggot', 'retard', 'motherfucker',
        'ሸርሙጣ', 'ዲቃላ', 'ቂጥ', 'ብልግና', 'ሴሰኛ', 'ደደብ', 'ውሻ',
    ];

    /** Words that make a chat line an accusation, for the computer villagers' votes. */
    private const ACCUSATION = '/hyena|jibo|\bjib\b|vote|sus|liar|lying|\blie|kick|saw|took|\btake|killed|ጅብ|ዋሸ|ውሸ|አስወጡ|ድምፅ|ወሰደ|አየሁ/iu';

    /** What the controller should tell the other phones, gathered during one call. */
    private array|string|null $announce = null;

    public static function slug(): string
    {
        return 'aya-jibo';
    }

    public function minPlayers(): int
    {
        return 2;
    }

    public function maxPlayers(): int
    {
        return 8;
    }

    // ------------------------------------------------------------- start

    public function start(array $players, CarbonInterface $now, array $options = []): array
    {
        $t = $this->ms($now);
        $seated = array_map(fn ($player) => [
            'user_id' => (int) $player['user_id'],
            'username' => $player['username'],
            'bot' => false,
        ], array_values($players));

        // Fill the table with computer villagers.
        $taken = array_column($seated, 'username');
        $botNames = array_values(array_filter(self::BOT_NAMES, fn ($name) => !in_array($name, $taken, true)));
        for ($i = 0; count($seated) < self::MIN_TABLE; $i++) {
            $seated[] = ['user_id' => -($i + 1), 'username' => $botNames[$i] ?? 'Villager ' . ($i + 1), 'bot' => true];
        }

        // One hyena, two from seven players.
        $hyenas = count($seated) >= 7 ? 2 : 1;
        $order = range(0, count($seated) - 1);
        shuffle($order);
        $roles = [];
        foreach ($order as $position => $seat) {
            $roles[$seated[$seat]['user_id']] = $position < $hyenas ? self::HYENA : self::VILLAGER;
        }

        $colours = range(0, 7);
        shuffle($colours);

        $tasks = [];
        $alive = [];
        $bots = [];
        foreach ($seated as $player) {
            $id = $player['user_id'];
            $alive[$id] = true;
            $places = array_keys(self::PLACES);
            shuffle($places);
            $tasks[$id] = array_map(fn ($place) => ['place' => $place, 'kind' => self::CHORES[$place], 'done' => false], array_slice($places, 0, self::TASKS_EACH));
            if ($player['bot']) {
                $bots[$id] = ['next' => $t, 'working' => null, 'flee' => false];
            }
        }

        $state = [
            'game' => self::slug(),
            'phase' => 'playing',
            'round' => 0,
            'map' => ['places' => self::PLACES, 'paths' => self::PATHS],
            'players' => array_map(fn ($player, $seat) => $player + [
                'colour' => $colours[$seat],
                'out' => false,
                // Public only once the village knows: found at a meeting, or voted out.
                'fallen_round' => null,
                'ejected_round' => null,
                'was_hyena' => null,
            ], $seated, array_keys($seated)),
            'hyena_count' => $hyenas,
            'tasks' => ['done' => 0, 'total' => (count($seated) - $hyenas) * self::TASKS_EACH],
            'meeting' => null,
            'verdict' => null,
            'chat' => [],
            'voted' => [],
            'bells_used' => [],
            'play_left_ms' => self::PLAY_SECONDS * 1000,
            'play_total_ms' => self::PLAY_SECONDS * 1000,
            // A fire the hyenas started: where, and when it burns out.
            'fire' => null,
            // The last fire that burned out, for the story.
            'burned' => null,
            'winner_team' => null,
            'end_reason' => null,
            'roles' => null,
            '_secret' => [
                'roles' => $roles,
                'alive' => $alive,
                'pos' => [],
                'tasks' => $tasks,
                'cooldown' => [],
                'bots' => $bots,
                'bodies' => [],
                'kills' => [],
                'witnessed' => [],
                'left' => [],
                'fire_ready' => 0,
                'votes' => [],
                'chat_ids' => 0,
                'last_said' => [],
            ],
        ];

        return $this->resumePlay($state, $t);
    }

    // ------------------------------------------------------------- moves

    public function act(array $state, int $userId, string $action, array $payload, CarbonInterface $now): array
    {
        $this->announce = null;
        $t = $this->ms($now);
        $state = $this->advance($state, $t);
        $seat = $this->seat($state, $userId);

        if ($seat === null || $state['players'][$seat]['out']) {
            throw new GameRuleException('You are not playing in this game.');
        }
        if ($state['phase'] === 'finished') {
            throw new GameRuleException('The game is over.');
        }

        $state = match ($action) {
            'move' => $this->move($state, $userId, $payload, $t),
            'task' => $this->task($state, $userId, $payload, $t),
            'pounce' => $this->pounce($state, $userId, $payload, $t),
            'sabotage' => $this->sabotage($state, $userId, $t),
            'douse' => $this->douse($state, $userId, $t),
            'report' => $this->report($state, $userId, $t),
            'bell' => $this->bell($state, $userId, $t),
            'say' => $this->say($state, $userId, $payload, $t),
            'vote' => $this->vote($state, $userId, $payload, $t),
            default => throw new GameRuleException('Unknown action.'),
        };

        return $this->attach($state);
    }

    /** Walk to a place. The living are seen on the way; ghosts walk unseen. */
    private function move(array $state, int $userId, array $payload, int $t): array
    {
        $this->mustBePlaying($state);
        $to = $payload['place'] ?? null;
        if (!is_string($to) || !isset(self::PLACES[$to])) {
            throw new GameRuleException('Choose a place in the village.');
        }
        if (!$this->arrived($state, $userId, $t)) {
            throw new GameRuleException('You are still walking.');
        }
        $from = $state['_secret']['pos'][$userId]['place'];
        if ($from === $to) {
            throw new GameRuleException('You are already here.');
        }

        $state = $this->walk($state, $userId, $to, $t);
        if ($this->isAlive($state, $userId)) {
            $this->tell([$from, $to]);
        }

        return $state;
    }

    private function task(array $state, int $userId, array $payload, int $t): array
    {
        $this->mustBePlaying($state);
        if ($this->role($state, $userId) === self::HYENA) {
            throw new GameRuleException('Hyenas only pretend to do chores.');
        }

        $index = $payload['index'] ?? null;
        $task = is_int($index) ? ($state['_secret']['tasks'][$userId][$index] ?? null) : null;
        if (!$task || $task['done']) {
            throw new GameRuleException('That chore is not on your list.');
        }

        $pos = $state['_secret']['pos'][$userId];
        if ($pos['place'] !== $task['place'] || $pos['arrive'] > $t) {
            throw new GameRuleException('Go to the place first.');
        }
        if ($pos['arrive'] + self::TASK_MS > $t) {
            throw new GameRuleException('Finish the chore first.');
        }

        return $this->completeTask($state, $userId, $index);
    }

    /** A hyena takes a villager at the same place. Anyone else there sees it. */
    private function pounce(array $state, int $userId, array $payload, int $t): array
    {
        $this->mustBePlaying($state);
        if ($this->role($state, $userId) !== self::HYENA || !$this->isAlive($state, $userId)) {
            throw new GameRuleException('Only a hyena can pounce.');
        }
        if (($state['_secret']['cooldown'][$userId] ?? 0) > $t) {
            throw new GameRuleException('Not yet. Wait for your next chance.');
        }

        $target = (int) ($payload['target'] ?? 0);
        $place = $state['_secret']['pos'][$userId]['place'];
        if (!$this->arrived($state, $userId, $t)
            || !$this->isAlive($state, $target)
            || $this->role($state, $target) === self::HYENA
            || ($state['_secret']['pos'][$target]['place'] ?? null) !== $place
            || !$this->arrived($state, $target, $t)) {
            throw new GameRuleException('They are not here.');
        }

        $state = $this->kill($state, $userId, $target, $t);
        $this->tell([$place]);

        return $this->checkEnd($state) ?? $state;
    }

    private function report(array $state, int $userId, int $t): array
    {
        $this->mustBePlaying($state);
        $body = $this->bodyHere($state, $userId, $t);
        if (!$this->isAlive($state, $userId) || $body === null) {
            throw new GameRuleException('There is nothing to report here.');
        }

        return $this->beginMeeting($state, 'body', $userId, $body, $t);
    }

    /** A hyena sets a place on fire to scatter the village. */
    private function sabotage(array $state, int $userId, int $t): array
    {
        $this->mustBePlaying($state);
        if ($this->role($state, $userId) !== self::HYENA || !$this->isAlive($state, $userId)) {
            throw new GameRuleException('Only a hyena can do that.');
        }
        if ($state['fire'] !== null || $state['_secret']['fire_ready'] > $t) {
            throw new GameRuleException('Not yet.');
        }

        return $this->startFire($state, $t);
    }

    /** A living villager at the burning place puts the fire out. */
    private function douse(array $state, int $userId, int $t): array
    {
        $this->mustBePlaying($state);
        $fire = $state['fire'];
        $pos = $state['_secret']['pos'][$userId];
        if ($fire === null || !$this->isAlive($state, $userId) || $this->role($state, $userId) === self::HYENA
            || $pos['place'] !== $fire['place'] || $pos['arrive'] > $t) {
            throw new GameRuleException('There is no fire to put out here.');
        }

        return $this->putOut($state, $userId);
    }

    /** The bell at the Demera calls everyone together, once per person. */
    private function bell(array $state, int $userId, int $t): array
    {
        $this->mustBePlaying($state);
        $pos = $state['_secret']['pos'][$userId];
        if (!$this->isAlive($state, $userId) || $pos['place'] !== 'bonfire' || $pos['arrive'] > $t) {
            throw new GameRuleException('Ring the bell at the Demera.');
        }
        if (in_array($userId, $state['bells_used'], true)) {
            throw new GameRuleException('You have rung the bell already.');
        }
        if ($state['fire'] !== null) {
            throw new GameRuleException('Put the fire out first.');
        }
        if ($t - $this->startedMs($state) < self::BELL_AFTER_MS) {
            throw new GameRuleException('Give the village a moment first.');
        }

        $state['bells_used'][] = $userId;

        return $this->beginMeeting($state, 'bell', $userId, null, $t);
    }

    private function say(array $state, int $userId, array $payload, int $t): array
    {
        if ($state['phase'] !== 'meeting') {
            throw new GameRuleException('Talk at the village meeting.');
        }
        if (!$this->isAlive($state, $userId)) {
            throw new GameRuleException('Ghosts cannot speak at the meeting.');
        }

        $text = trim(preg_replace('/\s+/u', ' ', (string) ($payload['text'] ?? '')));
        if ($text === '') {
            throw new GameRuleException('Write something first.');
        }
        if (mb_strlen($text) > self::CHAT_MAX) {
            throw new GameRuleException('Keep it under ' . self::CHAT_MAX . ' characters.');
        }
        if ($t - ($state['_secret']['last_said'][$userId] ?? 0) < self::CHAT_GAP_MS) {
            throw new GameRuleException('Slow down a little.');
        }
        $state['_secret']['last_said'][$userId] = $t;
        $this->tell('all');

        return $this->post($state, $userId, $text, $t);
    }

    private function vote(array $state, int $userId, array $payload, int $t): array
    {
        if ($state['phase'] !== 'meeting') {
            throw new GameRuleException('Voting happens at the meeting.');
        }
        if (!$this->isAlive($state, $userId)) {
            throw new GameRuleException('Ghosts cannot vote.');
        }
        if (in_array($userId, $state['voted'], true)) {
            throw new GameRuleException('You have already voted.');
        }

        $target = $payload['target'] ?? null;
        if ($target !== 'skip') {
            $target = (int) $target;
            if ($this->seat($state, $target) === null || !$this->isAlive($state, $target)) {
                throw new GameRuleException('Vote for someone still in the village, or skip.');
            }
        }

        $state['_secret']['votes'][$userId] = $target;
        $state['voted'][] = $userId;
        $this->tell('all');

        return $this->everyoneVoted($state) ? $this->countVotes($state, $t) : $state;
    }

    // -------------------------------------------------------------- clock

    public function tick(array $state, CarbonInterface $now): array
    {
        $this->announce = null;
        $after = $this->advance($state, $this->ms($now));

        return $after === $state ? $state : $this->attach($after);
    }

    /**
     * Bring the game up to time $t: the computer villagers' plans in the order
     * they fall due, and any phase whose time has run out.
     */
    private function advance(array $state, int $t): array
    {
        for ($guard = 0; $guard < 600; $guard++) {
            if ($state['phase'] === 'finished') {
                break;
            }
            $deadline = $this->deadlineMs($state);

            if ($state['phase'] === 'playing') {
                [$botId, $due] = $this->nextBot($state);
                $burns = $state['fire']['ends_at'] ?? PHP_INT_MAX;
                if (min($due, $deadline, $burns) > $t) {
                    break;
                }
                if ($deadline <= min($due, $burns)) {
                    $this->tell('all');
                    $state = $this->finish($state, self::HYENA, 'night');
                    continue;
                }
                if ($burns <= $due) {
                    $state = $this->burnOut($state, $burns);
                    continue;
                }
                $state = $this->botTurn($state, $botId, $due);
                continue;
            }

            if ($deadline > $t) {
                break;
            }
            $this->tell('all');
            $state = match ($state['phase']) {
                'meeting' => $this->countVotes($state, $deadline),
                'verdict' => $this->checkEnd($state) ?? $this->resumePlay($state, $deadline),
            };
        }

        return $state;
    }

    public function forfeit(array $state, int $userId, CarbonInterface $now): array
    {
        $this->announce = null;
        $seat = $this->seat($state, $userId);
        if ($seat === null || $state['phase'] === 'finished') {
            return $state;
        }

        $t = $this->ms($now);
        $state = $this->advance($state, $t);
        if ($state['phase'] === 'finished') {
            return $this->attach($state);
        }
        $this->tell('all');

        $state['players'][$seat]['out'] = true;
        $state['_secret']['alive'][$userId] = false;
        // Their chores leave with them.
        if ($this->role($state, $userId) !== self::HYENA) {
            $left = count(array_filter($state['_secret']['tasks'][$userId] ?? [], fn ($task) => !$task['done']));
            $state['tasks']['total'] -= $left;
            $state['_secret']['tasks'][$userId] = array_values(array_filter($state['_secret']['tasks'][$userId] ?? [], fn ($task) => $task['done']));
        }

        if (array_filter($state['players'], fn ($player) => !$player['bot'] && !$player['out']) === []) {
            return $this->attach($this->finish($state, null, 'empty'));
        }

        $state = $this->checkEnd($state) ?? ($state['phase'] === 'meeting' && $this->everyoneVoted($state)
            ? $this->countVotes($state, $t)
            : $state);

        return $this->attach($state);
    }

    // ------------------------------------------------------------- phases

    /** Everyone gathers at the Demera, then scatters to their chores. */
    private function resumePlay(array $state, int $t): array
    {
        $state['phase'] = 'playing';
        $state['meeting'] = null;
        $state['verdict'] = null;
        $state['voted'] = [];
        $state['_secret']['votes'] = [];
        $state['_secret']['bodies'] = [];
        $state['fire'] = null;
        $state['_secret']['fire_ready'] = $t + self::FIRST_FIRE_MS;

        foreach ($state['players'] as $player) {
            $id = $player['user_id'];
            $state['_secret']['pos'][$id] = ['place' => 'bonfire', 'path' => ['bonfire'], 'depart' => $t, 'arrive' => $t];
            if ($this->role($state, $id) === self::HYENA) {
                $state['_secret']['cooldown'][$id] = $t + self::FIRST_COOLDOWN_MS;
            }
            if ($player['bot']) {
                $state['_secret']['bots'][$id] = ['next' => $t + random_int(1200, 3500), 'working' => null, 'flee' => false, 'fire' => false];
            }
        }

        $state['deadline'] = $this->iso($t + $state['play_left_ms']);
        $state['phase_started_at'] = $this->iso($t);
        // The clock bar shows the whole night, so it reads as time to dawn.
        $state['phase_seconds'] = self::PLAY_SECONDS;

        return $state;
    }

    /** A body found or the bell rung: the village meets. Every death so far comes out. */
    private function beginMeeting(array $state, string $reason, int $callerId, ?array $body, int $t): array
    {
        $this->tell('all');
        $state['play_left_ms'] = max(0, $this->deadlineMs($state) - $t);
        $state['round']++;
        $state['phase'] = 'meeting';
        $state['verdict'] = null;
        $state['voted'] = [];
        $state['_secret']['votes'] = [];

        $fallen = [];
        foreach ($state['players'] as $seat => $player) {
            if (!$this->isAlive($state, $player['user_id']) && !$player['out'] && $player['fallen_round'] === null && $player['ejected_round'] === null) {
                $state['players'][$seat]['fallen_round'] = $state['round'];
                $fallen[] = $player['user_id'];
            }
        }

        $state['meeting'] = [
            'round' => $state['round'],
            'reason' => $reason,
            'caller' => $callerId,
            'victim' => $body['user_id'] ?? null,
            'place' => $body['place'] ?? 'bonfire',
            'fallen' => $fallen,
            // A thread of cloth by the body: whose colour?
            'clue' => $body ? $this->clue($state, $body['user_id']) : null,
        ];
        // A meeting puts any fire out (the whole village comes running).
        $state['fire'] = null;

        // What the computer villagers saw since the last meeting.
        $state['_secret']['witnessed'] = [];
        foreach ($state['_secret']['kills'] as $kill) {
            foreach ($kill['witnesses'] as $witness) {
                $state['_secret']['witnessed'][$witness] = $kill;
            }
        }
        $state['_secret']['kills'] = [];
        $state['_secret']['bodies'] = [];

        $state['phase_started_at'] = $this->iso($t);
        $state['deadline'] = $this->iso($t + self::MEETING * 1000);
        $state['phase_seconds'] = self::MEETING;

        // Computer villagers speak first: what they found, what they saw, where they were.
        foreach ($state['players'] as $player) {
            if ($player['bot'] && $this->isAlive($state, $player['user_id'])) {
                $state = $this->post($state, $player['user_id'], $this->botLine($state, $player['user_id']), $t);
            }
        }

        return $state;
    }

    private function countVotes(array $state, int $t): array
    {
        $this->tell('all');

        foreach ($state['players'] as $player) {
            $id = $player['user_id'];
            if ($player['bot'] && $this->isAlive($state, $id) && !in_array($id, $state['voted'], true)) {
                $state['_secret']['votes'][$id] = $this->botVote($state, $id);
                $state['voted'][] = $id;
            }
        }

        $tally = ['skip' => 0];
        foreach ($state['_secret']['votes'] as $target) {
            $key = $target === 'skip' ? 'skip' : (string) $target;
            $tally[$key] = ($tally[$key] ?? 0) + 1;
        }

        // Out goes the one with the most votes, if more than skipped and not tied.
        $ejected = null;
        $counts = $tally;
        unset($counts['skip']);
        if ($counts !== []) {
            arsort($counts);
            $values = array_values($counts);
            if ($values[0] > $tally['skip'] && ($values[1] ?? -1) < $values[0]) {
                $ejected = (int) array_key_first($counts);
            }
        }

        $wasHyena = null;
        if ($ejected !== null) {
            $seat = $this->seat($state, $ejected);
            $state['_secret']['alive'][$ejected] = false;
            $wasHyena = $this->role($state, $ejected) === self::HYENA;
            $state['players'][$seat]['ejected_round'] = $state['round'];
            $state['players'][$seat]['was_hyena'] = $wasHyena;
        }

        $state['phase'] = 'verdict';
        $state['verdict'] = [
            'round' => $state['round'],
            'ejected' => $ejected,
            'was_hyena' => $wasHyena,
            'tally' => $tally,
            'votes' => $state['_secret']['votes'],
        ];
        $state['phase_started_at'] = $this->iso($t);
        $state['deadline'] = $this->iso($t + self::VERDICT * 1000);
        $state['phase_seconds'] = self::VERDICT;

        return $state;
    }

    /** The finished state when a side has won, else null. */
    private function checkEnd(array $state): ?array
    {
        $hyenas = 0;
        $villagers = 0;
        foreach ($state['players'] as $player) {
            if ($player['out'] || !$this->isAlive($state, $player['user_id'])) {
                continue;
            }
            $this->role($state, $player['user_id']) === self::HYENA ? $hyenas++ : $villagers++;
        }

        $end = match (true) {
            $hyenas === 0 => [self::VILLAGER, 'caught'],
            $state['tasks']['total'] > 0 && $state['tasks']['done'] >= $state['tasks']['total'] => [self::VILLAGER, 'chores'],
            $hyenas >= $villagers => [self::HYENA, 'hunted'],
            default => null,
        };

        if ($end === null) {
            return null;
        }
        $this->tell('all');

        return $this->finish($state, ...$end);
    }

    private function finish(array $state, ?string $team, string $why): array
    {
        $state['phase'] = 'finished';
        $state['deadline'] = null;
        $state['winner_team'] = $team === null ? null : ($team === self::HYENA ? 'hyenas' : 'villagers');
        $state['end_reason'] = $why;
        // Everyone sees every role, and every fate, once it is over.
        $state['roles'] = $state['_secret']['roles'];
        foreach ($state['players'] as $seat => $player) {
            if (!$this->isAlive($state, $player['user_id']) && !$player['out'] && $player['fallen_round'] === null && $player['ejected_round'] === null) {
                $state['players'][$seat]['fallen_round'] = $state['round'] + 1;
            }
        }

        return $state;
    }

    // ------------------------------------------------------- what happens

    private function kill(array $state, int $killerId, int $victimId, int $t): array
    {
        $place = $state['_secret']['pos'][$killerId]['place'];
        $witnesses = array_values(array_filter(
            $this->standingAt($state, $place, $t),
            fn ($id) => $id !== $killerId && $id !== $victimId && $this->role($state, $id) !== self::HYENA,
        ));

        $state['_secret']['alive'][$victimId] = false;
        $state['_secret']['bodies'][] = ['user_id' => $victimId, 'place' => $place, 'at' => $t];
        // Everyone who was at the place in the last minute, for the clue.
        $nearby = $this->standingAt($state, $place, $t);
        foreach ($state['_secret']['left'] as $left) {
            if ($left['place'] === $place && $left['at'] >= $t - 60000) {
                $nearby[] = $left['user_id'];
            }
        }
        $nearby = array_values(array_unique(array_filter($nearby, fn ($id) => $id !== $killerId && $id !== $victimId)));
        $state['_secret']['kills'][] = ['killer' => $killerId, 'victim' => $victimId, 'place' => $place, 'at' => $t, 'witnesses' => $witnesses, 'nearby' => $nearby];
        $state['_secret']['cooldown'][$killerId] = $t + self::COOLDOWN_MS;
        // A taken computer villager drops whatever it was doing.
        if (isset($state['_secret']['bots'][$victimId])) {
            $state['_secret']['bots'][$victimId]['working'] = null;
        }

        return $state;
    }

    /** A place catches fire; the nearest computer villager is sent to it. */
    private function startFire(array $state, int $t): array
    {
        $this->tell('all');
        $places = array_values(array_diff(array_keys(self::PLACES), ['bonfire']));
        $place = $places[random_int(0, count($places) - 1)];
        $state['fire'] = ['place' => $place, 'started_at' => $t, 'ends_at' => $t + self::FIRE_MS];
        $state['burned'] = null;
        $state['_secret']['fire_ready'] = $t + self::FIRE_EVERY_MS;

        $nearest = null;
        foreach ($state['_secret']['bots'] as $id => $bot) {
            $id = (int) $id;
            if (!$this->isAlive($state, $id) || $this->role($state, $id) === self::HYENA) {
                continue;
            }
            $distance = count(self::route($state['_secret']['pos'][$id]['place'], $place));
            if ($nearest === null || $distance < $nearest[1]) {
                $nearest = [$id, $distance];
            }
        }
        if ($nearest !== null) {
            $state['_secret']['bots'][$nearest[0]]['fire'] = true;
            $state['_secret']['bots'][$nearest[0]]['next'] = $t + random_int(1500, 3500);
        }

        return $state;
    }

    private function putOut(array $state, int $userId): array
    {
        $this->tell('all');
        $state['fire'] = null;
        foreach (array_keys($state['_secret']['bots']) as $id) {
            $state['_secret']['bots'][$id]['fire'] = false;
        }

        return $state;
    }

    /** Nobody came: the fire burns out and takes some of the chores with it. */
    private function burnOut(array $state, int $t): array
    {
        $this->tell('all');
        $lost = (int) ceil($state['tasks']['total'] * self::FIRE_LOSS);
        $state['burned'] = ['place' => $state['fire']['place'], 'lost' => min($lost, $state['tasks']['done']), 'at' => $t];
        $state['tasks']['done'] = max(0, $state['tasks']['done'] - $lost);
        $state['fire'] = null;
        foreach (array_keys($state['_secret']['bots']) as $id) {
            $state['_secret']['bots'][$id]['fire'] = false;
        }

        return $state;
    }

    /** The colour of the thread found by a body: usually the hyena's, sometimes a passer-by's. */
    private function clue(array $state, int $victimId): ?int
    {
        foreach (array_reverse($state['_secret']['kills']) as $kill) {
            if ($kill['victim'] !== $victimId) {
                continue;
            }
            $nearby = $kill['nearby'] ?? [];
            $who = $nearby && random_int(1, 100) > self::CLUE_TRUE_PERCENT
                ? $nearby[random_int(0, count($nearby) - 1)]
                : $kill['killer'];

            return $state['players'][$this->seat($state, $who)]['colour'];
        }

        return null;
    }

    private function completeTask(array $state, int $userId, int $index): array
    {
        $state['_secret']['tasks'][$userId][$index]['done'] = true;
        $state['tasks']['done'] = min($state['tasks']['total'], $state['tasks']['done'] + 1);

        return $this->checkEnd($state) ?? $state;
    }

    // ---------------------------------------------------------- the bots

    /** The computer villager whose plan falls due first. */
    private function nextBot(array $state): array
    {
        $best = [null, PHP_INT_MAX];
        foreach ($state['_secret']['bots'] as $id => $bot) {
            $id = (int) $id;
            $seat = $this->seat($state, $id);
            // A taken hyena does nothing more; a taken villager keeps at its chores as a ghost.
            if ($seat === null || $state['players'][$seat]['out']) {
                continue;
            }
            if (!$this->isAlive($state, $id) && $this->role($state, $id) === self::HYENA) {
                continue;
            }
            if ($bot['next'] < $best[1]) {
                $best = [$id, $bot['next']];
            }
        }

        return $best;
    }

    private function botTurn(array $state, int $botId, int $at): array
    {
        $bot = $state['_secret']['bots'][$botId];
        $pos = $state['_secret']['pos'][$botId];
        if ($pos['arrive'] > $at) {
            $state['_secret']['bots'][$botId]['next'] = $pos['arrive'] + 400;

            return $state;
        }

        $place = $pos['place'];

        if ($this->role($state, $botId) === self::HYENA) {
            return $this->hyenaTurn($state, $botId, $bot, $place, $at);
        }

        // A living villager who finds a body calls the village.
        if ($this->isAlive($state, $botId) && ($body = $this->bodyAt($state, $place)) !== null) {
            return $this->beginMeeting($state, 'body', $botId, $body, $at);
        }

        // The one sent to the fire runs there and puts it out.
        if (!empty($bot['fire']) && $state['fire'] !== null && $this->isAlive($state, $botId)) {
            $state['_secret']['bots'][$botId]['working'] = null;
            if ($place === $state['fire']['place']) {
                $state['_secret']['bots'][$botId]['fire'] = false;
                $state['_secret']['bots'][$botId]['next'] = $at + random_int(3000, 7000);

                return $this->putOut($state, $botId);
            }
            $state = $this->walk($state, $botId, $state['fire']['place'], $at);
            $state['_secret']['bots'][$botId]['next'] = $state['_secret']['pos'][$botId]['arrive'] + random_int(1200, 2600);

            return $state;
        }

        $index = null;
        foreach ($state['_secret']['tasks'][$botId] ?? [] as $i => $task) {
            if (!$task['done'] && $task['place'] === $place) {
                $index = $i;
                break;
            }
        }

        if ($index !== null) {
            if ($bot['working'] === null) {
                $state['_secret']['bots'][$botId]['working'] = $at;
                $state['_secret']['bots'][$botId]['next'] = $at + self::BOT_TASK_MS;

                return $state;
            }
            $state['_secret']['bots'][$botId]['working'] = null;
            $state['_secret']['bots'][$botId]['next'] = $at + random_int(4000, 11000);

            return $this->completeTask($state, $botId, $index);
        }

        // Off to the next chore, or a stroll when they are all done.
        $todo = array_values(array_unique(array_column(array_filter($state['_secret']['tasks'][$botId] ?? [], fn ($task) => !$task['done']), 'place')));
        $to = $todo ? $todo[random_int(0, count($todo) - 1)] : $this->anyPlaceBut($place);
        $state = $this->walk($state, $botId, $to, $at);
        $state['_secret']['bots'][$botId]['next'] = $state['_secret']['pos'][$botId]['arrive'] + ($todo ? random_int(400, 1400) : random_int(5000, 12000));

        return $state;
    }

    private function hyenaTurn(array $state, int $botId, array $bot, string $place, int $at): array
    {
        if ($bot['flee']) {
            $state = $this->walk($state, $botId, $this->anyPlaceBut($place), $at);
            $state['_secret']['bots'][$botId]['flee'] = false;
            $state['_secret']['bots'][$botId]['next'] = $state['_secret']['pos'][$botId]['arrive'] + random_int(1500, 3500);

            return $state;
        }

        // Pounce only on someone alone with it: no witnesses.
        if (($state['_secret']['cooldown'][$botId] ?? 0) <= $at) {
            $here = array_values(array_filter($this->standingAt($state, $place, $at), fn ($id) => $id !== $botId && $this->role($state, $id) !== self::HYENA));
            if (count($here) === 1) {
                $state = $this->kill($state, $botId, $here[0], $at);
                $state['_secret']['bots'][$botId]['flee'] = true;
                $state['_secret']['bots'][$botId]['next'] = $at + 900;

                return $state;
            }
        }

        // Now and then, start a fire to scatter the village.
        if ($state['fire'] === null && $state['_secret']['fire_ready'] <= $at && random_int(1, 100) <= 30) {
            $state = $this->startFire($state, $at);
            $state['_secret']['bots'][$botId]['next'] = $at + random_int(2000, 4000);

            return $state;
        }

        // Linger as if doing a chore, or go where a villager is.
        if (random_int(1, 100) <= 35) {
            $state['_secret']['bots'][$botId]['next'] = $at + random_int(3000, 6500);

            return $state;
        }

        $prey = [];
        foreach ($state['players'] as $player) {
            $id = $player['user_id'];
            if (!$player['out'] && $this->isAlive($state, $id) && $this->role($state, $id) !== self::HYENA && $state['_secret']['pos'][$id]['place'] !== $place) {
                $prey[] = $state['_secret']['pos'][$id]['place'];
            }
        }
        $to = $prey && random_int(1, 100) <= 60 ? $prey[random_int(0, count($prey) - 1)] : $this->anyPlaceBut($place);
        $state = $this->walk($state, $botId, $to, $at);
        $state['_secret']['bots'][$botId]['next'] = $state['_secret']['pos'][$botId]['arrive'] + random_int(1500, 3500);

        return $state;
    }

    /** What a computer villager says when the meeting opens. */
    private function botLine(array $state, int $botId): string
    {
        $meeting = $state['meeting'];

        if ($meeting['caller'] === $botId && $meeting['victim'] !== null) {
            $clue = $meeting['clue'] !== null ? ' There was a ' . self::CLOTH[$meeting['clue']] . ' thread by the body.' : '';

            return 'I found ' . $this->name($state, $meeting['victim']) . ' at the ' . $this->placeName($meeting['place']) . '!' . $clue;
        }

        if ($this->role($state, $botId) !== self::HYENA && isset($state['_secret']['witnessed'][$botId])) {
            $kill = $state['_secret']['witnessed'][$botId];

            return 'I saw ' . $this->name($state, $kill['killer']) . ' take ' . $this->name($state, $kill['victim']) . ' at the ' . $this->placeName($kill['place']) . '!';
        }

        $place = $state['_secret']['pos'][$botId]['place'];
        $with = array_values(array_filter($this->standingAt($state, $place, PHP_INT_MAX), fn ($id) => $id !== $botId));
        if ($this->role($state, $botId) === self::HYENA) {
            // A hyena names somewhere else, and claims to have been alone there.
            $place = $this->anyPlaceBut($place);
            $with = [];
        }
        $names = array_map(fn ($id) => $this->name($state, $id), $with);

        $after = ['', '', ' Doing my chores.', ' Nothing strange there.', ' Who was alone?'][random_int(0, 4)];

        return ($names === []
            ? 'I was alone at the ' . $this->placeName($place) . '.'
            : 'I was at the ' . $this->placeName($place) . ' with ' . $this->listNames($names) . '.') . $after;
    }

    /**
     * A witness votes for the hyena it saw. Otherwise follow the meeting:
     * whoever was accused (in words or in votes already cast) at least twice.
     */
    private function botVote(array $state, int $botId): int|string
    {
        $role = $this->role($state, $botId);
        $seen = $state['_secret']['witnessed'][$botId]['killer'] ?? null;
        if ($role !== self::HYENA && $seen !== null && $this->isAlive($state, $seen)) {
            return $seen;
        }

        $mentions = [];
        foreach ($state['chat'] as $message) {
            if ($message['round'] !== $state['round'] || $message['user_id'] === $botId || !preg_match(self::ACCUSATION, $message['text'])) {
                continue;
            }
            foreach ($state['players'] as $player) {
                $id = $player['user_id'];
                if ($id === $botId || !$this->isAlive($state, $id)) {
                    continue;
                }
                if (mb_stripos($message['text'], $player['username']) !== false) {
                    $mentions[$id] = ($mentions[$id] ?? 0) + 1;
                }
            }
        }

        foreach ($state['_secret']['votes'] as $voter => $target) {
            if ($target !== 'skip' && (int) $voter > 0 && (int) $target !== $botId) {
                $mentions[(int) $target] = ($mentions[(int) $target] ?? 0) + 1;
            }
        }

        // The thread by the body points at someone.
        $clue = $state['meeting']['clue'] ?? null;
        if ($clue !== null) {
            foreach ($state['players'] as $player) {
                if ($player['colour'] === $clue && $player['user_id'] !== $botId && $this->isAlive($state, $player['user_id'])) {
                    $mentions[$player['user_id']] = ($mentions[$player['user_id']] ?? 0) + 1;
                }
            }
        }

        if ($role === self::HYENA) {
            $mentions = array_filter($mentions, fn ($count, $id) => $this->role($state, $id) !== self::HYENA, ARRAY_FILTER_USE_BOTH);
        }

        arsort($mentions);
        $top = array_key_first($mentions);

        return $top !== null && $mentions[$top] >= 2 ? (int) $top : 'skip';
    }

    // ------------------------------------------------------------- views

    public function view(array $state, int $userId): array
    {
        $t = $this->ms(Carbon::now());
        $view = $state;
        unset($view['_secret'], $view['_announce']);

        $role = $state['_secret']['roles'][$userId] ?? null;
        $seat = $this->seat($state, $userId);
        $alive = $seat !== null && $this->isAlive($state, $userId);
        $out = $seat === null || $state['players'][$seat]['out'];
        $ghost = !$alive && !$out;
        $pos = $state['_secret']['pos'][$userId] ?? null;
        $here = $pos && $pos['arrive'] <= $t ? $pos['place'] : null;
        $seesAll = $ghost || $state['phase'] === 'finished';

        // Who you can see: everyone at your place, coming or going. Ghosts see the whole village.
        $people = [];
        if ($state['phase'] === 'playing') {
            foreach ($state['players'] as $player) {
                $id = $player['user_id'];
                $theirs = $state['_secret']['pos'][$id] ?? null;
                if ($id === $userId || $player['out'] || !$theirs) {
                    continue;
                }
                $theyLive = $this->isAlive($state, $id);
                if (!$theyLive && !$seesAll) {
                    continue;
                }
                $visible = $seesAll || ($here !== null && ($theirs['place'] === $here || ($theirs['path'][0] === $here && $theirs['arrive'] > $t)));
                if ($visible) {
                    $people[] = ['user_id' => $id, 'ghost' => !$theyLive] + $theirs;
                }
            }
        }

        $bodies = array_values(array_filter(
            $state['_secret']['bodies'],
            fn ($body) => $seesAll || ($alive && $here !== null && $body['place'] === $here),
        ));

        $view['people'] = $people;
        $view['bodies'] = array_map(fn ($body) => ['user_id' => $body['user_id'], 'place' => $body['place']], $bodies);
        $view['now_ms'] = $t;
        $view['wake_at'] = $this->wakeAt($state, $userId, $here, $t);

        $view['you'] = [
            'user_id' => $userId,
            'role' => $role,
            'alive' => $alive,
            'ghost' => $ghost,
            'pos' => $pos,
            'tasks' => $state['_secret']['tasks'][$userId] ?? [],
            'cooldown_at' => $role === self::HYENA ? ($state['_secret']['cooldown'][$userId] ?? null) : null,
            'fire_ready' => $role === self::HYENA ? $state['_secret']['fire_ready'] : null,
            'pack' => $role === self::HYENA
                ? array_keys(array_filter($state['_secret']['roles'], fn ($other) => $other === self::HYENA))
                : [],
            'bell_left' => $alive && !in_array($userId, $state['bells_used'], true),
            'voted' => in_array($userId, $state['voted'], true),
        ];

        return $view;
    }

    /**
     * When this player should next ask what changed: their own arrival, or a
     * computer villager's next move at their place. Saves polling.
     */
    private function wakeAt(array $state, int $userId, ?string $here, int $t): ?int
    {
        if ($state['phase'] === 'finished') {
            return null;
        }
        $times = [$this->deadlineMs($state), $state['fire']['ends_at'] ?? PHP_INT_MAX];
        if ($state['phase'] === 'playing') {
            $pos = $state['_secret']['pos'][$userId] ?? null;
            if ($pos && $pos['arrive'] > $t) {
                $times[] = $pos['arrive'];
            }
            $ghost = !$this->isAlive($state, $userId);
            foreach ($state['_secret']['bots'] as $id => $bot) {
                $theirs = $state['_secret']['pos'][$id] ?? null;
                if (!$theirs) {
                    continue;
                }
                // Whoever runs to a fire matters to everyone: the fire may go out.
                if (!empty($bot['fire']) && $state['fire'] !== null) {
                    $times[] = $bot['next'];
                    continue;
                }
                if ($this->quietTurn($state, (int) $id, $bot, $t)) {
                    continue;
                }
                if ($ghost || ($here !== null && ($theirs['place'] === $here || $theirs['path'][0] === $here))) {
                    $times[] = $bot['next'];
                }
            }
        }
        $future = array_filter($times, fn ($time) => $time > $t && $time < PHP_INT_MAX);

        return $future ? min($future) : null;
    }

    /**
     * A computer villager's next turn that nobody could see: starting or
     * finishing a chore where it stands. No phone needs to ask about those.
     */
    private function quietTurn(array $state, int $botId, array $bot, int $t): bool
    {
        if ($this->role($state, $botId) === self::HYENA) {
            return false;
        }
        if ($bot['working'] !== null) {
            return true;
        }
        $pos = $state['_secret']['pos'][$botId];
        if ($pos['arrive'] > $t) {
            return false;
        }
        foreach ($state['_secret']['tasks'][$botId] ?? [] as $task) {
            if (!$task['done'] && $task['place'] === $pos['place']) {
                return true;
            }
        }

        return false;
    }

    public function result(array $state): ?array
    {
        if ($state['phase'] !== 'finished') {
            return null;
        }

        $team = $state['winner_team'];
        $winners = [];
        $ranking = [];
        foreach ($state['players'] as $player) {
            if ($player['bot']) {
                continue;
            }
            $role = $state['_secret']['roles'][$player['user_id']];
            $won = !$player['out'] && $team !== null && (($team === 'hyenas') === ($role === self::HYENA));
            if ($won) {
                $winners[] = $player['user_id'];
            }
            $ranking[] = ['user_id' => $player['user_id'], 'score' => $won ? 1 : 0, 'out' => $player['out']];
        }

        usort($ranking, fn ($a, $b) => [$a['out'], -$a['score']] <=> [$b['out'], -$b['score']]);

        return [
            'winner' => $winners[0] ?? null,
            // The whole winning side shares the prize (see GameRoomController).
            'winners' => $winners,
            'humans' => count(array_filter($state['players'], fn ($player) => !$player['bot'])),
            'ranking' => array_map(fn ($row) => ['user_id' => $row['user_id'], 'score' => $row['score']], $ranking),
        ];
    }

    // ------------------------------------------------------------ the map

    /** The shortest way along the paths, as a list of places. */
    public static function route(string $from, string $to): array
    {
        $distance = [$from => 0.0];
        $previous = [];
        $open = array_keys(self::PLACES);

        while ($open) {
            usort($open, fn ($a, $b) => ($distance[$a] ?? INF) <=> ($distance[$b] ?? INF));
            $place = array_shift($open);
            if ($place === $to || !isset($distance[$place])) {
                break;
            }
            foreach (self::PATHS as [$a, $b]) {
                $next = $a === $place ? $b : ($b === $place ? $a : null);
                if ($next === null) {
                    continue;
                }
                $through = $distance[$place] + self::length($place, $next);
                if ($through < ($distance[$next] ?? INF)) {
                    $distance[$next] = $through;
                    $previous[$next] = $place;
                }
            }
        }

        $route = [$to];
        while (end($route) !== $from && isset($previous[end($route)])) {
            $route[] = $previous[end($route)];
        }

        return array_reverse($route);
    }

    private static function length(string $a, string $b): float
    {
        [$x1, $y1] = self::PLACES[$a];
        [$x2, $y2] = self::PLACES[$b];

        return hypot($x2 - $x1, $y2 - $y1);
    }

    private function walk(array $state, int $userId, string $to, int $t): array
    {
        $from = $state['_secret']['pos'][$userId]['place'];
        $route = self::route($from, $to);
        $length = 0.0;
        for ($i = 1; $i < count($route); $i++) {
            $length += self::length($route[$i - 1], $route[$i]);
        }

        $state['_secret']['pos'][$userId] = [
            'place' => $to,
            'path' => $route,
            'depart' => $t,
            'arrive' => $t + (int) round($length / self::SPEED * 1000),
        ];
        $state['_secret']['left'][] = ['user_id' => $userId, 'place' => $from, 'at' => $t];
        $state['_secret']['left'] = array_slice($state['_secret']['left'], -40);

        return $state;
    }

    /** The living who have arrived at a place by time $t. */
    private function standingAt(array $state, string $place, int $t): array
    {
        $ids = [];
        foreach ($state['players'] as $player) {
            $id = $player['user_id'];
            $pos = $state['_secret']['pos'][$id] ?? null;
            if (!$player['out'] && $this->isAlive($state, $id) && $pos && $pos['place'] === $place && $pos['arrive'] <= $t) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function bodyAt(array $state, string $place): ?array
    {
        foreach ($state['_secret']['bodies'] as $body) {
            if ($body['place'] === $place) {
                return $body;
            }
        }

        return null;
    }

    private function bodyHere(array $state, int $userId, int $t): ?array
    {
        $pos = $state['_secret']['pos'][$userId] ?? null;

        return $pos && $pos['arrive'] <= $t ? $this->bodyAt($state, $pos['place']) : null;
    }

    private function anyPlaceBut(string $place): string
    {
        $others = array_values(array_diff(array_keys(self::PLACES), [$place]));

        return $others[random_int(0, count($others) - 1)];
    }

    // ------------------------------------------------------------ helpers

    private function mustBePlaying(array $state): void
    {
        if ($state['phase'] !== 'playing') {
            throw new GameRuleException('Wait for the meeting to end.');
        }
    }

    private function arrived(array $state, int $userId, int $t): bool
    {
        $pos = $state['_secret']['pos'][$userId] ?? null;

        return $pos !== null && $pos['arrive'] <= $t;
    }

    private function everyoneVoted(array $state): bool
    {
        foreach ($state['players'] as $player) {
            if (!$player['bot'] && !$player['out'] && $this->isAlive($state, $player['user_id']) && !in_array($player['user_id'], $state['voted'], true)) {
                return false;
            }
        }

        return true;
    }

    private function post(array $state, int $userId, string $text, int $t): array
    {
        $state['_secret']['chat_ids']++;
        $state['chat'][] = [
            'id' => $state['_secret']['chat_ids'],
            'user_id' => $userId,
            'name' => $this->name($state, $userId),
            'text' => self::clean($text),
            'round' => $state['round'],
            'at' => $this->iso($t),
        ];
        $state['chat'] = array_slice($state['chat'], -self::CHAT_KEEP);

        return $state;
    }

    /** Blocked words become stars. */
    public static function clean(string $text): string
    {
        $pattern = '/(?<![\p{L}\p{N}])(' . implode('|', array_map(fn ($word) => preg_quote($word, '/'), self::BLOCKED)) . ')(?![\p{L}\p{N}])/iu';

        return preg_replace_callback($pattern, fn ($match) => str_repeat('*', mb_strlen($match[1])), $text);
    }

    /** Who should hear about this change: some places, or everyone. */
    private function tell(array|string $what): void
    {
        if ($what === 'all' || $this->announce === 'all') {
            $this->announce = 'all';

            return;
        }
        $this->announce = array_values(array_unique(array_merge($this->announce ?? [], $what)));
    }

    /** The controller reads _announce to decide whom to wake, then drops it. */
    private function attach(array $state): array
    {
        $state['_announce'] = $this->announce ?? 'none';
        $this->announce = null;

        return $state;
    }

    private function listNames(array $names): string
    {
        return count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names) : $names[0];
    }

    private function role(array $state, int $userId): ?string
    {
        return $state['_secret']['roles'][$userId] ?? null;
    }

    private function isAlive(array $state, int $userId): bool
    {
        return (bool) ($state['_secret']['alive'][$userId] ?? false);
    }

    private function name(array $state, int $userId): string
    {
        $seat = $this->seat($state, $userId);

        return $seat === null ? '' : $state['players'][$seat]['username'];
    }

    private function placeName(string $place): string
    {
        return [
            'well' => 'well', 'coffee' => 'coffee house', 'market' => 'market', 'granary' => 'granary',
            'bonfire' => 'Demera', 'river' => 'river', 'mill' => 'mill',
        ][$place] ?? $place;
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

    private function startedMs(array $state): int
    {
        return $this->ms(Carbon::parse($state['phase_started_at']));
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
