<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Broadcast;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\GameController;
use App\Http\Controllers\Api\LeaderboardController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\CodeBreakerController;
use App\Http\Controllers\Api\WordValidationController;
use App\Http\Controllers\Api\PlayerStatsController;
use App\Http\Controllers\Api\MinesController;
use App\Http\Controllers\Api\SumChaserController;
use App\Http\Controllers\Api\MultiplayerController;
use App\Http\Controllers\Api\MultiplayerCodeBreakerController;
use App\Http\Controllers\Api\MultiplayerCrazyController;
use App\Http\Controllers\Api\GameRoomController;
use App\Http\Controllers\Api\HangmanController;
use App\Http\Controllers\Api\MarketplaceController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\GeoQuestionController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::post('/pay', [PaymentWebhookController::class, 'pay']);

// Public routes
Route::prefix('v1')->group(function () {
    // Authentication
    Route::post('/auth/send-otp', [AuthController::class, 'sendOtp']);
    Route::post('/auth/subscription-status', [AuthController::class, 'subscriptionStatus']);
    Route::post('/auth/verify-otp', [AuthController::class, 'verifyOtp']);
    Route::post('/auth/refresh-token', [AuthController::class, 'refreshWithRefreshToken']);
    
    // Public game info
    Route::get('/games', [GameController::class, 'index']);
    Route::get('/games/{game}', [GameController::class, 'show']);
    
    // Public leaderboards (available without authentication)
    Route::get('/leaderboards', [LeaderboardController::class, 'index']);
    Route::get('/leaderboards/all', [LeaderboardController::class, 'index']);
    Route::get('/leaderboards/games/{game}', [LeaderboardController::class, 'gameLeaderboard']);
    Route::get('/leaderboards/games/{game}/periods', [LeaderboardController::class, 'gamePeriods']);
    Route::get('/leaderboards/top-players', [LeaderboardController::class, 'topPlayers']);
    Route::get('/stats/share/{userId}', [LeaderboardController::class, 'shareStats']);
    
    // Word validation (public for Letter Leap and word games)
    Route::post('/words/validate', [WordValidationController::class, 'validateWord']);
    Route::get('/words/stats', [WordValidationController::class, 'getWordStats']);
    
    // GeoSprint questions (public for easy access)
    Route::get('/geo-questions', [GeoQuestionController::class, 'getGameQuestions']);
    Route::get('/geo-questions/category/{category}', [GeoQuestionController::class, 'getQuestionsByCategory']);
    Route::get('/geo-questions/stats', [GeoQuestionController::class, 'getStatistics']);
});

// Broadcasting authentication route (must be outside the v1 prefix)
Route::post('/broadcasting/auth', function (Request $request) {
    if (!$request->input('channel_name') || !$request->input('socket_id')) {
        return response()->json(['message' => 'Missing channel_name or socket_id'], 422);
    }

    try {
        return Broadcast::auth($request);
    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
        return response()->json(['message' => 'Forbidden'], 403);
    }
})->middleware(['auth:sanctum', 'sanctum.access', 'throttle:120,1']);

