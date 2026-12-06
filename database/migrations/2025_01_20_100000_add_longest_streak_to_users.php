<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // `avatar` is added by a later-dated migration, so on a fresh
            // database it is not there yet to be positioned after.
            $streak = $table->integer('geo_longest_streak')->default(0);
            if (Schema::hasColumn('users', 'avatar')) {
                $streak->after('avatar');
            }
            $table->integer('geo_total_questions_answered')->default(0)->after('geo_longest_streak');
            $table->integer('geo_correct_answers')->default(0)->after('geo_total_questions_answered');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['geo_longest_streak', 'geo_total_questions_answered', 'geo_correct_answers']);
        });
    }
}; 