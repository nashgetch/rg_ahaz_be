<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\MultiplayerRoom;
use App\Models\MultiplayerParticipant;
use App\Models\User;
use App\Services\StrictBettingService;
use App\Events\InvitationReceived;
use App\Events\RoomStateChanged;
use App\Support\RoomLock;
use Illuminate\Support\Facades\Cache;
use App\Multiplayer\GameRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class MultiplayerController extends Controller
{
    protected StrictBettingService $bettingService;

    public function __construct(StrictBettingService $bettingService)
    {
        $this->bettingService = $bettingService;
    }

    /**
     * Get list of available multiplayer rooms
     */
    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();
        $showAll = $request->get('show_all', false);

        if ($showAll) {
            // Show all public joinable rooms
            $query = MultiplayerRoom::with(['host:id,name', 'game:id,title,slug', 'participants.user:id,name'])
                ->public()
                ->joinable()
                // Matchmaking rooms fill themselves; they are not for browsing.
                ->where(fn ($q) => $q->whereNull('game_config->quick_match')->orWhere('game_config->quick_match', false))
                ->orderBy('created_at', 'desc');
        } else {
            // Show only rooms user is in or invited to
            $query = MultiplayerRoom::with(['host:id,name', 'game:id,title,slug', 'participants.user:id,name'])
                ->where(function ($q) use ($user) {
                    $q->whereHas('participants', function ($participantQuery) use ($user) {
                        $participantQuery->where('user_id', $user->id);
                    })
                    ->orWhereHas('invitations', function ($inviteQuery) use ($user) {
                        $inviteQuery->where('user_id', $user->id);
                    });
                })
                ->orderBy('created_at', 'desc');
        }

        if ($request->has('game_id')) {
            $query->where('game_id', $request->game_id);
        }

        $rooms = $query->paginate(20);

        // Add user participation status to each room
        $roomsData = $rooms->items();
        foreach ($roomsData as $room) {
            $userParticipant = $room->participants->where('user_id', $user->id)->first();
            $room->user_status = $userParticipant ? 'joined' : 'not_joined';
            $room->is_user_host = $userParticipant ? $userParticipant->is_host : false;
        }

        return response()->json([
            'success' => true,
            'data' => $roomsData,
            'pagination' => [
                'current_page' => $rooms->currentPage(),
                'total_pages' => $rooms->lastPage(),
                'total_items' => $rooms->total(),
                'per_page' => $rooms->perPage()
            ]
        ]);
    }

    /**
     * Open games: every public room that is waiting with a free seat, whether
     * its host tapped "play now" or made a room. This is what lets one player
     * see another who is looking for an opponent, and join them.
     */
    public function open(Request $request): JsonResponse
    {
        $user = Auth::user();

        $rooms = $this->openRoomsFor($user)
            ->when($request->filled('game_id'), fn ($q) => $q->where('game_id', (int) $request->game_id))
            ->with(['host:id,name', 'game:id,title,slug,token_cost,config'])
            ->limit(30)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $rooms->map(fn (MultiplayerRoom $room) => [
                'room_code' => $room->room_code,
                'room_name' => $room->room_name,
                'quick_match' => (bool) ($room->game_config['quick_match'] ?? false),
                'variant' => $room->game_config['options']['variant'] ?? null,
                'current_players' => (int) $room->current_players,
                'max_players' => (int) $room->max_players,
                'host' => ['name' => $room->host?->name],
                'game' => [
                    'id' => $room->game->id,
                    'slug' => $room->game->slug,
                    'title' => $room->game->title,
                    'token_cost' => (int) $room->game->token_cost,
                    'winner_prize' => (int) $room->game->getConfigValue('winner_prize', 0),
                ],
                'waiting_since' => $room->created_at,
            ])->values(),
        ]);
    }

    /**
     * Join any open game: the one that has been waiting longest and that the
     * player can afford. Optionally only for one game.
     */
    public function joinAny(Request $request): JsonResponse
    {
        $data = $request->validate(['game_id' => 'sometimes|integer|exists:games,id']);
        $user = Auth::user();

        if ($seated = $this->seatedElsewhere($user)) {
            return $seated;
        }

        $candidates = $this->openRoomsFor($user)
            ->when(isset($data['game_id']), fn ($q) => $q->where('game_id', $data['game_id']))
            ->with('game')
            ->limit(10)
            ->get();

        foreach ($candidates as $candidate) {
            if (!$user->canAffordWithLocked((int) $candidate->game->token_cost)) {
                continue;
            }

            try {
                // The room may fill or close between listing it and reaching it: try the next.
                $response = RoomLock::block($candidate->room_code, fn () => $this->join($request, $candidate->room_code));
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                continue;
            }

            if ($response->isSuccessful()) {
                RoomStateChanged::send($candidate->room_code, 'join', $user->id, $user->name);

                return $response;
            }
        }

        return response()->json([
            'success' => false,
            'message' => 'Nobody is waiting for a game right now. Start one and others can join you.',
        ], 404);
    }

    /** Public rooms that are waiting, have a free seat and do not already hold this player. Longest wait first. */
    private function openRoomsFor(User $user)
    {
        return MultiplayerRoom::query()
            ->public()
            ->joinable()
            ->whereNull('password')
            ->whereHas('game', fn ($q) => $q->where('enabled', true))
            ->whereDoesntHave('participants', fn ($q) => $q->where('user_id', $user->id))
            ->orderBy('created_at');
    }

    /**
     * A 409 pointing at the room the player is already seated in, or null.
     * One seat at a time: the app offers to go back to that room or to leave
     * it (a forfeit, once it has started) and carry on with the new one.
     */
    private function seatedElsewhere(User $user, ?int $exceptRoomId = null): ?JsonResponse
    {
        $current = MultiplayerParticipant::query()
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['invited', 'finished'])
            ->when($exceptRoomId, fn ($q) => $q->where('room_id', '!=', $exceptRoomId))
            ->whereHas('room', fn ($q) => $q->whereIn('status', ['waiting', 'starting', 'in_progress']))
            ->with(['room:id,room_code,status,game_id', 'room.game:id,title,slug'])
            ->latest('id')
            ->first();

        if (!$current?->room) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'You are already in a room. Finish or leave it first.',
            'data' => [
                'seated_elsewhere' => true,
                'room_code' => $current->room->room_code,
                'room_status' => $current->room->status,
                'game_title' => $current->room->game?->title,
                'game_slug' => $current->room->game?->slug,
            ],
        ], 409);
    }

    /**
     * Take a seat in a "play now" room: the entry fee is paid and the player
     * is ready at once, and the game starts by itself when the last seat
     * fills. The caller holds the room lock.
     *
     * @return bool whether the game started
     */
    private function seatInQuickRoom(MultiplayerRoom $room, User $user, ?MultiplayerParticipant $invited = null): bool
    {
        return DB::transaction(function () use ($room, $user, $invited) {
            if ($invited) {
                $invited->update(['status' => 'joined', 'joined_at' => now()]);
                $room->increment('current_players');
                $participant = $invited;
            } else {
                $participant = $room->addParticipant($user);
            }

            $user->spendTokens((int) $room->game->token_cost, "Multiplayer {$room->game->title} - Entry Fee");
            $participant->markReady();

            $room->refresh();

            return $room->noteQuickSeat();
        });
    }

    /** Give back a stake a player locked for this room before it started. */
    private function releaseStake(MultiplayerRoom $room, MultiplayerParticipant $participant): void
    {
        $stake = (float) ($participant->locked_tokens ?? 0);
        if ($stake <= 0 || !$participant->user) {
            return;
        }

        $participant->user->unlockTokensFromBet($stake);
        $participant->update(['locked_tokens' => 0, 'bet_amount' => 0]);
        $remainingPool = max(0, (float) $room->total_bet_pool - $stake);
        $room->update([
            'total_bet_pool' => $remainingPool,
            'has_active_bets' => $remainingPool > 0,
        ]);
    }

    /**
     * Get user's active room if they're in one
     */
    public function getMyActiveRoom(): JsonResponse
    {
        $user = Auth::user();
        
        $activeParticipant = MultiplayerParticipant::with(['room.game:id,title,slug', 'room.host:id,name'])
            ->where('user_id', $user->id)
            ->whereNotIn('status', ['invited', 'finished'])
            ->whereHas('room', function ($query) {
                $query->whereIn('status', ['waiting', 'starting', 'in_progress']);
            })
            ->latest('id')
            ->first();

        if (!$activeParticipant) {
            return response()->json([
                'success' => true,
                'data' => null
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'room_code' => $activeParticipant->room->room_code,
                'room_name' => $activeParticipant->room->room_name,
                'game' => $activeParticipant->room->game,
                'status' => $activeParticipant->room->status,
                'is_host' => $activeParticipant->is_host
            ]
        ]);
    }

    /**
     * Create a new multiplayer room
     */
    public function create(Request $request): JsonResponse
    {
        // Convert empty password to null for proper validation
        if ($request->password === '') {
            $request->merge(['password' => null]);
        }

        $validator = Validator::make($request->all(), [
            'game_id' => 'required|exists:games,id',
            'room_name' => 'required|string|max:100',
            'description' => 'nullable|string|max:500',
            'max_players' => 'required|integer|min:2|max:8',
            'game_duration' => 'required|in:rush,normal',
            'is_private' => 'boolean',
            'password' => 'nullable|string|min:4|max:20',
            'options' => 'sometimes|array',
            'options.variant' => 'sometimes|string|max:30',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $user = Auth::user();
        $game = Game::find($request->game_id);

        if (!$game) {
            return response()->json([
                'success' => false,
                'message' => 'Game not found'
            ], 404);
        }

        // One active lobby/match at a time (waiting | starting | in_progress).
        if ($seated = $this->seatedElsewhere($user)) {
            return $seated;
        }

        // Check if user can start a new game (strict betting enforcement)
        $canPlay = $this->bettingService->canUserStartNewGame($user);
        if (!$canPlay['can_play']) {
            return response()->json([
                'success' => false,
                'message' => $canPlay['message'],
                'reason' => $canPlay['reason'],
                'data' => $canPlay
            ], 400);
        }

        // Check if user has enough tokens
        \Log::info('User tokens balance: ' . $user->tokens_balance);
        \Log::info('Game token cost: ' . $game->token_cost);
        $tokenCost = (int) $game->token_cost;   
        if (!$user->canAffordWithLocked($tokenCost)) {
            return response()->json([
                'success' => false,
                'message' => 'Insufficient available tokens to create room (some tokens may be locked in other games)'
            ], 400);
        }

        // Create room
        $durationMinutes = $request->game_duration === 'rush' ? 3 : 5;
        $room = MultiplayerRoom::create([
            'host_user_id' => $user->id,
            'game_id' => $request->game_id,
            'room_name' => $request->room_name,
            'description' => $request->description,
            // Never more seats than the game can hold (a duel is two players).
            'max_players' => min((int) $request->max_players, (int) $game->getConfigValue('max_players', 8)),
            'current_players' => 0,
            'status' => 'waiting',
            'game_duration' => $request->game_duration,
            'duration_minutes' => $durationMinutes,
            'is_private' => $request->is_private ?? false,
            'password' => $request->password ? Hash::make($request->password) : null,
            'game_config' => array_merge($game->config ?? [], ['options' => $this->roomOptions($game, (array) $request->input('options', []))]),
        ]);

        // Add host as first participant
        $room->addParticipant($user, true);

        return response()->json([
            'success' => true,
            'message' => 'Room created successfully',
            'data' => [
                'room' => $room->load(['host:id,name', 'game:id,title,slug,mechanic', 'participants.user:id,name']),
                'share_url' => $room->getShareUrl()
            ]
        ]);
    }

    /**
     * "Play now": pair the player with someone already waiting for the same
     * game (and rules), or open a room and wait for the next player. There is
     * nothing to set up: the entry fee is paid on joining and the game starts
     * by itself the moment the room has its players.
     */
    public function quickMatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'game_id' => 'required|integer|exists:games,id',
            'options' => 'sometimes|array',
            'options.variant' => 'sometimes|string|max:30',
        ]);

        $user = Auth::user();
        $game = Game::find($data['game_id']);

        // Crazy runs on its own controller but is dealt the same way once the room starts.
        if (!$game->enabled || !(GameRegistry::has($game->slug) || $game->slug === 'crazy')) {
            return response()->json(['success' => false, 'message' => 'Play now is not available for this game.'], 400);
        }

        // Already seated somewhere? The app asks whether to go back there or leave it.
        if ($seated = $this->seatedElsewhere($user)) {
            return $seated;
        }

        $canPlay = $this->bettingService->canUserStartNewGame($user);
        if (!$canPlay['can_play']) {
            return response()->json(['success' => false, 'message' => $canPlay['message'], 'reason' => $canPlay['reason']], 400);
        }

        $entryFee = (int) $game->token_cost;
        if (!$user->canAffordWithLocked($entryFee)) {
            return response()->json(['success' => false, 'message' => "You need {$entryFee} tokens to play this game."], 400);
        }

        $options = $this->roomOptions($game, (array) ($data['options'] ?? []));
        $seats = max(2, (int) $game->getConfigValue('quick_match_players', 2));

        try {
            // One matchmaker per game at a time, so two players arriving together
            // are paired with each other instead of each opening an empty room.
            [$room, $started] = Cache::lock("quick-match:{$game->id}", 10)->block(5, function () use ($user, $game, $options, $seats, $entryFee) {
                $open = MultiplayerRoom::query()
                    ->where('game_id', $game->id)
                    ->where('status', 'waiting')
                    ->where('is_private', false)
                    ->where('game_config->quick_match', true)
                    ->when(isset($options['variant']), fn ($q) => $q->where('game_config->options->variant', $options['variant']))
                    ->whereColumn('current_players', '<', 'max_players')
                    ->whereDoesntHave('participants', fn ($q) => $q->where('user_id', $user->id))
                    ->orderBy('created_at')
                    ->first();

                $room = $open ?? MultiplayerRoom::create([
                    'host_user_id' => $user->id,
                    'game_id' => $game->id,
                    'room_name' => $game->title,
                    'max_players' => $seats,
                    'current_players' => 0,
                    'status' => 'waiting',
                    'game_duration' => 'normal',
                    'duration_minutes' => 5,
                    'is_private' => false,
                    'game_config' => array_merge($game->config ?? [], ['options' => $options, 'quick_match' => true]),
                ]);

                // Seat the player under the room's own lock, like any other room action.
                return RoomLock::block($room->room_code, function () use ($room, $user, $game, $entryFee, $open) {
                    $room->refresh();

                    return DB::transaction(function () use ($room, $user, $game, $entryFee, $open) {
                        $participant = $room->addParticipant($user, $open === null);
                        $user->spendTokens($entryFee, "Multiplayer {$game->title} - Entry Fee");
                        $participant->markReady();

                        $room->refresh();
                        $started = $room->noteQuickSeat();

                        return [$room, $started];
                    });
                });
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return response()->json(['success' => false, 'message' => 'Matchmaking is busy. Please try again.'], 409);
        }

        RoomStateChanged::send($room->room_code, $started ? 'start' : 'join', $user->id, $user->name);

        return response()->json([
            'success' => true,
            'message' => $started ? 'Opponent found!' : 'Looking for an opponent...',
            'data' => ['room_code' => $room->room_code, 'matched' => $started, 'status' => $room->fresh()->status],
        ]);
    }

    /**
     * Get room details (access-controlled; private rooms require membership / invite).
     */
    public function show(Request $request, string $roomCode): JsonResponse
    {
        $user = Auth::user();
        $room = MultiplayerRoom::with(['host:id,name', 'game:id,title,slug,mechanic,token_cost', 'participants.user:id,name'])
            ->where('room_code', $roomCode)
            ->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found',
            ], 404);
        }

        $participant = $room->participants()->where('user_id', $user->id)->first();

        // A gathering quick-match room whose countdown ran out starts now:
        // whichever seated player looks first starts it for everyone.
        if ($participant && $room->status === 'waiting' && !empty($room->game_config['gather_until'])) {
            RoomLock::attempt($room->room_code, function () use ($room, $user) {
                $room->refresh();
                if ($room->startIfGathered()) {
                    RoomStateChanged::send($room->room_code, 'start', $user->id, $user->name);
                }
            });
            $room->refresh()->load(['host:id,name', 'game:id,title,slug,mechanic,token_cost', 'participants.user:id,name']);
        }

        if ($participant) {
            return response()->json([
                'success' => true,
                'data' => array_merge($room->toArray(), ['allows_bets' => $this->allowsBets($room)]),
            ]);
        }

        // Anyone holding the room code may see the join preview (never the
        // players or game state). A private room is protected by its password,
        // which the join endpoint checks.
        $joinablePublicPreview = $room->status === 'waiting'
            && $room->current_players < $room->max_players;

        if (!$joinablePublicPreview) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have access to this room',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $this->buildPublicRoomPreview($room),
        ]);
    }

    /**
     * Minimal room payload for join links (no participant list, no game state).
     */
    private function buildPublicRoomPreview(MultiplayerRoom $room): array
    {
        $game = $room->game;

        return [
            'id' => $room->id,
            'room_code' => $room->room_code,
            'room_name' => $room->room_name,
            'description' => $room->description,
            'status' => $room->status,
            'max_players' => $room->max_players,
            'current_players' => $room->current_players,
            'is_private' => $room->is_private,
            'requires_password' => $room->is_private && !empty($room->password),
            'game_duration' => $room->game_duration,
            'quick_match' => (bool) ($room->game_config['quick_match'] ?? false),
            'host' => $room->host,
            'game' => $game,
            'entry_fee' => $game?->token_cost ?? 0,
            'participants' => [],
        ];
    }

    /**
     * Join a multiplayer room
     */
    public function join(Request $request, string $roomCode): JsonResponse
    {
        $room = MultiplayerRoom::with('game')->where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        $user = Auth::user();

        // One seat at a time, whatever kind of room this is.
        if ($seated = $this->seatedElsewhere($user, $room->id)) {
            return $seated;
        }

        // Check if user can start a new game (strict betting enforcement)
        $canPlay = $this->bettingService->canUserStartNewGame($user);
        if (!$canPlay['can_play']) {
            return response()->json([
                'success' => false,
                'message' => $canPlay['message'],
                'reason' => $canPlay['reason'],
                'data' => $canPlay
            ], 400);
        }

        if (!$room->canJoin($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot join this room'
            ], 400);
        }

        // Check password for private rooms
        if ($room->is_private && $room->password) {
            $validator = Validator::make($request->all(), [
                'password' => 'required|string'
            ]);

            if ($validator->fails() || !Hash::check($request->password, $room->password)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid room password'
                ], 401);
            }
        }

        // Check if user has enough tokens
        $tokenCost = (int) $room->game->token_cost;
        if (!$user->canAffordWithLocked($tokenCost)) {
            return response()->json([
                'success' => false,
                'message' => 'Insufficient available tokens to join room (some tokens may be locked in other games)'
            ], 400);
        }

        // A "play now" room has nothing to set up: joining it is playing.
        if ($room->game_config['quick_match'] ?? false) {
            $started = $this->seatInQuickRoom($room, $user);

            return response()->json([
                'success' => true,
                'message' => $started ? 'Opponent found!' : 'You are in. Waiting for one more player...',
                'data' => ['room_code' => $room->room_code, 'matched' => $started, 'quick_match' => true, 'status' => $room->fresh()->status],
            ]);
        }

        // Add participant (tokens will be deducted when they mark as ready)
        $room->addParticipant($user);

        return response()->json([
            'success' => true,
            'message' => 'Successfully joined room. Mark yourself as ready to pay entry fee and start playing.',
            'data' => $room->load(['host:id,name', 'game:id,title,slug,mechanic', 'participants.user:id,name'])
        ]);
    }

    /**
     * Leave a multiplayer room
     */
    public function leave(string $roomCode): JsonResponse
    {
        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        $user = Auth::user();
        $participant = $room->participants()->where('user_id', $user->id)->first();
        
        if (!$participant) {
            return response()->json([
                'success' => false,
                'message' => 'You are not in this room'
            ], 400);
        }

        // Leaving a running game is a forfeit: the game carries on (or ends)
        // without this player, their seat stays on record for the result, and
        // any stake they put in stays in the pot for the winner.
        if (in_array($room->status, ['starting', 'in_progress'], true)) {
            $controller = match ($room->game?->slug) {
                'crazy' => app(MultiplayerCrazyController::class),
                'codebreaker' => app(MultiplayerCodeBreakerController::class),
                default => GameRegistry::has($room->game?->slug) ? app(GameRoomController::class) : null,
            };

            $controller?->abandon($room, $user->id);

            // Whatever the game made of it (some only take a forfeit mid-play),
            // the player no longer holds a seat here and is free to play on.
            $room->participants()
                ->where('user_id', $user->id)
                ->whereNotIn('status', ['invited', 'finished'])
                ->update([
                    'status' => 'finished',
                    'abandoned_game' => true,
                    'abandoned_at' => now(),
                    'finished_at' => now(),
                ]);

            return response()->json([
                'success' => true,
                'message' => 'You left the game and forfeited it.'
            ]);
        } else {
            $message = 'Successfully left room';

            if ($room->status === 'waiting') {
                DB::transaction(function () use ($room, $participant, $user, &$message) {
                    // Nothing has been played yet: release the stake locked for this room...
                    $this->releaseStake($room, $participant);

                    // ...and give back the entry fee paid when readying up.
                    $entryFee = (int) $room->game->token_cost;
                    if ($participant->status === 'ready' && $entryFee > 0) {
                        $user->awardTokens($entryFee, 'refund', "Multiplayer {$room->game->title} - Entry Fee refund", [
                            'room_code' => $room->room_code,
                        ]);
                        $message = 'Left room. Entry fee of ' . $entryFee . ' tokens refunded.';
                    }
                });
            }
        }
        
        if (!$room->removeParticipant($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to remove participant'
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $message
        ]);
    }

    /**
     * Mark participant as ready
     */
    public function ready(string $roomCode): JsonResponse
    {
        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        $participant = $room->participants()->where('user_id', Auth::id())->first();

        if (!$participant) {
            return response()->json([
                'success' => false,
                'message' => 'You are not in this room'
            ], 400);
        }

        // Check if already ready to prevent double token deduction
        if ($participant->status === 'ready') {
            return response()->json([
                'success' => true,
                'message' => 'Already marked as ready',
                'data' => $room->load(['participants.user:id,name'])
            ]);
        }

        if ($room->status !== 'waiting' || $participant->status !== 'joined') {
            return response()->json([
                'success' => false,
                'message' => 'You can only ready up while the room is waiting to start'
            ], 400);
        }

        $user = Auth::user()->fresh();
        $tokenCost = (int) $room->game->token_cost;

        // Check if user has enough tokens (tokens locked in a bet are not spendable)
        if (!$user->canAffordWithLocked($tokenCost)) {
            return response()->json([
                'success' => false,
                'message' => 'Insufficient tokens to ready up. You need ' . $tokenCost . ' tokens to play.'
            ], 400);
        }

        // Deduct entry tokens when marking as ready
        $user->spendTokens($tokenCost, "Multiplayer {$room->game->title} - Entry Fee");

        // Mark as ready
        $participant->markReady();

        return response()->json([
            'success' => true,
            'message' => 'Marked as ready. Entry fee of ' . $tokenCost . ' tokens deducted.',
            'data' => $room->load(['participants.user:id,name'])
        ]);
    }

    /**
     * Shuffle player order (Host only, only when not all players are ready)
     */
    public function shufflePlayers(string $roomCode): JsonResponse
    {
        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        $participant = $room->participants()->where('user_id', Auth::id())->first();

        if (!$participant) {
            return response()->json([
                'success' => false,
                'message' => 'You are not in this room'
            ], 400);
        }

        // Only host can shuffle players
        if (!$participant->is_host) {
            return response()->json([
                'success' => false,
                'message' => 'Only the host can shuffle player order'
            ], 403);
        }

        // Can only shuffle when room is waiting
        if ($room->status !== 'waiting') {
            return response()->json([
                'success' => false,
                'message' => 'Cannot shuffle players after game has started'
            ], 400);
        }

        // Check if all players are ready - if so, no shuffling allowed
        $participants = $room->participants()->get();
        $allReady = $participants->every(function ($p) {
            return $p->status === 'ready';
        });

        if ($allReady) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot shuffle players when all players are ready'
            ], 400);
        }

        // Shuffle the participants by updating their created_at timestamps
        // This changes their order when queried
        $shuffledIds = $participants->pluck('id')->shuffle();
        $baseTime = now();
        
        foreach ($shuffledIds as $index => $participantId) {
            \DB::table('multiplayer_participants')
                ->where('id', $participantId)
                ->update(['created_at' => $baseTime->copy()->addSeconds($index)]);
        }


        return response()->json([
            'success' => true,
            'message' => 'Player order shuffled successfully',
            'data' => $room->fresh()->load(['participants.user:id,name'])
        ]);
    }

    /**
     * Place a bet for the multiplayer game
     */
    public function placeBet(Request $request, string $roomCode): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'bet_amount' => 'required|integer|min:5|max:50|in:5,10,15,20,30,40,50'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid bet amount',
                'errors' => $validator->errors()
            ], 422);
        }

        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        $participant = $room->participants()->where('user_id', Auth::id())->first();

        if (!$participant) {
            return response()->json([
                'success' => false,
                'message' => 'You are not in this room'
            ], 400);
        }

        if ($room->status !== 'waiting') {
            return response()->json([
                'success' => false,
                'message' => 'Cannot place bets after game has started'
            ], 400);
        }

        $user = Auth::user();
        $betAmount = $request->bet_amount;

        // Check if user has enough XP
        if ($user->experience < $betAmount) {
            return response()->json([
                'success' => false,
                'message' => 'Insufficient XP to place this bet'
            ], 400);
        }

        // Check if user already placed a bet
        if ($participant->bet_amount > 0) {
            return response()->json([
                'success' => false,
                'message' => 'You have already placed a bet'
            ], 400);
        }

        // Deduct XP and place bet
        $user->decrement('experience', $betAmount);
        $participant->update(['bet_amount' => $betAmount]);

        // Calculate total pot
        $totalPot = $room->participants()->sum('bet_amount');

        return response()->json([
            'success' => true,
            'message' => "Bet of {$betAmount} tokens placed successfully",
            'data' => [
                'bet_amount' => $betAmount,
                'total_pot' => $totalPot,
                'remaining_tokens' => $user->fresh()->tokens_balance
            ]
        ]);
    }

    /**
     * Propose a bet for all players in the room
     */
    public function proposeBet(Request $request, string $roomCode): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'bet_amount' => 'required|integer|min:5|max:50|in:5,10,15,20,30,40,50'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid bet amount',
                'errors' => $validator->errors()
            ], 422);
        }

        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        $participant = $room->participants()->where('user_id', Auth::id())->first();

        if (!$participant) {
            return response()->json([
                'success' => false,
                'message' => 'You are not in this room'
            ], 400);
        }

        if (!$this->allowsBets($room)) {
            return response()->json([
                'success' => false,
                'message' => 'This game is played without bets'
            ], 400);
        }

        if ($room->status !== 'waiting') {
            return response()->json([
                'success' => false,
                'message' => 'Cannot propose bets after game preparation has started'
            ], 400);
        }

        $betAmount = $request->bet_amount;
        $proposer = Auth::user();

        // Check if proposer has enough tokens
        if ($proposer->tokens_balance < $betAmount) {
            return response()->json([
                'success' => false,
                'message' => 'You don\'t have enough tokens to propose this bet'
            ], 400);
        }

        // Check if there's already an active bet proposal
        $gameState = $room->game_state ?? [];
        if (isset($gameState['bet_proposal']) && $gameState['bet_proposal']['status'] === 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'There is already an active bet proposal'
            ], 400);
        }

        // Check if all players have enough XP for this bet
        $insufficientPlayers = [];
        foreach ($room->participants()->where('status', '!=', 'invited')->with('user')->get() as $p) {
            if (!$p->user->canAffordWithLocked((float) $betAmount)) {
                $insufficientPlayers[] = $p->user->name;
            }
        }

        if (!empty($insufficientPlayers)) {
            return response()->json([
                'success' => false,
                'message' => 'Some players don\'t have enough tokens: ' . implode(', ', $insufficientPlayers)
            ], 400);
        }

        // Create bet proposal
        $betProposal = [
            'amount' => $betAmount,
            'proposer_id' => $proposer->id,
            'proposer_name' => $proposer->name,
            'status' => 'pending',
            'responses' => [],
            'created_at' => now()->toISOString(),
            'expires_at' => now()->addMinutes(2)->toISOString() // 2 minute timeout
        ];

        // Auto-accept for proposer
        $betProposal['responses'][$proposer->id] = [
            'user_id' => $proposer->id,
            'username' => $proposer->name,
            'response' => 'accepted',
            'responded_at' => now()->toISOString()
        ];

        $room->update([
            'game_state' => array_merge($gameState, [
                'bet_proposal' => $betProposal
            ])
        ]);

        return response()->json([
            'success' => true,
            'message' => "Bet proposal of {$betAmount} XP sent to all players",
            'data' => [
                'bet_proposal' => $betProposal,
                'total_participants' => $room->participants()->where('status', '!=', 'invited')->count()
            ]
        ]);
    }

    /**
     * Respond to a bet proposal
     */
    public function respondToBetProposal(Request $request, string $roomCode): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'response' => 'required|in:accept,decline'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid response',
                'errors' => $validator->errors()
            ], 422);
        }

        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        $participant = $room->participants()->where('user_id', Auth::id())->first();

        if (!$participant) {
            return response()->json([
                'success' => false,
                'message' => 'You are not in this room'
            ], 400);
        }

        $gameState = $room->game_state ?? [];
        $betProposal = $gameState['bet_proposal'] ?? null;

        if (!$betProposal || $betProposal['status'] !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'No active bet proposal found'
            ], 400);
        }

        // Check if proposal has expired
        if (now()->isAfter($betProposal['expires_at'])) {
            // Mark as expired
            $betProposal['status'] = 'expired';
            $room->update([
                'game_state' => array_merge($gameState, [
                    'bet_proposal' => $betProposal
                ])
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Bet proposal has expired'
            ], 400);
        }

        $user = Auth::user();
        $response = $request->response === 'accept' ? 'accepted' : 'declined';

        // Check if user already responded
        if (isset($betProposal['responses'][$user->id])) {
            return response()->json([
                'success' => false,
                'message' => 'You have already responded to this bet proposal'
            ], 400);
        }

        // Add user's response
        $betProposal['responses'][$user->id] = [
            'user_id' => $user->id,
            'username' => $user->name,
            'response' => $response,
            'responded_at' => now()->toISOString()
        ];

        $totalParticipants = $room->participants()->where('status', '!=', 'invited')->count();
        $totalResponses = count($betProposal['responses']);
        $acceptedResponses = collect($betProposal['responses'])->where('response', 'accepted')->count();

        // Check if everyone has responded or someone declined
        if ($response === 'declined' || $acceptedResponses < $totalResponses) {
            if ($response === 'declined' || $totalResponses >= $totalParticipants) {
                // Bet proposal rejected
                $betProposal['status'] = 'rejected';
                $room->update([
                    'game_state' => array_merge($gameState, [
                        'bet_proposal' => $betProposal
                    ])
                ]);

                return response()->json([
                    'success' => true,
                    'message' => $response === 'declined' 
                        ? 'Bet proposal declined. Game will start without betting.'
                        : 'Not all players accepted the bet. Game will start without betting.',
                    'data' => [
                        'bet_proposal' => $betProposal,
                        'final_status' => 'rejected'
                    ]
                ]);
            }
        } elseif ($acceptedResponses >= $totalParticipants) {
            // All players accepted - implement the bet with strict enforcement
            $betProposal['status'] = 'accepted';
            
            // Use strict betting service to lock tokens and set up enforcement
            $this->bettingService->lockBetTokens($room, $betProposal['amount']);
            
            $room->refresh();
            $totalPot = $room->total_bet_pool;

            $room->update([
                'game_state' => array_merge($gameState, [
                    'bet_proposal' => $betProposal
                ])
            ]);

            return response()->json([
                'success' => true,
                'message' => "All players accepted! Bet of {$betProposal['amount']} Tokens is now active with strict enforcement.",
                'data' => [
                    'bet_proposal' => $betProposal,
                    'final_status' => 'accepted',
                    'total_pot' => $totalPot
                ]
            ]);
        }

        // Still waiting for more responses
        $room->update([
            'game_state' => array_merge($gameState, [
                'bet_proposal' => $betProposal
            ])
        ]);

        return response()->json([
            'success' => true,
            'message' => "Response recorded. Waiting for " . ($totalParticipants - $totalResponses) . " more player(s).",
            'data' => [
                'bet_proposal' => $betProposal,
                'responses_needed' => $totalParticipants - $totalResponses
            ]
        ]);
    }

    /**
     * Start the multiplayer game (host only)
     */
    public function start(Request $request, string $roomCode): JsonResponse
    {
        $room = MultiplayerRoom::with(['game', 'participants.user'])->where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        $participant = $room->participants()->where('user_id', Auth::id())->first();

        // A "play now" room need not wait for every seat or the countdown: once
        // two or more have paid in, any of them can start it with whoever is there.
        if ($room->game_config['quick_match'] ?? false) {
            return $this->startQuickRoomNow($room, $participant);
        }

        if (!$participant || !$participant->canStartGame()) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot start this game'
            ], 403);
        }

        $seated = $room->participants->where('status', '!=', 'invited');
        $ready = $seated->where('status', 'ready');
        $notReady = $seated->where('status', '!=', 'ready');

        if ($notReady->isNotEmpty()) {
            // The host need not wait on someone who sat down and went quiet:
            // with two or more paid in, the game can start without them. They
            // have paid nothing, so they simply lose the seat.
            $canLeaveOut = $request->boolean('without_unready')
                && $participant->status === 'ready'
                && $ready->count() >= 2;

            if (!$canLeaveOut) {
                return response()->json([
                    'success' => false,
                    'message' => 'All players must be ready before the game can start',
                    'data' => ['not_ready' => $notReady->map(fn ($p) => $p->user?->name)->filter()->values()],
                ], 400);
            }

            DB::transaction(function () use ($room, $notReady) {
                foreach ($notReady as $idle) {
                    $this->releaseStake($room, $idle);
                    if ($idle->user) {
                        $room->removeParticipant($idle->user);
                    }
                }
            });

            $room->refresh();
        }

        if (!$room->startGame()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot start game at this time'
            ], 400);
        }

        // Entry tokens are now deducted when players mark themselves as ready
        // No need to deduct tokens here anymore

        // Calculate total pot from participants' bet amounts
        $totalPot = $room->participants()->sum('bet_amount');

        return response()->json([
            'success' => true,
            'message' => 'Game started successfully',
            'data' => [
                'participants' => $room->load(['participants.user:id,name'])->participants,
                'total_pot' => $totalPot,
                'room_code' => $room->room_code,
                'status' => $room->status
            ]
        ]);
    }

    /**
     * Start a "play now" room at once with the players already in it (two or
     * more, every one of them paid in), instead of waiting for the gathering
     * countdown or the last seat. Pending invitations do not hold it up.
     */
    private function startQuickRoomNow(MultiplayerRoom $room, ?MultiplayerParticipant $participant): JsonResponse
    {
        if (!$participant || !in_array($participant->status, ['ready', 'playing'], true)) {
            return response()->json(['success' => false, 'message' => 'You cannot start this game'], 403);
        }

        // The route already holds this room's lock (room.lock), so a player
        // sitting down cannot slip in between this check and the start.
        $room->refresh();
        $outcome = match (true) {
            $room->status === 'in_progress' => 'already',
            $room->status !== 'waiting' => 'closed',
            $room->participants()->where('status', 'ready')->count() < 2 => 'alone',
            default => $room->startGame() ? 'started' : 'closed',
        };

        if ($outcome === 'alone') {
            return response()->json(['success' => false, 'message' => 'Wait for at least one more player to start.'], 400);
        }
        if ($outcome === 'closed') {
            return response()->json(['success' => false, 'message' => 'Cannot start game at this time'], 400);
        }

        if ($outcome === 'started') {
            $user = Auth::user();
            RoomStateChanged::send($room->room_code, 'start', $user->id, $user->name);
        }

        return response()->json([
            'success' => true,
            'message' => 'Game started successfully',
            'data' => ['room_code' => $room->room_code, 'status' => $room->fresh()->status],
        ]);
    }

    /**
     * Update game progress for a participant
     */
    public function updateProgress(Request $request, string $roomCode): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'progress' => 'required|array',
            'score' => 'nullable|integer'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        $participant = $room->participants()->where('user_id', Auth::id())->first();

        if (!$participant) {
            return response()->json([
                'success' => false,
                'message' => 'You are not in this room'
            ], 400);
        }


        // Crazy and Code Breaker are scored on the server by their own
        // controllers; a client may not report its own progress or score.
        if ($this->isServerAuthoritative($room)) {
            return response()->json([
                'success' => false,
                'message' => 'This game does not accept client-reported results'
            ], 400);
        }

        $participant->updateProgress($request->progress);
        
        if ($request->has('score')) {
            $participant->update(['score' => $request->score]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Progress updated',
            'data' => $participant->fresh()
        ]);
    }

    /**
     * Finish game for a participant
     */
    public function finish(Request $request, string $roomCode): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'final_score' => 'required|integer'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        $participant = $room->participants()->where('user_id', Auth::id())->first();

        if (!$participant) {
            return response()->json([
                'success' => false,
                'message' => 'You are not in this room'
            ], 400);
        }

        // Crazy and Code Breaker are scored on the server by their own
        // controllers; a client may not report its own progress or score.
        if ($this->isServerAuthoritative($room)) {
            return response()->json([
                'success' => false,
                'message' => 'This game does not accept client-reported results'
            ], 400);
        }

        // Use strict betting service to handle completion with enforcement
        $completionResult = $this->bettingService->handleGameCompletion($room, $participant, $request->final_score);
        
        // If game is not completed yet, just mark as finished
        if (!$completionResult['completed']) {
            $participant->markFinished($request->final_score);
        }
        
        // Award regular game tokens only when there is no betting pot.
        // Betting games already settle winnings through StrictBettingService.
        if ($completionResult['completed'] && $completionResult['winner'] && !$room->has_active_bets) {
            $winner = $completionResult['winner'];
            $tokensAwarded = min(5, $winner->score / 100); // Cap at 5 tokens
            if ($tokensAwarded > 0) {
                $winner->user->awardTokens((int) $tokensAwarded, 'prize', "Multiplayer {$room->game->title} Winner");
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Game finished',
            'data' => [
                'room' => $room->fresh()->load(['participants.user:id,name', 'winner:id,name']),
                'your_rank' => $participant->fresh()->final_rank,
                'completion_result' => $completionResult
            ]
        ]);
    }

    /**
     * Invite a user to the room by username
     */
    public function invite(Request $request, string $roomCode): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'username' => 'required|string|exists:users,name'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'User not found',
                'errors' => $validator->errors()
            ], 422);
        }

        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        // Check if requester is host
        $participant = $room->participants()->where('user_id', Auth::id())->first();
        if (!$participant || !$participant->is_host) {
            return response()->json([
                'success' => false,
                'message' => 'Only host can invite players'
            ], 403);
        }

        $invitedUser = User::where('name', $request->username)->first();

        if (!$room->canJoin($invitedUser)) {
            return response()->json([
                'success' => false,
                'message' => 'User cannot join this room'
            ], 400);
        }

        // Create invited participant entry
        $participant = MultiplayerParticipant::create([
            'room_id' => $room->id,
            'user_id' => $invitedUser->id,
            'status' => 'invited',
            'joined_at' => now(),
        ]);

        // Don't increment current_players until invitation is accepted

        // Broadcast invitation to the invited user via WebSocket
        $invitationData = [
            'invitation_id' => $participant->id,
            'room' => $room->load(['host:id,name', 'game:id,title,slug']),
            'invited_at' => $participant->created_at,
            'share_url' => $room->getShareUrl(),
            'inviter' => Auth::user()->only(['id', 'name'])
        ];
        
        \App\Support\Broadcasts::later(new InvitationReceived($invitedUser->id, $invitationData));

        return response()->json([
            'success' => true,
            'message' => "Invitation sent to {$invitedUser->name}",
            'data' => [
                'invited_user' => $invitedUser->only(['id', 'name']),
                'share_url' => $room->getShareUrl()
            ]
        ]);
    }

    /**
     * Get user's multiplayer history
     */
    public function history(): JsonResponse
    {
        $user = Auth::user();
        
        $rooms = MultiplayerRoom::with([
            'game:id,title,slug', 
            'winner:id,name',
            'participants' => function ($query) {
                $query->select('id', 'room_id', 'user_id', 'bet_amount', 'locked_tokens', 'penalty_amount', 'reimbursement_amount', 'score', 'final_rank')
                      ->with('user:id,name');
            }
        ])
        ->whereHas('participants', function ($query) use ($user) {
            $query->where('user_id', $user->id);
        })
        ->where('status', 'completed')
        ->orderBy('completed_at', 'desc')
        ->paginate(20);

        // Add detailed betting and statistics information to each room
        $roomsData = $rooms->items();
        foreach ($roomsData as $room) {
            $userParticipant = $room->participants->where('user_id', $user->id)->first();
            
            // Calculate pot and betting info from final_scores if available
            $totalPot = 0;
            $userTokensChange = 0;
            $userBetAmount = 0;
            $hadBets = false;
            
            if ($room->final_scores && is_array($room->final_scores)) {
                $totalPot = collect($room->final_scores)->sum('bet_amount');
                $userScore = collect($room->final_scores)->where('user_id', $user->id)->first();
                if ($userScore) {
                    $userTokensChange = $userScore['tokens_change'] ?? 0;
                    $userBetAmount = $userScore['bet_amount'] ?? 0;
                }
                $hadBets = $totalPot > 0;
            } else {
                // Fallback to participant data
                $userBetAmount = $userParticipant ? $userParticipant->bet_amount : 0;
                $totalPot = $room->participants->sum('bet_amount');
                $hadBets = $totalPot > 0;
                
                if ($hadBets && $room->winner_user_id === $user->id) {
                    $userTokensChange = $totalPot;
                } elseif ($hadBets) {
                    $userTokensChange = -$userBetAmount;
                }
            }
            
            // Add comprehensive room data
            $room->betting_info = [
                'had_bets' => $hadBets,
                'total_pot' => $totalPot,
                'user_bet_amount' => $userBetAmount,
                'user_tokens_change' => $userTokensChange,
                'user_was_winner' => $room->winner_user_id === $user->id,
                'user_penalty' => $userParticipant ? $userParticipant->penalty_amount : 0,
                'user_reimbursement' => $userParticipant ? $userParticipant->reimbursement_amount : 0
            ];
            
            // Add game statistics
            $room->game_stats = [
                'user_score' => $userParticipant ? $userParticipant->score : 0,
                'user_rank' => $userParticipant ? $userParticipant->final_rank : null,
                'total_participants' => $room->participants->count(),
                'completed_at' => $room->completed_at,
                'duration' => $room->started_at && $room->completed_at 
                    ? $room->started_at->diffInMinutes($room->completed_at) . ' minutes'
                    : null
            ];
            
            // Format final scores for display
            if ($room->final_scores && is_array($room->final_scores)) {
                $room->leaderboard = collect($room->final_scores)->map(function ($score) {
                    return [
                        'user_id' => $score['user_id'] ?? null,
                        'username' => $score['username'],
                        'score' => $score['score'],
                        'rank' => $score['rank'],
                        'attempts' => $score['attempts'] ?? null,
                        'is_solved' => $score['is_solved'] ?? null,
                        'time_taken' => $score['time_taken'] ?? null,
                        'tokens_change' => $score['tokens_change'] ?? 0
                    ];
                })->sortBy('rank')->values();
            }
        }

        // Lifetime totals, independent of which page is being viewed.
        $earned = (int) $user->transactions()
            ->where('type', 'prize')
            ->where('description', 'like', 'Multiplayer %')
            ->sum('amount');

        return response()->json([
            'success' => true,
            'data' => $roomsData,
            'stats' => [
                'total_games' => $rooms->total(),
                'total_wins' => MultiplayerRoom::where('status', 'completed')->where('winner_user_id', $user->id)->count(),
                'total_tokens_won' => $earned,
            ],
            'pagination' => [
                'current_page' => $rooms->currentPage(),
                'total_pages' => $rooms->lastPage(),
                'total_items' => $rooms->total(),
                'per_page' => $rooms->perPage()
            ]
        ]);
    }

    /**
     * Get user's pending invitations
     */
    public function invitations(): JsonResponse
    {
        $user = Auth::user();
        
        $invitations = MultiplayerParticipant::with([
            'room' => function ($query) {
                $query->select('id', 'room_code', 'room_name', 'description', 'host_user_id', 'game_id', 'game_duration', 'current_players', 'max_players', 'status', 'final_scores')
                      ->with(['host:id,name', 'game:id,title,slug,token_cost']);
            }
        ])
        ->where('user_id', $user->id)
        ->where('status', 'invited')
        ->whereHas('room', function ($query) {
            $query->where('status', 'waiting');
        })
        ->orderBy('created_at', 'desc')
        ->get();

        return response()->json([
            'success' => true,
            'data' => $invitations->map(function ($invitation) {
                return [
                    'invitation_id' => $invitation->id,
                    'room' => $invitation->room,
                    'invited_at' => $invitation->created_at,
                    'inviter' => $invitation->room->host,
                    'entry_fee' => (int) ($invitation->room->game->token_cost ?? 0),
                    'share_url' => $invitation->room->getShareUrl(),
                    'is_replay' => $invitation->room->final_scores !== null // If final_scores exist, it's a replay
                ];
            })
        ]);
    }

    /**
     * Accept or decline an invitation
     */
    public function respondToInvitation(Request $request, int $invitationId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'response' => 'required|in:accept,decline'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid response. Must be accept or decline.',
                'errors' => $validator->errors()
            ], 422);
        }

        $user = Auth::user();
        $invitation = MultiplayerParticipant::with('room')->where('id', $invitationId)
            ->where('user_id', $user->id)
            ->where('status', 'invited')
            ->first();

        if (!$invitation) {
            return response()->json([
                'success' => false,
                'message' => 'Invitation not found or already responded to'
            ], 404);
        }

        if ($invitation->room->status !== 'waiting') {
            return response()->json([
                'success' => false,
                'message' => 'Room is no longer accepting players'
            ], 400);
        }

        if ($request->response === 'accept') {
            // Check if room is still available
            if ($invitation->room->current_players >= $invitation->room->max_players) {
                return response()->json([
                    'success' => false,
                    'message' => 'Room is now full'
                ], 400);
            }

            // Check if user has enough tokens (will be deducted when they mark as ready)
            $tokenCost = (int) $invitation->room->game->token_cost;
            if ($user->tokens_balance < $tokenCost) {
                return response()->json([
                    'success' => false,
                    'message' => 'Insufficient tokens to join room. You need ' . $tokenCost . ' tokens to play.'
                ], 400);
            }

            // Invited into a "play now" room: accepting is playing.
            if ($invitation->room->game_config['quick_match'] ?? false) {
                if ($seated = $this->seatedElsewhere($user, $invitation->room->id)) {
                    return $seated;
                }

                $room = $invitation->room;
                $started = RoomLock::block($room->room_code, function () use ($room, $user, $invitation) {
                    $room->refresh();
                    if ($room->status !== 'waiting' || $room->current_players >= $room->max_players) {
                        return null;
                    }

                    return $this->seatInQuickRoom($room, $user, $invitation);
                });

                if ($started === null) {
                    return response()->json(['success' => false, 'message' => 'Room is now full'], 400);
                }

                RoomStateChanged::send($room->room_code, $started ? 'start' : 'invitation_accepted', $user->id, $user->name);

                return response()->json([
                    'success' => true,
                    'message' => $started ? 'Opponent found!' : 'You are in. Waiting for one more player...',
                    'data' => ['room' => $room->fresh()->load(['host:id,name', 'game:id,title,slug', 'participants.user:id,name']), 'matched' => $started],
                ]);
            }

            // Accept invitation (tokens will be deducted when marking as ready)
            $invitation->update(['status' => 'joined']);
            
            // Now increment current_players count
            $invitation->room->increment('current_players');
            
            RoomStateChanged::send($invitation->room->room_code, 'invitation_accepted', $user->id, $user->name);
            
            return response()->json([
                'success' => true,
                'message' => 'Invitation accepted successfully. Mark yourself as ready to pay entry fee and start playing.',
                'data' => [
                    'room' => $invitation->room->load(['host:id,name', 'game:id,title,slug', 'participants.user:id,name'])
                ]
            ]);
        } else {
            // Decline invitation
            $room = $invitation->room; // Store room before deletion
            $invitation->delete();
            
            RoomStateChanged::send($room->room_code, 'invitation_declined', $user->id, $user->name);
            
            return response()->json([
                'success' => true,
                'message' => 'Invitation declined'
            ]);
        }
    }

    /**
     * Initiate a replay of the completed game (host only)
     */
    public function initiateReplay(string $roomCode): JsonResponse
    {
        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        // Only the host can initiate a replay
        if ($room->host_user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Only the host can initiate a replay'
            ], 403);
        }

        // Room must be completed to replay
        if ($room->status !== 'completed') {
            return response()->json([
                'success' => false,
                'message' => 'Can only replay completed games'
            ], 400);
        }

        // Check if host has enough tokens for replay entry fee (will be deducted when marking as ready)
        $user = Auth::user();
        $tokenCost = (int) $room->game->token_cost;
        
        if ($user->tokens_balance < $tokenCost) {
            return response()->json([
                'success' => false,
                'message' => 'Insufficient tokens to initiate replay. You need ' . $tokenCost . ' tokens to play.'
            ], 400);
        }

        // Get all non-host participants
        $participants = $room->participants()->where('user_id', '!=', Auth::id())->get();
        
        if ($participants->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No other players to invite for replay'
            ], 400);
        }

        // Reset room for replay
        $room->update([
            'status' => 'waiting',
            'game_state' => null,
            'started_at' => null,
            'completed_at' => null,
            'winner_user_id' => null,
            'final_scores' => null,
            'total_bet_pool' => 0, // Clear betting pool
            'has_active_bets' => false,
            'current_players' => 1 // Reset to host only
        ]);

        // Remove all non-host participants
        $room->participants()->where('user_id', '!=', Auth::id())->delete();

        // Reset host participant (they need to mark as ready again to pay entry fee)
        $room->participants()->where('user_id', Auth::id())->update([
            'status' => 'joined', // Host needs to mark as ready again
            'score' => 0,
            'bet_amount' => 0, // Clear bet amount
            'locked_tokens' => 0, // Clear locked tokens
            'game_progress' => null,
            'ready_at' => null,
            'finished_at' => null,
            'final_rank' => null
        ]);

        // Create new invitation records for all previous participants
        foreach ($participants as $participant) {
            $newInvitation = MultiplayerParticipant::create([
                'room_id' => $room->id,
                'user_id' => $participant->user_id,
                'status' => 'invited',
                'joined_at' => now(),
                'is_host' => false,
                'bet_amount' => 0, // Clean betting data
                'locked_tokens' => 0, // Clean locked tokens
                'score' => 0 // Clean score
            ]);

            // Broadcast replay invitation to each participant
            $invitationData = [
                'invitation_id' => $newInvitation->id,
                'room' => $room->load(['host:id,name', 'game:id,title,slug']),
                'invited_at' => $newInvitation->created_at,
                'share_url' => $room->getShareUrl(),
                'inviter' => Auth::user()->only(['id', 'name']),
                'is_replay' => true
            ];
            
            \App\Support\Broadcasts::later(new InvitationReceived($participant->user_id, $invitationData));
        }

        return response()->json([
            'success' => true,
            'message' => 'Replay initiated. Invitations sent to all players. Mark yourself as ready to pay entry fee and start playing.',
            'data' => [
                'room_code' => $room->room_code,
                'status' => 'waiting',
                'invitations_sent' => $participants->count()
            ]
        ]);
    }

    /**
     * Respond to a replay invitation (uses the same system as regular invitations)
     */
    public function respondToReplay(string $roomCode): JsonResponse
    {
        $validator = Validator::make(request()->all(), [
            'accept' => 'required|boolean'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid response format',
                'errors' => $validator->errors()
            ], 422);
        }

        $room = MultiplayerRoom::where('room_code', $roomCode)->first();

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room not found'
            ], 404);
        }

        // Find the invitation record for this user
        $invitation = $room->participants()->where('user_id', Auth::id())
            ->where('status', 'invited')
            ->first();

        if (!$invitation) {
            return response()->json([
                'success' => false,
                'message' => 'No replay invitation found'
            ], 400);
        }

        $accept = request()->boolean('accept');

        if ($accept) {
            // Check if user has enough tokens (will be deducted when they mark as ready)
            $user = Auth::user();
            $tokenCost = (int) $room->game->token_cost;
            
            if ($user->tokens_balance < $tokenCost) {
                return response()->json([
                    'success' => false,
                    'message' => 'Insufficient tokens to join replay. You need ' . $tokenCost . ' tokens to play.'
                ], 400);
            }

            // Accept the replay (tokens will be deducted when marking as ready)
            $invitation->update(['status' => 'joined']);
            $room->increment('current_players');

            return response()->json([
                'success' => true,
                'message' => 'Replay invitation accepted. Mark yourself as ready to pay entry fee and start playing.',
                'data' => [
                    'room' => $room->load(['host:id,name', 'game:id,title,slug', 'participants.user:id,name'])
                ]
            ]);
        } else {
            // Decline the replay - remove the invitation
            $invitation->delete();

            return response()->json([
                'success' => true,
                'message' => 'Replay invitation declined'
            ]);
        }
    }

    /**
     * Games whose state and scoring live entirely on the server.
     */
    private function isServerAuthoritative(MultiplayerRoom $room): bool
    {
        return in_array($room->game?->slug, ['crazy', 'codebreaker'], true) || GameRegistry::has($room->game?->slug);
    }

    /**
     * The host's choices for this room, limited to what the game offers.
     * A game lists its choices in its config, for example
     * 'variants' => ['tankegna', 'egregna']; the first one is the default.
     */
    private function roomOptions(Game $game, array $requested): array
    {
        $variants = (array) $game->getConfigValue('variants', []);

        if ($variants === []) {
            return [];
        }

        $variant = $requested['variant'] ?? null;

        return ['variant' => in_array($variant, $variants, true) ? $variant : $variants[0]];
    }

    /** Token bets exist only on the two original games; newer games have no stakes. */
    private function allowsBets(MultiplayerRoom $room): bool
    {
        return in_array($room->game?->slug, ['crazy', 'codebreaker'], true);
    }
}
