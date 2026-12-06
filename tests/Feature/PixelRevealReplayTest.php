<?php

namespace Tests\Feature;

use App\Models\Leaderboard;
use App\Models\Round;
use App\Services\Games\Replay\PixelRevealReplay;
use App\Services\Games\Replay\ReplayRejected;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Pixel Reveal is scored on the server: it deals the pictures and the answers
 * under each one, replays what the player tapped and when, and its total is
 * the one that counts.
 */
class PixelRevealReplayTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1';
    private const SEED = 'a3f1c2d4e5b60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    /** The app's own list of pictures, when the app is checked out beside the server. */
    private const APP_LIST = __DIR__ . '/../../../rg_ahaz_fe/utils/pixelRevealItems.ts';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
    }

    public function test_the_deal_is_the_same_for_the_same_seed_and_deals_every_picture_once(): void
    {
        $game = new PixelRevealReplay();
        $deal = $game->deal(self::SEED, []);
        $items = PixelRevealReplay::items();
        $category = fn (int $i) => strstr($items[$i], ':', true);

        $this->assertSame($deal, $game->deal(self::SEED, []));
        $this->assertNotSame($deal, $game->deal(str_repeat('b', 64), []));

        $this->assertCount(count($items), $deal['r']);
        $pictures = array_column($deal['r'], 0);
        sort($pictures);
        $this->assertSame(array_keys($items), $pictures, 'every picture once');

        foreach ($deal['r'] as $row) {
            $this->assertCount(5, $row);
            $options = array_slice($row, 1);
            $this->assertCount(4, array_unique($options), 'four different answers');
            $this->assertContains($row[0], $options, 'the right answer is among them');
            foreach ($options as $option) {
                $this->assertSame($category($row[0]), $category($option), 'wrong answers come from the same category');
            }
        }

        // The right answer is not always in the same place.
        $this->assertCount(4, array_unique(array_map(fn ($row) => array_search($row[0], array_slice($row, 1), true), $deal['r'])));
        $this->assertLessThan(4096, strlen(json_encode($deal)));
    }

    /**
     * The server names pictures by their place in its own copy of the list.
     * If the app's list changes and the copy does not, the wrong answers stop
     * matching the picture's category (and a longer app list is never dealt in full).
     */
    public function test_the_servers_list_of_pictures_matches_the_apps(): void
    {
        $items = PixelRevealReplay::items();
        $this->assertCount(count($items), array_unique($items), 'no id twice');
        foreach (array_count_values(array_map(fn ($id) => strstr($id, ':', true), $items)) as $category => $count) {
            $this->assertGreaterThanOrEqual(4, $count, "{$category} has four pictures or more");
        }

        if (!is_file(self::APP_LIST)) {
            $this->markTestSkipped('The app is not checked out beside the server, so its list cannot be compared.');
        }

        // The same ids the app builds: the category, then the English name in lower case with dashes.
        $ids = [];
        $category = null;
        foreach (file(self::APP_LIST) as $line) {
            if (preg_match("/group\('([a-z]+)',\s*\[/", $line, $m)) {
                $category = $m[1];
            } elseif ($category && preg_match("/^\s*\[\s*(?:'[^']*'|`[^`]*`)\s*,\s*'([^']*)'\s*,/u", $line, $m)) {
                $ids[] = $category . ':' . preg_replace('/[^a-z]+/', '-', strtolower($m[1]));
            }
        }

        $this->assertSame($ids, $items, 'pixel_reveal_items.php must list the same pictures in the same order as utils/pixelRevealItems.ts');
    }

    public function test_the_points_drain_and_halve_as_in_the_game(): void
    {
        $this->assertSame(1000, PixelRevealReplay::offer(0, 0));
        $this->assertSame(990, PixelRevealReplay::offer(150, 0));
        $this->assertSame(600, PixelRevealReplay::offer(4500, 0));
        $this->assertSame(200, PixelRevealReplay::offer(9000, 0));
        $this->assertSame(200, PixelRevealReplay::offer(60000, 0));
        $this->assertSame(300, PixelRevealReplay::offer(4500, 1));
        $this->assertSame(100, PixelRevealReplay::offer(9000, 1));
        $this->assertSame(50, PixelRevealReplay::offer(9000, 2));
        $this->assertSame(50, PixelRevealReplay::offer(9000, 3));
    }

    public function test_an_honest_round_gets_the_score_the_game_shows(): void
    {
        $alice = $this->user('alice');
        $start = $this->as($alice)->postJson(self::API . '/games/pixel-reveal/start')->assertOk();
        $roundId = $start->json('data.round_id');
        $rounds = $start->json('data.deal.r');
        $this->assertSame(Round::findOrFail($roundId)->game_data['deal']['r'], $rounds);

        $log = [
            [$this->right($rounds[0]), 2000],                                   // 820
            [$this->right($rounds[1]), 4500],                                   // 600 + 50 streak
            [$this->wrong($rounds[2]), 1000, $this->right($rounds[2]), 4500],   // 600 halved = 300, streak gone
            [$this->right($rounds[3]), 9500],                                   // 200, no bonus
            0,                                                                  // the phone could not draw this one
            [$this->right($rounds[5]), 3000],                                   // 730 + 50
            [$this->wrong($rounds[6]), 2500],                                   // the clock ran out here
        ];

        $this->travel(40)->seconds();
        $this->as($alice)->postJson(self::API . '/games/pixel-reveal/submit', [
            'round_id' => $roundId, 'score' => 119000, 'completion_time' => 40, 'moves' => $log,
        ])->assertOk()->assertJsonPath('data.score', 2750);

        $this->assertSame(2750, Round::findOrFail($roundId)->score);
        $this->assertSame(2750, Leaderboard::current()->where('user_id', $alice->id)->value('best_score'));
    }

    public function test_a_round_given_up_at_once_scores_nothing_whatever_the_app_claims(): void
    {
        $alice = $this->user('alice');
        $roundId = $this->as($alice)->postJson(self::API . '/games/pixel-reveal/start')->assertOk()->json('data.round_id');

        $this->travel(10)->seconds();
        $this->as($alice)->postJson(self::API . '/games/pixel-reveal/submit', [
            'round_id' => $roundId, 'score' => 90000, 'completion_time' => 10, 'moves' => [[]],
        ])->assertOk()->assertJsonPath('data.score', 0);

        // No log at all is the same.
        $bob = $this->user('bob');
        $roundId = $this->as($bob)->postJson(self::API . '/games/pixel-reveal/start')->assertOk()->json('data.round_id');
        $this->travel(10)->seconds();
        $this->as($bob)->postJson(self::API . '/games/pixel-reveal/submit', [
            'round_id' => $roundId, 'score' => 90000, 'completion_time' => 10,
        ])->assertOk()->assertJsonPath('data.score', 0);
    }

    public function test_streaks_wrong_answers_and_left_pictures_are_counted_as_in_the_game(): void
    {
        $game = new PixelRevealReplay();
        $rounds = $game->deal(self::SEED, [])['r'];
        $score = fn (array $log, int $elapsed = 120) => $game->score(['v' => 1, 'r' => $rounds], $log, $elapsed, []);

        // Seven first-try answers at the floor: 200 each, and a bonus of 0, 50, 100, 150, 200, 200, 200.
        $log = array_map(fn ($row) => [$this->right($row), 9000], array_slice($rounds, 0, 7));
        $this->assertSame(7 * 200 + 900, $score($log));

        // Guessing blind: every wrong answer first. Three halvings of 200 would be 25; the least is 50.
        $row = $rounds[0];
        $right = $this->right($row);
        $blind = [];
        foreach (array_diff([0, 1, 2, 3], [$right]) as $i => $option) {
            array_push($blind, $option, 2000 + $i * 2000);
        }
        $this->assertSame(50, $score([[...$blind, $right, 9000]]));

        // A picture the phone could not draw does not touch the streak; one that was left does.
        $this->assertSame(990 + 990 + 50, $score([[$this->right($rounds[0]), 150], 0, [$this->right($rounds[2]), 150]]));
        $this->assertSame(990 + 990, $score([[$this->right($rounds[0]), 150], [], [$this->right($rounds[2]), 150]]));
        $this->assertSame(990 + 990, $score([[$this->right($rounds[0]), 150], [$this->wrong($rounds[1]), 900], [$this->right($rounds[2]), 150]]));
    }

    public function test_times_the_game_could_not_have_produced_are_moved_later(): void
    {
        $game = new PixelRevealReplay();
        $rounds = $game->deal(self::SEED, [])['r'];
        $score = fn (array $log, int $elapsed = 120) => $game->score(['v' => 1, 'r' => $rounds], $log, $elapsed, []);

        // A tap the instant the picture appears is counted at 150 ms: 990, not 1000.
        $this->assertSame(990, $score([[$this->right($rounds[0]), 0]]));

        // The answers are held after a wrong one: a right answer "50 ms later" is counted
        // at the end of the hold (150 + 1400 ms), so 860 halved, to the nearest ten.
        $this->assertSame(430, $score([[$this->wrong($rounds[0]), 0, $this->right($rounds[0]), 50]]));
        $this->assertSame(PixelRevealReplay::offer(1550, 1), 430);
    }

    public function test_answers_the_servers_clock_has_no_room_for_score_nothing(): void
    {
        $game = new PixelRevealReplay();
        $rounds = $game->deal(self::SEED, [])['r'];
        $deal = ['v' => 1, 'r' => $rounds];

        // 96 instant answers need 96 x (150 + 1200) ms. Sent in after 20 seconds,
        // only what fits in 20 s (and 5 s of slack) counts: 19 pictures.
        $instant = array_map(fn ($row) => [$this->right($row), 0], array_slice($rounds, 0, 96));
        $nineteen = 990 * 19 + 50 + 100 + 150 + 200 * 15;
        $this->assertSame($nineteen, $game->score($deal, $instant, 20, []));

        // With all the time in the world the round's own clock still ends it:
        // 120 s (and slack) has room for 93 instant answers, and that best
        // possible score is inside the plausibility limit.
        $best = $game->score($deal, $instant, 600, ['time_limit' => 120]);
        $this->assertSame(990 * 93 + 50 + 100 + 150 + 200 * 89, $best);
        $this->assertLessThan(config('games.integrity.pixel-reveal.max_score'), $best);
        $this->assertLessThan(config('games.integrity.pixel-reveal.max_per_second') * 120, $best);

        // A slow honest round is untouched by the clock: 12 pictures at 8 s each in 115 s.
        $slow = array_map(fn ($row) => [$this->right($row), 8000], array_slice($rounds, 0, 12));
        $this->assertSame(12 * 290 + 50 + 100 + 150 + 200 * 8, $game->score($deal, $slow, 115, ['time_limit' => 120]));

        // A phone that slept in the middle of a picture reports a long time. It costs
        // that picture its points, not the ones after it.
        $slept = [[$this->right($rounds[0]), 400000], [$this->right($rounds[1]), 150]];
        $this->assertSame(200 + 990 + 50, $game->score($deal, $slept, 420, ['time_limit' => 120]));

        // Through the API: the same 96 instant answers after 20 seconds.
        $alice = $this->user('alice');
        $start = $this->as($alice)->postJson(self::API . '/games/pixel-reveal/start')->assertOk();
        $dealt = $start->json('data.deal.r');
        $this->travel(20)->seconds();
        $this->as($alice)->postJson(self::API . '/games/pixel-reveal/submit', [
            'round_id' => $start->json('data.round_id'), 'score' => 110000, 'completion_time' => 20,
            'moves' => array_map(fn ($row) => [$this->right($row), 0], array_slice($dealt, 0, 96)),
        ])->assertOk()->assertJsonPath('data.score', $nineteen);
    }

    public function test_logs_that_could_not_come_from_the_game_are_rejected(): void
    {
        $game = new PixelRevealReplay();
        $rounds = $game->deal(self::SEED, [])['r'];
        $deal = ['v' => 1, 'r' => $rounds];
        $right = $this->right($rounds[0]);
        $wrong = $this->wrong($rounds[0]);

        $impossible = [
            'not a list' => ['a' => [$right, 1000]],
            'an entry that is not taps' => ['right'],
            'half a tap' => [[$right]],
            'an answer that is not there' => [[4, 1000]],
            'a negative answer' => [[-1, 1000]],
            'an answer as text' => [[(string) $right, 1000]],
            'a time as text' => [[$right, '1000']],
            'a negative time' => [[$right, -5]],
            'a time of days' => [[$right, 900000000]],
            'a tap after the right answer' => [[$right, 1000, $wrong, 3000]],
            'the same answer twice' => [[$wrong, 1000, $wrong, 3000, $right, 5000]],
            'more pictures than were dealt' => array_fill(0, count($rounds) + 1, 0),
            'more pictures than a round shows' => array_map(fn ($row) => [$this->right($row), 9000], array_slice($rounds, 0, 97)),
        ];

        foreach ($impossible as $what => $log) {
            try {
                $game->score($deal, $log, 3000, []);
                $this->fail("Accepted: {$what}");
            } catch (ReplayRejected) {
                $this->addToAssertionCount(1);
            }
        }

        // Through the API a rejected log flags the round and scores it nothing.
        $alice = $this->user('alice');
        $start = $this->as($alice)->postJson(self::API . '/games/pixel-reveal/start')->assertOk();
        $dealt = $start->json('data.deal.r');
        $this->travel(30)->seconds();
        $this->as($alice)->postJson(self::API . '/games/pixel-reveal/submit', [
            'round_id' => $start->json('data.round_id'), 'score' => 50000, 'completion_time' => 30,
            'moves' => [[$this->right($dealt[0]), 1000, $this->wrong($dealt[0]), 3000]],
        ])->assertStatus(422);

        $round = Round::findOrFail($start->json('data.round_id'));
        $this->assertSame(0, $round->score);
        $this->assertTrue((bool) $round->is_flagged);
    }

    /** Where the right answer sits among a dealt picture's four. */
    private function right(array $row): int
    {
        return array_search($row[0], array_slice($row, 1), true);
    }

    /** One of the wrong answers. */
    private function wrong(array $row): int
    {
        return ($this->right($row) + 1) % 4;
    }
}
