<?php

namespace App\Http\Controllers\Api;

use App\Events\GameRoomUpdated;
use App\Http\Controllers\Controller;
use App\Models\MultiplayerRoom;
use App\Models\User;
use App\Multiplayer\Contracts\MultiplayerGame;
use App\Multiplayer\GameRegistry;
use App\Multiplayer\GameRuleException;
use App\Support\RoomLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Runs every game built on the shared multiplayer framework.
 *
 * The game classes only know their rules. Everything else is here, once:
 * who may act, the room lock (via middleware), the clock, players leaving,
 * saving the result, paying the prize and telling the room to refresh.
 *
 * These games have no stakes. Players pay the entry fee when they ready up
 * and the winner earns the game's fixed prize.
 */
class GameRoomController extends Controller
{
    /** Begin the game (first caller) or rejoin it (everyone else, and after a reload). */
    public function start(string $roomCode): JsonResponse
    {
        [$room, $game, $error] = $this->resolve($roomCode);
        if ($error) {
            return $error;
        }

        if ($room->status !== 'in_progress') {
            return $this->fail($room->status === 'completed' ? 'This game is over.' : 'The host has not started the game yet.', 409);
        }

        if (!is_array($room->game_state) || ($room->game_state['game'] ?? null) !== $game::slug()) {
            $players = $room->participants()
                ->where('status', '!=', 'invited')
                ->orderBy('created_at')->orderBy('id')
                ->with('user:id,name')
                ->get()
                ->map(fn ($p) => ['user_id' => $p->user_id, 'username' => $p->user->name])
                ->all();

            if (count($players) < $game->minPlayers() || count($players) > $game->maxPlayers()) {
                return $this->fail('This game needs ' . $game->minPlayers() . ' to ' . $game->maxPlayers() . ' players.', 400);
            }

            try {
                $room->update(['game_state' => $game->start($players, now(), (array) ($room->game_config['options'] ?? []))]);
            } catch (GameRuleException $e) {
                return $this->fail($e->getMessage(), 400);
            }

            GameRoomUpdated::send($room->room_code, 'started');
        }

        return $this->respond($room, $game);
    }

    /** One player's move. */
    public function action(Request $request, string $roomCode): JsonResponse
    {
        $data = $request->validate([
            'type' => 'required|string|max:30',
            'data' => 'sometimes|array',
        ]);

        [$room, $game, $error] = $this->resolve($roomCode);
        if ($error) {
            return $error;
        }

        if ($room->status !== 'in_progress' || !is_array($room->game_state)) {
            return $this->fail('This game is not running.', 409);
        }

        try {
            $state = $game->act($room->game_state, Auth::id(), $data['type'], $data['data'] ?? [], now());
        } catch (GameRuleException $e) {
            // The clock may have moved the game on even though the move was refused.
            $this->advanceClock($room, $game);

            return $this->fail($e->getMessage(), 422, $room, $game);
        }

        $this->save($room, $game, $state, 'action');

        return $this->respond($room, $game);
    }

    /**
     * Report a chat message (Aya Jibo's village meeting) for a person to look
     * at. One report per message per player; a player cannot report themselves.
     */
    public function report(Request $request, string $roomCode): JsonResponse
    {
        $data = $request->validate(['message_id' => 'required|integer|min:1']);

        [$room, $game, $error] = $this->resolve($roomCode);
        if ($error) {
            return $error;
        }

        $message = collect($room->game_state['chat'] ?? [])->firstWhere('id', $data['message_id']);
        if (!$message) {
            return $this->fail('That message is no longer in the chat.', 404);
        }
        if ((int) $message['user_id'] === (int) Auth::id()) {
            return $this->fail('You cannot report your own message.', 422);
        }

        DB::table('multiplayer_chat_reports')->insertOrIgnore([
            'room_id' => $room->id,
            'message_id' => (int) $message['id'],
            'reporter_user_id' => Auth::id(),
            'reported_user_id' => (int) $message['user_id'],
            'reported_name' => $message['name'] ?? null,
            'message' => (string) $message['text'],
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'message' => 'Thanks. Someone will look at it.']);
    }

