<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supports the multiplayer:sweep command, which looks up rooms by status and
 * age every minute.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('multiplayer_rooms', function (Blueprint $table) {
            $table->index(['status', 'updated_at'], 'multiplayer_rooms_status_updated_at_index');
            $table->index(['status', 'started_at'], 'multiplayer_rooms_status_started_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('multiplayer_rooms', function (Blueprint $table) {
            $table->dropIndex('multiplayer_rooms_status_updated_at_index');
            $table->dropIndex('multiplayer_rooms_status_started_at_index');
        });
    }
};
