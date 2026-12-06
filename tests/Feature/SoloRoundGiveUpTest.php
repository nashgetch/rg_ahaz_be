<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Round;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Giving up a Mines or Sum Chaser round closes it on the server, banks only
 * what was already earned, and the server (not the screen) decides the result.
 */
class SoloRoundGiveUpTest extends TestCase
{
    use BuildsGameSchema;

    private Game $mines;
    private Game $sumChaser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();

        foreach (['mines' => 'Mines', 'sum-chaser' => 'Sum Chaser'] as $slug => $title) {
            Game::create([
                'slug' => $slug,
                'title' => $title,
                'description' => $title,
                'mechanic' => 'strategy',
                'config' => [],
                'token_cost' => 1,
                'max_score_reward' => 100,
                'enabled' => true,
            ]);
        }

        $this->mines = Game::where('slug', 'mines')->firstOrFail();
        $this->sumChaser = Game::where('slug', 'sum-chaser')->firstOrFail();
    }

    public function test_giving_up_mines_with_nothing_opened_closes_the_round_at_zero(): void
    {
        $user = $this->user('abel');
        $round = $this->minesRound($user);
        Sanctum::actingAs($user);

        $this->postJson("/api/v1/games/mines/{$round->id}/forfeit")
            ->assertOk()
            ->assertJsonPath('data.score', 0)
            ->assertJsonPath('data.tokens_earned', 0)
            ->assertJsonPath('data.bomb_positions', [0, 1, 2]);

        $round->refresh();
        $this->assertNotNull($round->completed_at);
        $this->assertSame('completed', $round->status);
        $this->assertSame('forfeit', $round->game_data['game_result']);
        $this->assertSame(100, (int) $user->fresh()->tokens_balance);
    }

    public function test_giving_up_mines_banks_the_tiles_already_opened(): void
    {
        $user = $this->user('beza');
        $round = $this->minesRound($user);
        Sanctum::actingAs($user);

        // 5 safe tiles: 1.2^5 = 2.49x, score 249, 2 tokens.
        foreach ([5, 6, 7, 8, 9] as $position) {
            Cache::forget("mines_last_move_{$user->id}"); // the half-second tap limiter
            $this->postJson("/api/v1/games/mines/{$round->id}/reveal", ['row' => intdiv($position, 5), 'col' => $position % 5])
                ->assertOk()
                ->assertJsonPath('data.safe', true);
        }

        $this->postJson("/api/v1/games/mines/{$round->id}/forfeit")
            ->assertOk()
            ->assertJsonPath('data.score', 249)
            ->assertJsonPath('data.tokens_earned', 2)
            ->assertJsonPath('data.tiles_revealed', 5);

        $this->assertSame('completed', $round->fresh()->status);
        $this->assertSame(2, $round->fresh()->reward_tokens);
    }

    public function test_a_mines_round_cannot_be_settled_twice(): void
    {
        $user = $this->user('chala');
        $round = $this->minesRound($user);
        Sanctum::actingAs($user);

        $this->postJson("/api/v1/games/mines/{$round->id}/reveal", ['row' => 1, 'col' => 0])->assertOk();
        $this->postJson("/api/v1/games/mines/{$round->id}/cashout")->assertOk();

        $this->postJson("/api/v1/games/mines/{$round->id}/cashout")->assertStatus(422);
        $this->postJson("/api/v1/games/mines/{$round->id}/forfeit")->assertStatus(422);
    }

    public function test_nobody_else_can_give_up_your_round(): void
    {
        $round = $this->minesRound($this->user('owner'));
        Sanctum::actingAs($this->user('stranger'));

        $this->postJson("/api/v1/games/mines/{$round->id}/forfeit")->assertStatus(422);
        $this->assertNull($round->fresh()->completed_at);
    }

    public function test_the_finishing_sum_chaser_prediction_reports_the_servers_result(): void
    {
        $user = $this->user('dani');
        // 9 then 9: over 4.5 is right, the line moves to 9.5, and "under" is then wrong.
        $round = $this->sumChaserRound($user, [9, 9, 9]);
        Sanctum::actingAs($user);

        $this->postJson("/api/v1/games/sum-chaser/{$round->id}/predict", ['prediction' => 'over'])
            ->assertOk()
            ->assertJsonPath('data.prediction_correct', true)
            ->assertJsonPath('data.current_threshold', 9.5)
            ->assertJsonPath('data.game_complete', false)
            ->assertJsonMissingPath('data.all_digits');

        $this->postJson("/api/v1/games/sum-chaser/{$round->id}/predict", ['prediction' => 'under'])
            ->assertOk()
            ->assertJsonPath('data.prediction_correct', false)
            ->assertJsonPath('data.game_complete', true)
            ->assertJsonPath('data.game_result', 'loss')
            ->assertJsonPath('data.score', 0)
            ->assertJsonPath('data.tokens_earned', 0)
            ->assertJsonPath('data.all_digits', [9, 9, 9]);

        $this->assertSame('completed', $round->fresh()->status);
    }

    public function test_a_perfect_sum_chaser_round_pays_what_the_server_says(): void
    {
        $user = $this->user('eden');
        $round = $this->sumChaserRound($user, [1, 1, 1]);
        Sanctum::actingAs($user);

        $this->postJson("/api/v1/games/sum-chaser/{$round->id}/predict", ['prediction' => 'under'])->assertOk();
        $this->postJson("/api/v1/games/sum-chaser/{$round->id}/predict", ['prediction' => 'under'])->assertOk();

        // Three correct: 1.0 + 3 x 0.3 = 1.9x, score 190, 1 token.
        $this->postJson("/api/v1/games/sum-chaser/{$round->id}/predict", ['prediction' => 'under'])
            ->assertOk()
            ->assertJsonPath('data.game_result', 'win')
            ->assertJsonPath('data.score', 190)
            ->assertJsonPath('data.tokens_earned', 1);

        $this->assertSame(1, $round->fresh()->reward_tokens);
    }

    public function test_giving_up_sum_chaser_banks_correct_predictions_or_nothing(): void
    {
        $user = $this->user('fikir');
        Sanctum::actingAs($user);

        $untouched = $this->sumChaserRound($user, [1, 1, 1]);
        $this->postJson("/api/v1/games/sum-chaser/{$untouched->id}/forfeit")
            ->assertOk()
            ->assertJsonPath('data.game_result', 'loss')
            ->assertJsonPath('data.score', 0)
            ->assertJsonPath('data.tokens_earned', 0);
        $this->assertSame('completed', $untouched->fresh()->status);

        $started = $this->sumChaserRound($user, [1, 1, 1]);
        $this->postJson("/api/v1/games/sum-chaser/{$started->id}/predict", ['prediction' => 'under'])->assertOk();
        $this->postJson("/api/v1/games/sum-chaser/{$started->id}/forfeit")
            ->assertOk()
            ->assertJsonPath('data.game_result', 'win')
            ->assertJsonPath('data.score', 130)
            ->assertJsonPath('data.tokens_earned', 1);

        $this->postJson("/api/v1/games/sum-chaser/{$started->id}/forfeit")->assertStatus(422);
    }

    private function minesRound(User $user): Round
    {
        return Round::create([
            'user_id' => $user->id,
            'game_id' => $this->mines->id,
            'seed' => 'seed',
            'cost_tokens' => 1,
            'status' => 'started',
            'started_at' => now(),
            'game_data' => [
                'bomb_positions' => [0, 1, 2],
                'board_hash' => 'hash',
                'revealed_tiles' => [],
                'safe_tiles_count' => 0,
                'current_multiplier' => 0,
                'flag_used' => false,
                'flagged_tile' => null,
                'move_history' => [],
            ],
        ]);
    }

    private function sumChaserRound(User $user, array $digits): Round
    {
        return Round::create([
            'user_id' => $user->id,
            'game_id' => $this->sumChaser->id,
            'seed' => 'seed',
            'cost_tokens' => 1,
            'status' => 'started',
            'started_at' => now(),
            'game_data' => [
                'digits' => $digits,
                'game_hash' => 'hash',
                'current_step' => 0,
                'current_sum' => 0,
                'current_threshold' => 4.5,
                'current_multiplier' => 1.0,
                'predictions' => [],
                'revealed_digits' => [],
                'correct_predictions' => 0,
                'game_status' => 'active',
            ],
        ]);
    }
}
