<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Makes a fresh install end up with the same `games` table as production.
 * The original migration that adds `instructions` is dated before the table
 * exists, so it can only run on databases that were built in the old order.
 * A no-op wherever the column is already there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('games') && !Schema::hasColumn('games', 'instructions')) {
            Schema::table('games', function (Blueprint $table) {
                $table->json('instructions')->nullable()->after('config');
            });
        }
    }

    public function down(): void
    {
        // Left in place: the column belongs to the original 2024 migration.
    }
};