    /** The caller's current view. Also where an expired round gets resolved. */
    public function state(string $roomCode): JsonResponse
    {
        [$room, $game, $error] = $this->resolve($roomCode);
        if ($error) {
            return $error;
        }

        if ($room->status === 'in_progress' && is_array($room->game_state)) {
            // Only if no move is in flight; otherwise that request will do it.
            RoomLock::attempt($roomCode, function () use ($room, $game) {
                $room->refresh();
                $this->advanceClock($room, $game);
            });
            $room->refresh();
        }

        return $this->respond($room, $game);
    }

    // ------------------------------------------------- used by leave / sweeper

    /** Resolve anything overdue. The caller holds the room lock. */
    public function enforceTimeouts(MultiplayerRoom $room): bool
    {
        if ($room->status !== 'in_progress' || !is_array($room->game_state) || !GameRegistry::has($room->game?->slug)) {
            return false;
        }

        return $this->advanceClock($room, GameRegistry::make($room->game->slug));
    }

    /** A player left mid-game. The caller holds the room lock. */
    public function abandon(MultiplayerRoom $room, int $userId): void
    {
        if ($room->status !== 'in_progress' || !GameRegistry::has($room->game?->slug)) {
            return;
        }

        $room->participants()->where('user_id', $userId)->whereNotIn('status', ['invited', 'finished'])->update([
            'status' => 'finished',
            'abandoned_game' => true,
            'abandoned_at' => now(),
            'finished_at' => now(),
        ]);

        $game = GameRegistry::make($room->game->slug);

        if (is_array($room->game_state)) {
            $this->save($room, $game, $game->forfeit($room->game_state, $userId, now()), 'player_left');

            return;
        }

        // The game had not been dealt yet. If nobody is left to play, close it.
        if ($room->participants()->where('status', 'playing')->count() < $game->minPlayers()) {
            $this->complete($room, ['winner' => $room->participants()->where('status', 'playing')->value('user_id'), 'ranking' => []]);
            GameRoomUpdated::send($room->room_code, 'finished');
        }
    }

    // --------------------------------------------------------------- internals

    private function advanceClock(MultiplayerRoom $room, MultiplayerGame $game): bool
    {
        $before = $room->game_state;
        $after = $game->tick($before, now());

        if ($after === $before) {
            return false;
        }

        $this->save($room, $game, $after, 'clock');

        return true;
    }

    private function save(MultiplayerRoom $room, MultiplayerGame $game, array $state, string $reason): void
    {
        // A game may say who needs to hear about the change: everyone (the
        // default), only the phones looking at some places, or nobody (Aya
        // Jibo's computer villagers walking about out of sight).
        $announce = $state['_announce'] ?? 'all';
        unset($state['_announce']);

        $room->update(['game_state' => $state]);

        if ($result = $game->result($state)) {
            $this->complete($room, $result);
            GameRoomUpdated::send($room->room_code, 'finished');

            return;
        }

        if ($announce !== 'none') {
            GameRoomUpdated::send($room->room_code, $reason, is_array($announce) ? array_values($announce) : null);
        }
    }

