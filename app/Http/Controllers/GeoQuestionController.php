<?php

namespace App\Http\Controllers;

use App\Models\GeoQuestion;
use App\Models\Round;
use App\Services\Questions\GeoSprintRules;
use App\Services\Questions\QuestionPicker;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class GeoQuestionController extends Controller
{
    /**
     * Get questions for a GeoSprint game round with ULTRA randomization
     */
    public function getGameQuestions(Request $request): JsonResponse
    {
        try {
            $count = (int) $request->get('count', 10);

            if ($count < 1 || $count > 50) {
                return response()->json([
                    'success' => false,
                    'message' => 'Question count must be between 1 and 50'
                ], 400);
            }

            $excludeArray = array_values(array_filter(explode(',', (string) $request->get('exclude_ids', ''))));

            // This route is public, but a signed-in player gets questions they
            // have not seen before.
            $user = $request->user('sanctum');
            $questions = app(QuestionPicker::class)->pick($user, $count, $excludeArray);

            // Playing a round: answers stay on the server and are checked by
            // POST /geo-questions/answer.
            if ($request->filled('round_id')) {
                $locale = $request->get('locale', 'en') === 'am' ? 'am' : 'en';

                return response()->json([
                    'success' => true,
                    'questions' => $questions->map(fn ($question) => $question->forPlayer($locale))->values(),
                    'count' => $questions->count(),
                ]);
            }

            // Older app versions that do not send a round still receive the
            // answers. Remove this branch once every client is updated.
            $formattedQuestions = $questions->map(function ($question) {
                return [
                    'id' => $question->question_id,
                    'question' => $question->question,
                    'options' => $question->options,
                    'correctAnswer' => $question->correct_answer,
                    'category' => $question->category,
                    'difficulty' => $question->difficulty,
                    'explanation' => $question->explanation,
                    'points' => $question->points,
                ];
            });
            
            return response()->json([
                'success' => true,
                'questions' => $formattedQuestions,
                'count' => $formattedQuestions->count(),
                'excluded_count' => count($excludeArray),
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch questions',
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }
    
    /**
     * Get questions by category
     */
    public function getQuestionsByCategory(Request $request, string $category): JsonResponse
    {
        try {
            $count = $request->get('count', 10);
            
            // Validate category
            if (!in_array($category, ['ethiopia', 'africa', 'world'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid category'
                ], 400);
            }
            
            $questions = GeoQuestion::active()
                ->byCategory($category)
                ->inRandomOrder()
                ->limit($count)
                ->get();
            
            $formattedQuestions = $questions->map(function ($question) {
                return [
                    'id' => $question->question_id,
                    'question' => $question->question,
                    'options' => $question->options,
                    'correctAnswer' => $question->correct_answer,
                    'category' => $question->category,
                    'difficulty' => $question->difficulty,
                    'explanation' => $question->explanation,
                    'points' => $question->points,
                ];
            });
            
            return response()->json([
                'success' => true,
                'questions' => $formattedQuestions,
                'category' => $category,
                'count' => $formattedQuestions->count()
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch questions',
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }
    
    /**
     * Get questions statistics
     */
    public function getStatistics(): JsonResponse
    {
        try {
            $stats = [
                'total_questions' => GeoQuestion::active()->count(),
                'by_category' => [
                    'ethiopia' => GeoQuestion::active()->byCategory('ethiopia')->count(),
                    'africa' => GeoQuestion::active()->byCategory('africa')->count(),
                    'world' => GeoQuestion::active()->byCategory('world')->count(),
                ],
                'by_difficulty' => [
                    'easy' => GeoQuestion::active()->byDifficulty('easy')->count(),
                    'medium' => GeoQuestion::active()->byDifficulty('medium')->count(),
                    'hard' => GeoQuestion::active()->byDifficulty('hard')->count(),
                ]
            ];
            
            return response()->json([
                'success' => true,
                'statistics' => $stats
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch statistics',
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Check one answer for a round in play. The server keeps the score, the
     * streak and the strikes, so the result of a round cannot be invented.
     */
    public function answer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'round_id' => 'required|integer',
            'question_id' => 'required|string|max:60',
            'answer' => 'nullable|integer|min:0|max:3', // null = ran out of time
            'seconds_left' => 'nullable|numeric|min:0',
        ]);

        $user = $request->user();

        return DB::transaction(function () use ($data, $user) {
            $round = Round::whereKey($data['round_id'])->lockForUpdate()->first();
            $game = $round?->game;

            if (!$round || $round->user_id !== $user->id || $game?->slug !== 'geo-sprint') {
                return response()->json(['success' => false, 'message' => 'Invalid round'], 422);
            }

            $state = array_merge(GeoSprintRules::freshState(), $round->game_data['geo'] ?? []);

            if ($round->completed_at || $state['over']) {
                return response()->json(['success' => false, 'message' => 'This round is over', 'data' => ['state' => $state]], 409);
            }

            if (in_array($data['question_id'], $state['answered'], true)) {
                return response()->json(['success' => false, 'message' => 'Question already answered', 'data' => ['state' => $state]], 409);
            }

            $question = GeoQuestion::where('question_id', $data['question_id'])->first();
            if (!$question) {
                return response()->json(['success' => false, 'message' => 'Unknown question'], 404);
            }

            $correct = $data['answer'] !== null && (int) $data['answer'] === $question->correct_answer;
            $points = GeoSprintRules::apply($state, $question, $correct, (float) ($data['seconds_left'] ?? 0));

            $round->update(['game_data' => array_merge($round->game_data ?? [], ['geo' => $state])]);

            $amharic = ($user->locale ?? 'en') === 'am';

            return response()->json([
                'success' => true,
                'data' => [
                    'correct' => $correct,
                    'correct_answer' => $question->correct_answer,
                    'explanation' => ($amharic ? $question->explanation_am : null) ?: $question->explanation,
                    'points' => $points,
                    'state' => $state,
                ],
            ]);
        });
    }

    /**
     * Where a round stands, so a player who closed the game mid-round picks
     * up exactly where they left off.
     */
    public function roundState(Request $request): JsonResponse
    {
        $data = $request->validate(['round_id' => 'required|integer']);
        $round = Round::find($data['round_id']);

        if (!$round || $round->user_id !== $request->user()->id || $round->game?->slug !== 'geo-sprint') {
            return response()->json(['success' => false, 'message' => 'Invalid round'], 422);
        }

        $state = array_merge(GeoSprintRules::freshState(), $round->game_data['geo'] ?? []);
        $state['over'] = $state['over'] || (bool) $round->completed_at;

        return response()->json([
            'success' => true,
            'data' => [
                'state' => $state,
                'elapsed_seconds' => (int) $round->created_at->diffInSeconds($round->completed_at ?? now()),
            ],
        ]);
    }

    /**
     * Update user's GeoSprint streak data
     */
    public function updateStreakData(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'current_streak' => 'required|integer|min:0',
                'total_questions' => 'required|integer|min:0',
                'correct_answers' => 'required|integer|min:0',
                'final_score' => 'required|integer|min:0'
            ]);

            $user = $request->user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            // Update longest streak if current streak is better
            if ($request->current_streak > $user->geo_longest_streak) {
                $user->geo_longest_streak = $request->current_streak;
            }

            // Update totals
            $user->geo_total_questions_answered += $request->total_questions;
            $user->geo_correct_answers += $request->correct_answers;
            $user->save();

            return response()->json([
                'success' => true,
                'message' => 'Streak data updated successfully',
                'data' => [
                    'longest_streak' => $user->geo_longest_streak,
                    'total_questions_answered' => $user->geo_total_questions_answered,
                    'total_correct_answers' => $user->geo_correct_answers,
                    'overall_accuracy' => $user->geo_total_questions_answered > 0 
                        ? round(($user->geo_correct_answers / $user->geo_total_questions_answered) * 100, 1)
                        : 0
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update streak data',
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Get user's GeoSprint statistics
     */
    public function getUserStats(Request $request): JsonResponse
    {
        try {
            $user = $request->user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            return response()->json([
                'success' => true,
                'stats' => [
                    'longest_streak' => $user->geo_longest_streak,
                    'total_questions_answered' => $user->geo_total_questions_answered,
                    'total_correct_answers' => $user->geo_correct_answers,
                    'overall_accuracy' => $user->geo_total_questions_answered > 0 
                        ? round(($user->geo_correct_answers / $user->geo_total_questions_answered) * 100, 1)
                        : 0
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch user stats',
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }
} 