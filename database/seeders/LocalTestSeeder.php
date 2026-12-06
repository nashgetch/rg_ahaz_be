<?php

namespace Database\Seeders;

use App\Models\Game;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Everything needed to play the whole app on a developer machine:
 * every game, the marketplace, the question bank, and four subscribed
 * players with tokens so multiplayer can be tried in several browsers.
 *
 *   php artisan migrate:fresh --seed --seeder=LocalTestSeeder
 *
 * Sign in with any phone below; the code is the last six digits of the
 * number (local only, see AUTH_ALLOW_PHONE_SUFFIX_OTP).
 */
class LocalTestSeeder extends Seeder
{
    public const PLAYERS = [
        ['name' => 'Abebe', 'phone' => '+251911000001'],
        ['name' => 'Sara',  'phone' => '+251911000002'],
        ['name' => 'Dawit', 'phone' => '+251911000003'],
        ['name' => 'Hana',  'phone' => '+251911000004'],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('LocalTestSeeder must never run in production.');
        }

        $this->call([
            GameSeeder::class,
            MarketplaceItemSeeder::class,
        ]);

        $this->seedSumChaser();
        $this->seedInstructions();
        $this->seedQuestions();
        $this->seedPlayers();
    }

    /** Sum Chaser has a controller and a UI but no seeder or migration of its own. */
    private function seedSumChaser(): void
    {
        Game::updateOrCreate(['slug' => 'sum-chaser'], [
            'title' => 'Sum Chaser',
            'description' => 'Predict whether the running sum of three digits goes over or under the line',
            'mechanic' => 'prediction',
            'config' => [
                'total_digits' => 3,
                'initial_threshold' => 13.5,
                'max_attempts_per_day' => 20,
                'is_multiplayer' => false,
                'icon' => '🎯',
            ],
            'token_cost' => 1,
            'max_score_reward' => 190,
            'enabled' => true,
        ]);
    }

    /** The bilingual how-to-play texts live in an early migration; reuse them. */
    private function seedInstructions(): void
    {
        require_once database_path('migrations/2024_03_19_001000_seed_bilingual_game_instructions.php');

        (new \SeedBilingualGameInstructions())->up();
    }

    private function seedQuestions(): void
    {
        Artisan::call('questions:import');
        $this->command?->line(trim(Artisan::output()));
    }

    private function seedPlayers(): void
    {
        foreach (self::PLAYERS as $index => $player) {
            $user = User::updateOrCreate(['phone' => $player['phone']], [
                'name' => $player['name'],
                'email' => 'player' . ($index + 1) . '@local.test',
                'password' => Hash::make('local-only'),
                'locale' => 'en',
                'tokens_balance' => 500,
                'level' => 1,
                'experience' => 0,
            ]);

            Subscription::updateOrCreate(['subscription_id' => 'local-' . $user->id], [
                'user_id' => $user->id,
                'phone' => $player['phone'],
                'status' => 'active',
                'event_type' => 'local_seed',
                'amount_etb' => 0,
                'tokens_awarded' => 0,
                'starts_at' => now(),
                'ends_at' => now()->addYear(),
                'activation_date' => now(),
                'expires_at' => now()->addYear(),
                'paid_at' => now(),
            ]);
        }

        $this->command?->info('Test players (code = last six digits of the phone):');
        foreach (self::PLAYERS as $player) {
            $this->command?->line("  {$player['name']}  {$player['phone']}  code " . substr($player['phone'], -6));
        }
    }
}