    /** Record the result and pay the prize, exactly once. */
    private function complete(MultiplayerRoom $room, array $result): void
    {
        DB::transaction(function () use ($room, $result) {
            $locked = MultiplayerRoom::whereKey($room->id)->lockForUpdate()->first();
            if (!$locked || $locked->status === 'completed') {
                return;
            }

            $participants = $room->participants()->where('status', '!=', 'invited')->with('user:id,name')->get()->keyBy('user_id');

            // One winner takes the game's prize. A team game (Aya Jibo) names
            // every winner instead: they share a pool that grows with the number
            // of people who played, paid only when enough real people played,
            // so nobody can farm tokens off computer players.
            if (isset($result['winners'])) {
                $winners = array_map('intval', $result['winners']);
                $humans = (int) ($result['humans'] ?? $participants->count());
                $pool = $humans >= (int) $room->game->getConfigValue('min_paid_players', 3)
                    ? $humans * (int) $room->game->getConfigValue('prize_per_player', 0)
                    : 0;
                $prize = $winners && $pool > 0 ? max(1, intdiv($pool, count($winners))) : 0;
            } else {
                $winners = $result['winner'] ? [(int) $result['winner']] : [];
                $prize = $winners ? (int) $room->game->getConfigValue('winner_prize', 0) : 0;
            }

            // Anyone the game did not rank (it never started for them) goes last.
            $order = array_column($result['ranking'], 'score', 'user_id');
            foreach ($participants->keys() as $userId) {
                $order[$userId] ??= 0;
            }

            $finalScores = [];
            $rank = 0;
            foreach ($order as $userId => $score) {
                $participant = $participants->get($userId);
                if (!$participant) {
                    continue;
                }

                $rank++;
                $isWinner = in_array((int) $userId, $winners, true);

                $participant->update([
                    'status' => 'finished',
                    'score' => $score,
                    'final_rank' => $rank,
                    'completed_game' => true,
                    'finished_at' => $participant->finished_at ?? now(),
                ]);

                $finalScores[] = [
                    'rank' => $rank,
                    'user_id' => (int) $userId,
                    'username' => $participant->user?->name ?? 'Player',
                    'score' => $score,
                    'bet_amount' => 0,
                    'tokens_change' => $isWinner ? $prize : 0,
                    'left_game' => (bool) $participant->abandoned_game,
                ];
            }

            if ($prize > 0) {
                foreach ($winners as $winnerId) {
                    User::find($winnerId)?->awardTokens($prize, 'prize', "Multiplayer {$room->game->title} winner", [
                        'room_code' => $room->room_code,
                    ]);
                }
            }

            $room->update([
                'status' => 'completed',
                'completed_at' => now(),
                'winner_user_id' => $result['winner'],
                'final_scores' => $finalScores,
            ]);
        });

        $room->refresh();
    }

    /** @return array{0: ?MultiplayerRoom, 1: ?MultiplayerGame, 2: ?JsonResponse} */
    private function resolve(string $roomCode): array
    {
        $room = MultiplayerRoom::with('game')->where('room_code', $roomCode)->first();

        if (!$room) {
            return [null, null, $this->fail('Room not found.', 404)];
        }
        if (!GameRegistry::has($room->game?->slug)) {
            return [null, null, $this->fail('This room is for a different game.', 400)];
        }

        $seated = $room->participants()->where('user_id', Auth::id())->where('status', '!=', 'invited')->exists();
        if (!$seated) {
            return [null, null, $this->fail('You are not in this room.', 403)];
        }

        return [$room, GameRegistry::make($room->game->slug), null];
    }

    private function respond(MultiplayerRoom $room, MultiplayerGame $game): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->payload($room, $game)]);
    }

    private function payload(MultiplayerRoom $room, MultiplayerGame $game): array
    {
        return [
            'room_status' => $room->status,
            'game' => ['slug' => $room->game->slug, 'title' => $room->game->title],
            'state' => is_array($room->game_state) ? $game->view($room->game_state, Auth::id()) : null,
            'result' => $room->status === 'completed' ? [
                'winner_user_id' => $room->winner_user_id,
                'final_scores' => $room->final_scores ?? [],
                // What this player won (a team game splits its pool), else the game's prize.
                'prize' => (int) (collect($room->final_scores ?? [])->firstWhere('user_id', Auth::id())['tokens_change'] ?? 0)
                    ?: (int) $room->game->getConfigValue('winner_prize', 0),
            ] : null,
            'you' => Auth::id(),
            'server_time' => now()->toISOString(),
        ];
    }

    private function fail(string $message, int $status, ?MultiplayerRoom $room = null, ?MultiplayerGame $game = null): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => $room && $game ? $this->payload($room->refresh(), $game) : null,
        ], $status);
    }
}
