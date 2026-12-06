<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\User;
use App\Support\TestPhones;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Numbers in TEST_PHONE_NUMBERS sign in with their last six digits and play
 * without a subscription, in production too. Every other number is unchanged:
 * in production it needs its real code and a subscription.
 */
class TestPhonesTest extends TestCase
{
    use BuildsGameSchema;

    private const TEST_NUMBER = '0911223344';   // code: 223344
    private const OTHER_NUMBER = '0911556677';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();

        Schema::create('otps', function (Blueprint $table) {
            $table->id();
            $table->string('phone');
            $table->string('code', 255);
            $table->string('type')->default('login');
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        if (!Schema::hasTable('personal_access_tokens')) {
            Schema::create('personal_access_tokens', function (Blueprint $table) {
                $table->id();
                $table->morphs('tokenable');
                $table->string('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
            });
        }

        // Production, with the local testing switches on: they must not leak through.
        $this->app['env'] = 'production';
        config([
            'services.test_phones.numbers' => ' +251 911 223 344 , not-a-number,',
            'services.test_phones.starting_tokens' => 500,
            'services.sms.allow_phone_suffix_otp' => true,
            'services.subscription.disable_gate' => true,
        ]);
        TestPhones::flush();
    }

    protected function tearDown(): void
    {
        TestPhones::flush();
        parent::tearDown();
    }

    public function test_the_list_accepts_any_way_of_writing_a_number(): void
    {
        $this->assertTrue(TestPhones::has('0911223344'));
        $this->assertTrue(TestPhones::has('+251911223344'));
        $this->assertTrue(TestPhones::has('251911223344'));
        $this->assertFalse(TestPhones::has(self::OTHER_NUMBER));
        $this->assertFalse(TestPhones::has(''));
        $this->assertSame('223344', TestPhones::code(self::TEST_NUMBER));

        config(['services.test_phones.numbers' => '']);
        TestPhones::flush();
        $this->assertFalse(TestPhones::has(self::TEST_NUMBER), 'empty turns it off');
    }

    public function test_a_test_number_signs_up_with_its_last_six_digits_and_can_play(): void
    {
        $this->postJson('/api/v1/auth/send-otp', ['phone' => self::TEST_NUMBER])->assertOk();

        // A wrong code is still refused.
        $this->postJson('/api/v1/auth/verify-otp', ['phone' => self::TEST_NUMBER, 'otp' => '000000', 'name' => 'tester'])->assertStatus(422);

        $login = $this->postJson('/api/v1/auth/verify-otp', [
            'phone' => self::TEST_NUMBER, 'otp' => '223344', 'name' => 'tester', 'device_name' => 'qa',
        ])->assertOk();

        $user = User::where('phone', '+251911223344')->firstOrFail();
        $this->assertSame(500, $user->tokens_balance);
        $this->assertTrue($user->hasActiveSubscription(), 'no subscription needed');

        // And the subscription gate on games lets the account in.
        $token = $login->json('data.token');
        $game = Game::where('slug', 'quiz-duel')->firstOrFail();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/multiplayer/quick-match', ['game_id' => $game->id])
            ->assertOk();
    }

    public function test_every_other_number_is_unchanged_in_production(): void
    {
        // No subscription: no code is sent.
        $this->postJson('/api/v1/auth/send-otp', ['phone' => self::OTHER_NUMBER])
            ->assertStatus(403)->assertJsonPath('data.requires_subscription', true);

        // With an account but no subscription, it still cannot play.
        $user = $this->user('someone');
        $user->update(['phone' => '+251911556677']);
        $this->assertFalse($user->fresh()->hasActiveSubscription());

        // And its last six digits are not a code.
        \App\Models\OTP::create([
            'phone' => '+251911556677', 'code' => bcrypt('987654'), 'type' => 'login',
            'expires_at' => now()->addMinutes(5), 'attempts' => 0,
        ]);
        $this->postJson('/api/v1/auth/verify-otp', ['phone' => self::OTHER_NUMBER, 'otp' => '556677'])->assertStatus(422);
    }
}
