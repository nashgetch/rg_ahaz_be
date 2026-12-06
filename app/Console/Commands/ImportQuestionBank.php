<?php

namespace App\Console\Commands;

use App\Models\GeoQuestion;
use App\Services\Questions\QuestionBankBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads the question bank from database/data/questions into the database.
 *
 * Safe to run on a live system and to repeat: questions are matched by their
 * stable id, existing rows are updated in place, and questions that are no
 * longer in the source files are switched off rather than deleted, so players'
 * histories stay intact.
 */
class ImportQuestionBank extends Command
{
    protected $signature = 'questions:import {--dry-run : Validate and report without changing the database}';
    protected $description = 'Build the question bank from its source files and load it';

    public function handle(QuestionBankBuilder $builder): int
    {
        try {
            $rows = $builder->build();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Region', 'Questions'], collect($rows)->countBy('category')->map(fn ($n, $k) => [$k, $n])->values());
        $this->table(['Topic', 'Questions'], collect($rows)->countBy('topic')->map(fn ($n, $k) => [$k, $n])->values());
        $this->table(['Difficulty', 'Questions'], collect($rows)->countBy('difficulty')->map(fn ($n, $k) => [$k, $n])->values());
        $this->info(count($rows) . ' distinct questions are valid.');

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $now = now();
        $retired = 0;

        DB::transaction(function () use ($rows, $now, &$retired) {
            $ids = array_column($rows, 'question_id');

            // Retire first and free their fingerprints, so an old copy of a
            // question never blocks its replacement.
            $retired = GeoQuestion::whereNotIn('question_id', $ids)->where('is_active', true)->count();
            GeoQuestion::whereNotIn('question_id', $ids)->update(['is_active' => false, 'text_hash' => null]);

            foreach (array_chunk($rows, 200) as $chunk) {
                GeoQuestion::upsert(
                    array_map(fn ($row) => array_merge($row, [
                        'options' => json_encode($row['options'], JSON_UNESCAPED_UNICODE),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]), $chunk),
                    ['question_id'],
                    ['question', 'text_hash', 'options', 'correct_answer', 'category', 'topic', 'source', 'difficulty', 'explanation', 'points', 'is_active', 'updated_at']
                );
            }
        });

        $this->info('Imported ' . count($rows) . " questions. Retired {$retired} that are no longer in the source files.");

        return self::SUCCESS;
    }
}
