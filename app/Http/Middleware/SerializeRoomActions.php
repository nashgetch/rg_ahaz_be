<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Events\RoomStateChanged;
use App\Http\Controllers\Api\MultiplayerController;
use App\Support\RoomLock;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serialises every state-changing request for a multiplayer room.
 *
 * Prevents double settlement, double entry-fee charges, two different deals
 * from racing `start` calls, and parallel guesses that each see the same
 * attempt count. Read-only requests pass straight through.
 *
 * It also announces successful lobby actions to the room in one place, so no
 * lobby endpoint can forget to notify the other players.
 */
class SerializeRoomActions
{
    public function handle(Request $request, Closure $next): Response
    {
        $roomCode = $request->route('roomCode');

        if (!is_string($roomCode) || $roomCode === '' || $request->isMethodSafe()) {
            return $next($request);
        }

        try {
            $response = RoomLock::block($roomCode, fn () => $next($request));
        } catch (LockTimeoutException) {
            return response()->json([
                'success' => false,
                'message' => 'The room is busy. Please try again.',
            ], 409);
        }

        // After a successful lobby action, tell the room's members to refresh.
        // Sent once the lock is released so their refetch sees the saved state.
        if ($response->isSuccessful() && $request->route()?->getControllerClass() === MultiplayerController::class) {
            RoomStateChanged::send(
                $roomCode,
                (string) $request->route()->getActionMethod(),
                $request->user()?->id,
                $request->user()?->name
            );
        }

        return $response;
    }
}