// Protected routes
Route::prefix('v1')->middleware(['auth:sanctum', 'sanctum.access'])->group(function () {
    // User management
    Route::get('/user', [UserController::class, 'profile']);
    Route::get('/users/{user}', [UserController::class, 'show']);
    Route::put('/user', [UserController::class, 'updateProfile']);
    Route::post('/user/claim-daily-bonus', [UserController::class, 'claimDailyBonus']);
    Route::get('/user/badge', [UserController::class, 'badge']);
    Route::get('/user/daily', [UserController::class, 'daily']);
    Route::post('/user/daily/missions/{key}/claim', [UserController::class, 'claimMission'])->middleware('throttle:30,1');
    Route::post('/auth/refresh', [AuthController::class, 'refresh']);
    Route::delete('/auth/logout', [AuthController::class, 'logout']);
    
    // Profile management
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::post('/profile/username', [ProfileController::class, 'updateUsername']);
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar']);
    Route::post('/profile/check-username', [ProfileController::class, 'checkUsername']);
    
    // Mines specific routes (must come before generic game routes)
    Route::post('/games/mines/start', [MinesController::class, 'start'])->middleware('active.subscription');
    Route::post('/games/mines/{round}/reveal', [MinesController::class, 'reveal']);
    Route::post('/games/mines/{round}/cashout', [MinesController::class, 'cashOut']);
    Route::post('/games/mines/{round}/forfeit', [MinesController::class, 'forfeit']);
    Route::post('/games/mines/{round}/flag', [MinesController::class, 'useFlag']);
    Route::get('/games/mines/history', [MinesController::class, 'history']);
    
    // Sum Chaser specific routes
    Route::post('/games/sum-chaser/start', [SumChaserController::class, 'start'])->middleware('active.subscription');
    Route::post('/games/sum-chaser/{round}/predict', [SumChaserController::class, 'predict']);
    Route::post('/games/sum-chaser/{round}/cashout', [SumChaserController::class, 'cashOut']);
    Route::post('/games/sum-chaser/{round}/forfeit', [SumChaserController::class, 'forfeit']);
    Route::get('/games/sum-chaser/history', [SumChaserController::class, 'history']);

    // Multiplayer routes
    Route::prefix('multiplayer')->middleware(['active.subscription', 'room.lock', 'throttle:multiplayer-actions'])->group(function () {
        Route::get('/rooms', [MultiplayerController::class, 'index']);
        Route::get('/my-active-room', [MultiplayerController::class, 'getMyActiveRoom']);
        Route::post('/quick-match', [MultiplayerController::class, 'quickMatch']);
        Route::get('/open', [MultiplayerController::class, 'open']);
        Route::post('/join-any', [MultiplayerController::class, 'joinAny']);
        Route::post('/rooms', [MultiplayerController::class, 'create'])->middleware('throttle:multiplayer-room-create');
        Route::get('/rooms/{roomCode}', [MultiplayerController::class, 'show']);
        Route::post('/rooms/{roomCode}/join', [MultiplayerController::class, 'join']);
        Route::post('/rooms/{roomCode}/leave', [MultiplayerController::class, 'leave']);
        Route::post('/rooms/{roomCode}/ready', [MultiplayerController::class, 'ready']);
        Route::post('/rooms/{roomCode}/shuffle-players', [MultiplayerController::class, 'shufflePlayers']);
        Route::post('/rooms/{roomCode}/bet', [MultiplayerController::class, 'placeBet']);
        Route::post('/rooms/{roomCode}/propose-bet', [MultiplayerController::class, 'proposeBet']);
        Route::post('/rooms/{roomCode}/respond-bet', [MultiplayerController::class, 'respondToBetProposal']);
        Route::post('/rooms/{roomCode}/start', [MultiplayerController::class, 'start']);
        Route::post('/rooms/{roomCode}/progress', [MultiplayerController::class, 'updateProgress']);
        Route::post('/rooms/{roomCode}/finish', [MultiplayerController::class, 'finish']);
        Route::post('/rooms/{roomCode}/invite', [MultiplayerController::class, 'invite']);
        Route::post('/rooms/{roomCode}/replay', [MultiplayerController::class, 'initiateReplay']);
        Route::post('/rooms/{roomCode}/replay/respond', [MultiplayerController::class, 'respondToReplay']);
        Route::get('/invitations', [MultiplayerController::class, 'invitations']);
        Route::post('/invitations/{invitationId}/respond', [MultiplayerController::class, 'respondToInvitation']);
        Route::get('/history', [MultiplayerController::class, 'history']);
        
        // Multiplayer CodeBreaker specific routes
        Route::prefix('codebreaker')->group(function () {
            Route::post('/rooms/{roomCode}/start', [MultiplayerCodeBreakerController::class, 'start']);
            Route::post('/rooms/{roomCode}/guess', [MultiplayerCodeBreakerController::class, 'guess']);
            Route::post('/rooms/{roomCode}/hint', [MultiplayerCodeBreakerController::class, 'hint']);
            Route::post('/rooms/{roomCode}/forfeit', [MultiplayerCodeBreakerController::class, 'forfeit']);
            Route::get('/rooms/{roomCode}/status', [MultiplayerCodeBreakerController::class, 'status']);
        });

        // Every game built on the shared framework (Quiz Duel, Closest Wins, ...)
        Route::prefix('play')->group(function () {
            Route::post('/rooms/{roomCode}/start', [GameRoomController::class, 'start']);
            Route::post('/rooms/{roomCode}/action', [GameRoomController::class, 'action']);
            Route::post('/rooms/{roomCode}/report', [GameRoomController::class, 'report'])->middleware('throttle:20,1');
            Route::get('/rooms/{roomCode}/state', [GameRoomController::class, 'state']);
        });

        // Multiplayer Crazy card game specific routes
        Route::prefix('crazy')->group(function () {
                    Route::post('/rooms/{roomCode}/start', [MultiplayerCrazyController::class, 'start']);
        Route::post('/rooms/{roomCode}/play-card', [MultiplayerCrazyController::class, 'playCard']);
        Route::post('/rooms/{roomCode}/draw-card', [MultiplayerCrazyController::class, 'drawCard']);
        Route::post('/rooms/{roomCode}/qeregn', [MultiplayerCrazyController::class, 'sayQeregn']);
        Route::post('/rooms/{roomCode}/yelegnm', [MultiplayerCrazyController::class, 'sayYelegnm']);
        Route::post('/rooms/{roomCode}/crazy', [MultiplayerCrazyController::class, 'sayCrazy']);
        Route::post('/rooms/{roomCode}/face-penalty', [MultiplayerCrazyController::class, 'facePenalty']);
        Route::post('/rooms/{roomCode}/replay', [MultiplayerCrazyController::class, 'initiateReplay']);
        Route::get('/rooms/{roomCode}/status', [MultiplayerCrazyController::class, 'status']);
        });
    });
    
    // Game management
    Route::post('/games/{game}/start', [GameController::class, 'startRound'])->middleware('active.subscription');
    Route::post('/games/{game}/submit', [GameController::class, 'submitRound']);
    Route::get('/games/{game}/rounds', [GameController::class, 'userRounds']);
    
    // Code Breaker specific routes
    Route::post('/codebreaker/guess', [CodeBreakerController::class, 'makeGuess']);
    Route::post('/codebreaker/hint', [CodeBreakerController::class, 'getHint']);
    Route::post('/codebreaker/timeout', [CodeBreakerController::class, 'handleTimeout']);
    Route::get('/codebreaker/state/{round}', [CodeBreakerController::class, 'getGameState']);
    
    // Hangman specific routes
    Route::post('/hangman/start', [HangmanController::class, 'startRound'])->middleware('active.subscription');
    Route::post('/hangman/guess', [HangmanController::class, 'processGuess']);
    Route::post('/hangman/submit', [HangmanController::class, 'submitRound']);
    Route::post('/hangman/hint', [HangmanController::class, 'getHint']);
    
    // GeoSprint streak tracking (requires authentication)
    // Word Grid Blitz and Letter Leap: the server holds the letters and the score
    Route::post('/word-rounds/word', [\App\Http\Controllers\Api\WordRoundController::class, 'word'])->middleware('throttle:180,1');
    Route::post('/word-rounds/shuffle', [\App\Http\Controllers\Api\WordRoundController::class, 'shuffle'])->middleware('throttle:30,1');
    // Solo Word Race: one guess at a time, marked on the server
    Route::post('/word-race-solo/guess', [\App\Http\Controllers\Api\SoloWordRaceController::class, 'guess'])->middleware('throttle:60,1');

    Route::get('/word-rounds/state', [\App\Http\Controllers\Api\WordRoundController::class, 'state']);

    Route::get('/geo-questions/round-state', [GeoQuestionController::class, 'roundState']);
    Route::post('/geo-questions/answer', [GeoQuestionController::class, 'answer'])->middleware('throttle:120,1');
    Route::post('/geo-questions/update-streak', [GeoQuestionController::class, 'updateStreakData']);
    Route::get('/geo-questions/user-stats', [GeoQuestionController::class, 'getUserStats']);
    
    // Transactions
    Route::get('/transactions', [TransactionController::class, 'index']);
    Route::post('/transactions/purchase-tokens', [TransactionController::class, 'purchaseTokens']);

    // Marketplace
    Route::get('/marketplace/items', [MarketplaceController::class, 'items']);
    Route::post('/marketplace/purchase', [MarketplaceController::class, 'purchase']);
    Route::get('/marketplace/purchases', [MarketplaceController::class, 'purchases']);
    
    // User-specific leaderboard and stats (require authentication)
    Route::get('/leaderboards/games/{game}/rank', [LeaderboardController::class, 'playerRank']);
    Route::get('/leaderboards/player/stats', [LeaderboardController::class, 'playerStats']);
    
    // Player stats by player ID
    Route::get('/stats/player/{playerId}', [PlayerStatsController::class, 'getPlayerStats']);
    
});
