<?php

namespace Tests\Support;

use App\Http\Middleware\EnsureActiveSubscription;
use App\Http\Middleware\EnsureSanctumAccessToken;
use App\Models\Game;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/**
 * A minimal in-memory SQLite copy of the game tables for feature tests.
 * The project migrations use MySQL-only statements, so tests cannot run them.
 */
trait BuildsGameSchema
{
    protected function bootGameSchema(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        // Subscription and token-type gates are covered elsewhere; Sanctum's test
        // token is a mock without real abilities.
        $this->withoutMiddleware([EnsureActiveSubscription::class, EnsureSanctumAccessToken::class]);
        $this->createGameSchema();
    }

    protected function as(User $user): static
    {
        Sanctum::actingAs($user->fresh(), ['*']);

        return $this;
    }

    protected function user(string $name, int $tokens = 100): User
    {
        return User::create([
            'name' => $name,
            'phone' => '09' . random_int(10000000, 99999999),
            'tokens_balance' => $tokens,
        ]);
    }

    protected function createGameSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('avatar')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->string('remember_token')->nullable();
            $table->string('locale', 5)->default('en');
            $table->integer('geo_longest_streak')->default(0);
            $table->integer('geo_total_questions_answered')->default(0);
            $table->integer('geo_correct_answers')->default(0);
            $table->integer('tokens_balance')->default(0);
            $table->integer('earned_tokens_balance')->default(0);
            $table->unsignedInteger('level')->default(1);
            $table->unsignedInteger('experience')->default(0);
            $table->integer('penalty_points')->default(0);
            $table->timestamp('penalty_expires_at')->nullable();
            $table->boolean('is_suspended')->default(false);
            $table->decimal('locked_bet_tokens', 10, 2)->default(0);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('daily_bonus_claimed_at')->nullable();
            $table->string('active_device_name')->nullable();
            $table->string('active_device_ip')->nullable();
            $table->unsignedBigInteger('active_device_token_id')->nullable();
            $table->timestamp('active_device_last_seen_at')->nullable();
            $table->json('preferences')->nullable();
            $table->timestamps();
        });

        Schema::create('games', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('title');
            $table->text('description');
            $table->string('mechanic');
            $table->json('config');
            $table->json('instructions')->nullable();
            $table->unsignedInteger('token_cost')->default(10);
            $table->unsignedInteger('max_score_reward')->default(100);
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('play_count')->default(0);
            $table->timestamps();
        });

        Schema::create('multiplayer_rooms', function (Blueprint $table) {
            $table->id();
            $table->string('room_code')->unique();
            $table->foreignId('host_user_id');
            $table->foreignId('game_id');
            $table->string('game_duration')->default('normal');
            $table->integer('duration_minutes')->default(5);
            $table->boolean('has_active_bets')->default(false);
            $table->decimal('total_bet_pool', 10, 2)->default(0);
            $table->json('abandonment_log')->nullable();
            $table->string('room_name');
            $table->text('description')->nullable();
            $table->string('status')->default('waiting');
            $table->integer('max_players')->default(4);
            $table->integer('current_players')->default(1);
            $table->boolean('is_private')->default(false);
            $table->string('password')->nullable();
            $table->json('game_config')->nullable();
            $table->json('game_state')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->integer('winner_user_id')->nullable();
            $table->json('final_scores')->nullable();
            $table->timestamps();
        });

        Schema::create('multiplayer_chat_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id');
            $table->unsignedInteger('message_id');
            $table->foreignId('reporter_user_id');
            $table->bigInteger('reported_user_id');
            $table->string('reported_name')->nullable();
            $table->text('message');
            $table->string('status', 20)->default('open');
            $table->timestamps();
            $table->unique(['room_id', 'message_id', 'reporter_user_id'], 'mp_chat_reports_once');
        });

        Schema::create('multiplayer_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id');
            $table->foreignId('user_id');
            $table->string('status')->default('joined');
            $table->boolean('is_host')->default(false);
            $table->integer('score')->default(0);
            $table->integer('bet_amount')->default(0);
            $table->decimal('locked_tokens', 10, 2)->default(0);
            $table->boolean('completed_game')->default(false);
            $table->boolean('abandoned_game')->default(false);
            $table->timestamp('abandoned_at')->nullable();
            $table->decimal('penalty_amount', 10, 2)->default(0);
            $table->decimal('reimbursement_amount', 10, 2)->default(0);
            $table->json('game_progress')->nullable();
            $table->timestamp('joined_at');
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->integer('final_rank')->nullable();
            $table->timestamps();
        });

        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->integer('amount');
            $table->string('type');
            $table->string('description');
            $table->json('meta')->nullable();
            $table->string('status')->default('completed');
            $table->string('reference')->nullable();
            $table->timestamps();
        });

        Schema::create('daily_mission_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('mission_key', 40);
            $table->date('claimed_on');
            $table->unsignedInteger('reward_tokens');
            $table->timestamps();
            $table->unique(['user_id', 'mission_key', 'claimed_on']);
        });

        Schema::create('rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id');
            $table->foreignId('user_id');
            $table->string('seed')->nullable();
            $table->unsignedInteger('cost_tokens')->default(0);
            $table->unsignedInteger('score')->default(0);
            $table->json('moves')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->unsignedInteger('completion_time')->nullable();
            $table->unsignedInteger('reward_tokens')->default(0);
            $table->unsignedInteger('experience_gained')->default(0);
            $table->json('game_data')->nullable();
            $table->string('score_hash')->default('');
            $table->string('status')->default('started');
            $table->boolean('is_timeout')->default(false);
            $table->boolean('is_flagged')->default(false);
            $table->string('flag_reason')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('geo_questions', function (Blueprint $table) {
            $table->id();
            $table->string('question_id')->unique();
            $table->text('question');
            $table->char('text_hash', 40)->nullable()->unique();
            $table->json('options');
            $table->tinyInteger('correct_answer');
            $table->string('category');
            $table->string('topic', 30)->default('geography');
            $table->string('source', 20)->nullable();
            $table->string('difficulty');
            $table->text('explanation')->nullable();
            $table->text('question_am')->nullable();
            $table->json('options_am')->nullable();
            $table->text('explanation_am')->nullable();
            $table->integer('points');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('geo_question_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('geo_question_id');
            $table->unsignedInteger('seen_count')->default(1);
            $table->timestamp('last_seen_at');
            $table->unique(['user_id', 'geo_question_id']);
        });

        Schema::create('leaderboards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id');
            $table->foreignId('user_id');
            $table->unsignedInteger('best_score');
            $table->decimal('average_score', 10, 2)->default(0);
            $table->unsignedInteger('total_score')->default(0);
            $table->unsignedInteger('total_plays')->default(1);
            $table->string('period_type')->default('current');
            $table->string('period_key')->nullable();
            $table->unsignedInteger('rank_global')->nullable();
            $table->unsignedInteger('rank_daily')->nullable();
            $table->unsignedInteger('rank_weekly')->nullable();
            $table->timestamp('last_played_at');
            $table->timestamps();
            $table->unique(['game_id', 'user_id', 'period_type', 'period_key']);
        });

        Schema::create('yearly_leaderboards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id');
            $table->foreignId('user_id');
            $table->integer('year');
            $table->unsignedInteger('best_score')->default(0);
            $table->decimal('average_score', 10, 2)->default(0);
            $table->unsignedInteger('total_score')->default(0);
            $table->unsignedInteger('total_plays')->default(0);
            $table->timestamp('first_played_at')->nullable();
            $table->timestamp('last_played_at')->nullable();
            $table->timestamps();
            $table->unique(['game_id', 'user_id', 'year']);
        });

        Schema::create('game_period_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id');
            $table->string('period_type');
            $table->string('period_key');
            $table->unsignedInteger('total_players')->default(0);
            $table->unsignedInteger('total_plays')->default(0);
            $table->decimal('average_score', 10, 2)->default(0);
            $table->unsignedInteger('highest_score')->default(0);
            $table->unsignedInteger('lowest_score')->default(0);
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->timestamps();
            $table->unique(['game_id', 'period_type', 'period_key']);
        });

        foreach ([['crazy', 'Crazy', 15], ['codebreaker', 'Codebreaker', 5], ['number-merge-2048', 'Number Merge 2048', 15], ['geo-sprint', 'Geo Sprint', 8], ['quiz-duel', 'Quiz Duel', 5], ['closest-wins', 'Closest Wins', 5], ['mind-duel', 'Mind Duel', 3], ['dama', 'Dama', 5], ['word-race', 'Word Race', 5], ['word-grid-blitz', 'Word Grid Blitz', 10], ['letter-leap', 'Letter Leap', 12], ['math-sprint-duel', 'Math Sprint Duel', 10], ['rapid-recall', 'Rapid Recall', 8], ['pixel-reveal', 'Pixel Reveal', 7], ['hangman-race', 'Hangman Race', 5], ['word-race-solo', 'Word Race Solo', 8], ['four-in-a-row', 'Four in a Row', 3], ['aya-jibo', 'Aya Jibo', 5], ['aksumite', 'Aksumite', 5]] as [$slug, $title, $cost]) {
            Game::create([
                'slug' => $slug,
                'title' => $title,
                'description' => $title,
                'mechanic' => 'multiplayer',
                'config' => ['time_limit' => 300, 'winner_prize' => 15, 'max_players' => in_array($slug, ['mind-duel', 'dama', 'four-in-a-row'], true) ? 2 : ($slug === 'aksumite' ? 4 : 8)] + ($slug === 'dama' ? ['variants' => ['tankegna', 'egregna']] : []) + ($slug === 'aya-jibo' ? ['prize_per_player' => 10, 'min_paid_players' => 3] : []) + ($slug === 'aksumite' ? ['prize_per_player' => 10, 'min_paid_players' => 2] : []) + (in_array($slug, ['word-race', 'hangman-race'], true) ? ['quick_match_players' => 8, 'quick_match_gather' => 20] : []),
                'token_cost' => $cost,
                'max_score_reward' => 100,
                'enabled' => true,
            ]);
        }
    }
}
