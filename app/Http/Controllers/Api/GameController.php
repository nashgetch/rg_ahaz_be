<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\Round;
use App\Models\User;
use App\Services\Games\Replay\ReplayRegistry;
use App\Services\Games\Replay\ReplayRejected;
use App\Services\Games\SoloWordRace;
use App\Services\Games\WordRoundRules;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GameController extends Controller
{
    /**
     * Get all available games
     */
    public function index(): JsonResponse
    {
        $games = Game::enabled()->get()->map(function ($game) {
            return [
                'id' => $game->id,
                'name' => $game->title,
                'slug' => $game->slug,
                'description' => $game->description,
                'category' => $game->mechanic,
                'difficulty' => $game->getConfigValue('difficulty', 'medium'),
                'cost_tokens' => $game->token_cost,
                'reward_tokens' => $game->max_score_reward,
                'time_limit' => $game->getConfigValue('time_limit', 300),
                'max_attempts_per_day' => $game->getConfigValue('max_attempts_per_day', 15),
                'is_multiplayer' => $game->getConfigValue('is_multiplayer', false),
                'icon' => $game->getConfigValue('icon', '🎮'),
                'thumbnail' => $game->getConfigValue('thumbnail', '/images/games/default.png'),
                'instructions' => $game->instructions ?? [
                    'en' => $game->getConfigValue('instructions', ''),
                    'am' => ''
                ],
                'settings' => $game->config
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $games
        ]);
    }

    /**
     * Get specific game details
     */
    public function show(Game $game): JsonResponse
    {
        $gameData = [
            'id' => $game->id,
            'name' => $game->title,
            'slug' => $game->slug,
            'description' => $game->description,
            'instructions' => $game->instructions ?? [
                'en' => $game->getConfigValue('instructions', ''),
                'am' => ''
            ],
            'category' => $game->mechanic,
            'difficulty' => $game->getConfigValue('difficulty', 'medium'),
            'cost_tokens' => $game->token_cost,
            'reward_tokens' => $game->max_score_reward,
            'time_limit' => $game->getConfigValue('time_limit', 300),
            'max_attempts_per_day' => $game->getConfigValue('max_attempts_per_day', 15),
            'is_multiplayer' => $game->getConfigValue('is_multiplayer', false),
            'icon' => $game->getConfigValue('icon', '🎮'),
            'thumbnail' => $game->getConfigValue('thumbnail', '/images/games/default.png'),
            'settings' => $game->config,
            'total_plays' => $game->rounds()->count(),
            'average_score' => $game->rounds()->avg('score') ?? 0
        ];

        return response()->json([
            'success' => true,
            'data' => $gameData
        ]);
    }

    /**
     * Start a new game round
     */
    public function startRound(Request $request, Game $game): JsonResponse
    {
        $user = $request->user();

        // Hangman has its own dedicated controller and token flow.
        // Delegate immediately to avoid double deduction through generic flow.
        if ($game->slug === 'hangman') {
            return app(\App\Http\Controllers\Api\HangmanController::class)->startRound($request);
        }

        // Check if game is active
        if (!$game->enabled) {
            return response()->json([
                'success' => false,
                'message' => 'Game is currently unavailable'
            ], 422);
        }

        // Check if user has enough tokens for NEW rounds only
        if (!$user->canAfford($game->token_cost)) {
            // First check if there's an active round they can continue
            $activeRound = $user->rounds()
                ->where('game_id', $game->id)
                ->whereNull('completed_at')
                ->first();

            $timeLimit = $game->getConfigValue('time_limit', 300);
            if ($activeRound) {
                // Check if round has expired
                if ($activeRound->created_at->addSeconds($timeLimit)->isPast()) {
                    $activeRound->update([
                        'completed_at' => now(),
                        'score' => 0,
                        'is_timeout' => true
                    ]);
                } else {
                    // Return the active round data
                    $responseData = [
                        'round_id' => $activeRound->id,
                        'seed' => \App\Support\RoundSeed::commitment($activeRound->seed),
                        'time_limit' => $timeLimit,
                        'started_at' => $activeRound->started_at,
                        'time_remaining' => $timeLimit - $activeRound->created_at->diffInSeconds(now()),
                        'user_tokens' => $user->tokens_balance
                    ];

                    // Add game-specific response data
                    if ($game->slug === 'codebreaker') {
                        $gameData = $activeRound->game_data ?? [];
                        $responseData['game_data'] = [
                            'max_attempts' => $gameData['max_attempts'] ?? 15,
                            'hints_available' => $gameData['hints_available'] ?? 2
                        ];
                    }

                    if (isset($activeRound->game_data['deal'])) {
                        $responseData['deal'] = $activeRound->game_data['deal'];
                    }
                    if (isset($activeRound->game_data['race'])) {
                        $responseData['race'] = SoloWordRace::view($activeRound->game_data['race']);
                    }
                    if (isset($activeRound->game_data['words'])) {
                        $responseData['words'] = WordRoundRules::view($activeRound->game_data['words']);
                    }

                    return response()->json([
                        'success' => true,
                        'message' => 'Continuing active round',
                        'data' => $responseData
                    ]);
                }
            }

            // No active round and insufficient tokens
            return response()->json([
                'success' => false,
                'message' => 'Insufficient tokens',
                'required' => $game->token_cost,
                'available' => $user->tokens_balance
            ], 422);
        }

        // Check for active round first (before daily limit check)
        $activeRound = $user->rounds()
            ->where('game_id', $game->id)
            ->whereNull('completed_at')
            ->first();

        $timeLimit = $game->getConfigValue('time_limit', 300);
        if ($activeRound) {
            // Check if round has expired
            if ($activeRound->created_at->addSeconds($timeLimit)->isPast()) {
                $activeRound->update([
                    'completed_at' => now(),
                    'score' => 0,
                    'is_timeout' => true
                ]);
            } else {
                // Return the active round data
                $responseData = [
                    'round_id' => $activeRound->id,
                    'seed' => \App\Support\RoundSeed::commitment($activeRound->seed),
                    'time_limit' => $timeLimit,
                    'started_at' => $activeRound->started_at,
                    'time_remaining' => $timeLimit - $activeRound->created_at->diffInSeconds(now()),
                    'user_tokens' => $user->tokens_balance
                ];

                // Add game-specific response data
                if ($game->slug === 'codebreaker') {
                    $gameData = $activeRound->game_data ?? [];
                    $responseData['game_data'] = [
                        'max_attempts' => $gameData['max_attempts'] ?? 15,
                        'hints_available' => $gameData['hints_available'] ?? 2
                    ];
                }

                if (isset($activeRound->game_data['deal'])) {
                    $responseData['deal'] = $activeRound->game_data['deal'];
                }
                if (isset($activeRound->game_data['race'])) {
                    $responseData['race'] = SoloWordRace::view($activeRound->game_data['race']);
                }
                if (isset($activeRound->game_data['words'])) {
                    $responseData['words'] = WordRoundRules::view($activeRound->game_data['words']);
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Continuing active round',
                    'data' => $responseData
                ]);
            }
        }

        // Check daily attempt limit (only for NEW rounds, excluding active rounds)
        $todayAttempts = $user->rounds()
            ->where('game_id', $game->id)
            ->whereDate('created_at', today())
            ->whereNotNull('completed_at') // Only count completed rounds
            ->count();

        $maxAttemptsPerDay = $game->getConfigValue('max_attempts_per_day', 15);
        
        if ($todayAttempts >= $maxAttemptsPerDay) {
            return response()->json([
                'success' => false,
                'message' => 'Daily attempt limit reached for this game'
            ], 422);
        }

        DB::beginTransaction();
        try {
            // Deduct tokens
            $user->spendTokens($game->token_cost, "Started game: {$game->title}", [
                'game_id' => $game->id,
                'action' => 'start_game'
            ]);

            // Generate game seed for consistency
            $seed = $game->generateSeed();

            // Initialize game-specific data
            $gameData = [];
            if ($game->slug === 'codebreaker') {
                $codeBreakerService = app(\App\Services\Games\CodeBreakerService::class);
                $secretCode = $codeBreakerService->generateDailyCode($seed);
                
                $gameData = [
                    'secret_code' => $secretCode,
                    'max_attempts' => $game->getConfigValue('max_attempts', 15),
                    'hints_available' => $game->getConfigValue('hint_system', true) ? 2 : 0,
                    'hints_used' => 0,
                    'guesses' => [],
                    'solved' => false,
                    'hints' => []
                ];
            }

            // Solo Word Race: the server picks the word and keeps it to itself.
            if ($game->slug === SoloWordRace::SLUG) {
                $gameData = ['race' => SoloWordRace::fresh()];
            }

            // Word games: the server deals the letters and keeps the score.
            if (WordRoundRules::kindFor($game->slug)) {
                $gameData = ['words' => WordRoundRules::fresh($game->slug)];
            }

            // Games scored by replay: the server deals what the round is played with.
            if ($replayed = ReplayRegistry::for($game->slug)) {
                $gameData = ['deal' => $replayed->deal($seed, (array) $game->config)];
            }

            // Create new round
            $round = Round::create([
                'user_id' => $user->id,
                'game_id' => $game->id,
                'seed' => $seed,
                'cost_tokens' => $game->token_cost,
                'duration_ms' => 0, // Will be updated when round completes
                'score_hash' => '', // Will be updated when round completes
                'status' => 'started',
                'game_data' => $gameData,
                'started_at' => now()
            ]);

            DB::commit();

            $responseData = [
                'round_id' => $round->id,
                'seed' => \App\Support\RoundSeed::commitment($seed),
                'time_limit' => $timeLimit,
                'started_at' => $round->started_at,
                'user_tokens' => $user->fresh()->tokens_balance
            ];

            // Add game-specific response data
            if ($game->slug === 'codebreaker') {
                $responseData['game_data'] = [
                    'max_attempts' => $gameData['max_attempts'],
                    'hints_available' => $gameData['hints_available']
                ];
            }

            if (isset($gameData['words'])) {
                $responseData['words'] = WordRoundRules::view($gameData['words']);
            }
            if (isset($gameData['race'])) {
                $responseData['race'] = SoloWordRace::view($gameData['race']);
            }
            if (isset($gameData['deal'])) {
                $responseData['deal'] = $gameData['deal'];
            }

            return response()->json([
                'success' => true,
                'message' => 'Round started successfully',
                'data' => $responseData
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to start game round', [
                'user_id' => $user->id,
                'game_id' => $game->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to start round'
            ], 500);
        }
    }

    /**
     * Submit game round results
     */
    public function submitRound(Request $request, Game $game): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'round_id' => 'required|exists:rounds,id',
            'score' => 'required|integer|min:0',
            'moves' => 'sometimes|array|max:6000',
            'completion_time' => 'required|integer|min:1'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $user = $request->user();
        $round = Round::find($request->round_id);

        // Verify round ownership
        if ($round->user_id !== $user->id || $round->game_id !== $game->id) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid round'
            ], 422);
        }

        // Check if round is already completed
        if ($round->completed_at) {
            // If round is already completed, return the existing data instead of failing
            return response()->json([
                'success' => true,
                'message' => 'Round was already completed',
                'data' => [
                    'score' => $round->score,
                    'tokens_earned' => $round->reward_tokens ?? 0,
                    'experience_gained' => $round->experience_gained ?? 0,
                    'user_tokens' => $user->fresh()->tokens_balance,
                    'user_level' => $user->fresh()->level,
                    'user_experience' => $user->fresh()->experience,
                    'is_personal_best' => $this->isPersonalBest($user, $game, $round->score),
                    'already_completed' => true
                ]
            ]);
        }

        // Geo Sprint answers are checked on the server, which keeps the score.
        // Whatever the client reports is replaced by that record.
        if ($game->slug === 'geo-sprint' && isset($round->game_data['geo'])) {
            $request->merge(['score' => (int) ($round->game_data['geo']['score'] ?? 0)]);
        }

        // Solo Word Race: every guess was marked and scored on the server.
        if ($game->slug === SoloWordRace::SLUG) {
            $request->merge(['score' => (int) ($round->game_data['race']['score'] ?? 0)]);
        }

        // The word games too: every word was checked and scored as it was played.
        if (WordRoundRules::kindFor($game->slug)) {
            $request->merge(['score' => (int) ($round->game_data['words']['score'] ?? 0)]);
        }

        // Games scored by replay: the server plays the app's log back against
        // its own deal and clock. A round dealt before this existed has no
        // deal and keeps the old plausibility check only.
        $replayed = ReplayRegistry::for($game->slug);
        if ($replayed && isset($round->game_data['deal'])) {
            try {
                $request->merge(['score' => max(0, $replayed->score(
                    $round->game_data['deal'],
                    (array) $request->input('moves', []),
                    (int) $round->created_at->diffInSeconds(now()),
                    (array) $game->config
                ))]);
            } catch (ReplayRejected $e) {
                Log::warning('Replay rejected', ['user_id' => $user->id, 'round_id' => $round->id, 'game' => $game->slug, 'reason' => $e->getMessage()]);

                $round->update(['completed_at' => now(), 'score' => 0, 'is_flagged' => true, 'flag_reason' => 'Replay: ' . mb_substr($e->getMessage(), 0, 180)]);

                return response()->json(['success' => false, 'message' => 'Invalid game data detected'], 422);
            }
        }

        // Plausibility check, measured against the server's clock. It runs before
        // the time-limit branch so a late submission cannot skip it.
        $antiCheatResult = $this->validateScore($game, $round, (int) $request->score);
        if (!$antiCheatResult['valid']) {
            Log::warning('Implausible score rejected', [
                'user_id' => $user->id,
                'game_id' => $game->id,
                'round_id' => $round->id,
                'score' => $request->score,
                'reason' => $antiCheatResult['reason']
            ]);

            $round->update([
                'completed_at' => now(),
                'score' => 0,
                'is_flagged' => true,
                'flag_reason' => $antiCheatResult['reason']
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Invalid game data detected'
            ], 422);
        }

        // Check time limit
        $elapsedTime = $round->created_at->diffInSeconds(now());
        if ($elapsedTime > $game->getConfigValue('time_limit', 300)) {
            // For these games, use the submitted score even on timeout
            // For other games, timeout results in score 0
            $timeoutScore = (in_array($game->slug, ['letter-leap', 'math-sprint-duel', 'pixel-reveal', 'rapid-recall', 'number-merge-2048', 'word-grid-blitz', 'geo-sprint'])) ? $request->score : 0;
            
            Log::info('Game timeout detected', [
                'user_id' => $user->id,
                'game_slug' => $game->slug,
                'round_id' => $round->id,
                'elapsed_time' => $elapsedTime,
                'time_limit' => $game->getConfigValue('time_limit', 300),
                'submitted_score' => $request->score,
                'timeout_score' => $timeoutScore
            ]);
            
            $rewardableTimeoutGames = ['letter-leap', 'math-sprint-duel', 'pixel-reveal', 'rapid-recall', 'number-merge-2048', 'word-grid-blitz', 'geo-sprint'];
            $canRewardOnTimeout = in_array($game->slug, $rewardableTimeoutGames, true) && $timeoutScore > 0;

            DB::beginTransaction();
            try {
                $rewardTokens = $canRewardOnTimeout ? $game->calculateReward($timeoutScore) : 0;
                $experienceGained = $canRewardOnTimeout ? $this->calculateExperience($game, $timeoutScore) : 0;

                $round->update([
                    'completed_at' => now(),
                    'score' => $timeoutScore,
                    'is_timeout' => true,
                    'completion_time' => $game->getConfigValue('time_limit', 300),
                    'reward_tokens' => $rewardTokens,
                    'experience_gained' => $experienceGained,
                ]);

                if ($rewardTokens > 0) {
                    $user->awardTokens($rewardTokens, 'prize', "Timed game reward: {$game->title}", [
                        'game_id' => $game->id,
                        'round_id' => $round->id,
                        'score' => $timeoutScore,
                        'is_timeout' => true,
                    ]);
                    $user->addExperience($experienceGained);
                }

                if ($timeoutScore > 0) {
                    $historicalLeaderboardService = app(\App\Services\HistoricalLeaderboardService::class);
                    $historicalLeaderboardService->updateLeaderboards($user, $game, $timeoutScore);
                }

                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error('Failed to finalize timed out round', [
                    'user_id' => $user->id,
                    'game_id' => $game->id,
                    'round_id' => $round->id,
                    'score' => $timeoutScore,
                    'error' => $e->getMessage(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Failed to finalize timed out round',
                ], 500);
            }

            return response()->json([
                'success' => true,
                'message' => 'Round completed (time limit reached)',
                'data' => [
                    'score' => $timeoutScore,
                    'tokens_earned' => $round->reward_tokens ?? 0,
                    'experience_gained' => $round->experience_gained ?? 0,
                    'user_tokens' => $user->fresh()->tokens_balance,
                    'user_earned_tokens' => $user->fresh()->earned_tokens_balance,
                    'user_level' => $user->fresh()->level,
                    'user_experience' => $user->fresh()->experience,
                    'is_personal_best' => $this->isPersonalBest($user, $game, $timeoutScore),
                    'timed_out' => true,
                ]
            ]);
        }

        // Additional validation for Code Breaker
        if ($game->slug === 'codebreaker') {
            $codeBreakerService = app(\App\Services\Games\CodeBreakerService::class);
            $gameData = $round->game_data ?? [];
            
            $validationResult = $codeBreakerService->validateCompletion(
                $gameData, 
                $request->score, 
                $request->completion_time
            );
            
            if (!$validationResult['valid']) {
                Log::warning('Code Breaker validation failed', [
                    'user_id' => $user->id,
                    'round_id' => $round->id,
                    'reason' => $validationResult['reason']
                ]);

                $round->update([
                    'completed_at' => now(),
                    'score' => 0,
                    'is_flagged' => true,
                    'flag_reason' => 'Code Breaker: ' . $validationResult['reason']
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Invalid Code Breaker game data'
                ], 422);
            }
        }

        DB::beginTransaction();
        try {
            // Calculate rewards
            $rewardTokens = $game->calculateReward($request->score);
            $experienceGained = $this->calculateExperience($game, $request->score);

            // Update round
            $round->update([
                'completed_at' => now(),
                'score' => $request->score,
                'completion_time' => $request->completion_time,
                'moves' => $request->moves,
                'reward_tokens' => $rewardTokens,
                'experience_gained' => $experienceGained
            ]);

            // Award tokens and experience
            $user->awardTokens($rewardTokens, 'prize', "Game reward: {$game->title}", [
                'game_id' => $game->id,
                'round_id' => $round->id,
                'score' => $request->score
            ]);
            $user->addExperience($experienceGained);

            // Update leaderboard using the historical service
            $historicalLeaderboardService = app(\App\Services\HistoricalLeaderboardService::class);
            $historicalLeaderboardService->updateLeaderboards($user, $game, $request->score);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Round completed successfully',
                'data' => [
                    'score' => $request->score,
                    'tokens_earned' => $rewardTokens,
                    'experience_gained' => $experienceGained,
                    'user_tokens' => $user->fresh()->tokens_balance,
                    'user_earned_tokens' => $user->fresh()->earned_tokens_balance,
                    'user_level' => $user->fresh()->level,
                    'user_experience' => $user->fresh()->experience,
                    'is_personal_best' => $this->isPersonalBest($user, $game, $request->score)
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to submit game round', [
                'user_id' => $user->id,
                'game_id' => $game->id,
                'round_id' => $round->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to submit round'
            ], 500);
        }
    }

    /**
     * Get user's rounds for a specific game
     */
    public function userRounds(Request $request, Game $game): JsonResponse
    {
        $user = $request->user();
        
        $rounds = $user->rounds()
            ->where('game_id', $game->id)
            ->whereNotNull('completed_at')
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->map(function ($round) {
                return [
                    'id' => $round->id,
                    'score' => $round->score,
                    'completion_time' => $round->completion_time,
                    'tokens_earned' => $round->reward_tokens,
                    'experience_gained' => $round->experience_gained,
                    'played_at' => $round->created_at,
                    'is_personal_best' => false // Will be calculated
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $rounds
        ]);
    }

    /**
     * Games that are scored on the server through their own endpoints. The
     * generic submit route must not accept a client-reported score for them.
     */
    private const SERVER_SCORED_GAMES = ['mines', 'sum-chaser', 'hangman', 'crazy'];

    /**
     * Reject scores a human could not have produced in the time the round has
     * been open. Limits live in config/games.php under `integrity`.
     */
    private function validateScore(Game $game, Round $round, int $score): array
    {
        if (in_array($game->slug, self::SERVER_SCORED_GAMES, true)) {
            return ['valid' => false, 'reason' => 'Game is scored on the server'];
        }

        $limits = config("games.integrity.{$game->slug}");

        // Code Breaker is validated against its recorded guesses instead.
        if (!$limits || $score === 0) {
            return ['valid' => true];
        }

        if ($score > $limits['max_score']) {
            return ['valid' => false, 'reason' => 'Score exceeds maximum possible'];
        }

        $elapsed = (int) $round->created_at->diffInSeconds(now());

        if ($elapsed < $limits['min_seconds']) {
            return ['valid' => false, 'reason' => 'Completion time too fast'];
        }

        // Time past the limit earns nothing: waiting cannot raise the allowance.
        $playable = min($elapsed, (int) $game->getConfigValue('time_limit', 300));

        if ($score > $limits['max_per_second'] * max(1, $playable)) {
            return ['valid' => false, 'reason' => 'Score per second too high'];
        }

        return ['valid' => true];
    }

    /**
     * Calculate experience gained
     */
    private function calculateExperience(Game $game, int $score): int
    {
        $baseExp = 5;
        $scoreMultiplier = $score / 100;
        $difficultyMultiplier = match($game->difficulty) {
            'easy' => 1.0,
            'medium' => 1.5,
            'hard' => 2.0,
            default => 1.0
        };
        $calculatedExp = (int) ($baseExp + ($scoreMultiplier * $difficultyMultiplier));
        
        // Cap experience at 10 XP maximum
        return min($calculatedExp, 10);
    }

    /**
     * Check if score is personal best
     */
    private function isPersonalBest(User $user, Game $game, int $score): bool
    {
        $bestScore = $user->rounds()
            ->where('game_id', $game->id)
            ->whereNotNull('completed_at')
            ->max('score');

        return $score >= ($bestScore ?? 0);
    }
} 