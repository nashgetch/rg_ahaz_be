<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Question bank upgrade:
 *  - topic:      what the question is about (geography, history, culture, ...),
 *                independent of its region (the existing `category`)
 *  - text_hash:  fingerprint of the question wording, so the same question can
 *                never be stored twice under different ids
 *  - *_am:       Amharic wording; empty until a translation is supplied
 *  - geo_question_views: which player has seen which question, so players get
 *                fresh questions before any repeat
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('geo_questions', function (Blueprint $table) {
            $table->string('topic', 30)->default('geography')->after('category');
            $table->string('source', 20)->nullable()->after('topic');
            $table->char('text_hash', 40)->nullable()->after('question');
            $table->text('question_am')->nullable()->after('explanation');
            $table->json('options_am')->nullable()->after('question_am');
            $table->text('explanation_am')->nullable()->after('options_am');

            $table->unique('text_hash');
            $table->index(['is_active', 'category', 'topic']);
        });

        Schema::create('geo_question_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('geo_question_id')->constrained('geo_questions')->cascadeOnDelete();
            $table->unsignedInteger('seen_count')->default(1);
            $table->timestamp('last_seen_at');

            $table->unique(['user_id', 'geo_question_id']);
            $table->index(['user_id', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('geo_question_views');

        Schema::table('geo_questions', function (Blueprint $table) {
            $table->dropUnique(['text_hash']);
            $table->dropIndex(['is_active', 'category', 'topic']);
            $table->dropColumn(['topic', 'source', 'text_hash', 'question_am', 'options_am', 'explanation_am']);
        });
    }
};
