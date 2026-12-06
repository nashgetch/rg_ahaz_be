<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('daily_mission_claims')) {
            return;
        }

        Schema::create('daily_mission_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('mission_key', 40);
            $table->date('claimed_on');
            $table->unsignedInteger('reward_tokens');
            $table->timestamps();

            // One payout per mission per day, whatever the application does.
            $table->unique(['user_id', 'mission_key', 'claimed_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_mission_claims');
    }
};
