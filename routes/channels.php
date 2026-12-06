<?php

use App\Models\MultiplayerParticipant;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
*/

// Private channel for user-specific notifications (invitations, ...)
Broadcast::channel('user.{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
});

/**
 * A user may listen to a room only while they hold a seat in it. Matching is
 * by room code only: codes can look numeric, so falling back to the numeric id
 * could authorise the wrong room.
 */
$isRoomMember = function ($user, string $roomCode): bool {
    return MultiplayerParticipant::query()
        ->where('user_id', $user->id)
        ->where('status', '!=', 'invited')
        ->whereHas('room', fn ($q) => $q->where('room_code', $roomCode))
        ->exists();
};

// Lobby / waiting-room updates for one room
Broadcast::channel('room.{roomCode}', fn ($user, $roomCode) => $isRoomMember($user, $roomCode));

// Game channels
Broadcast::channel('game.room.{roomCode}', fn ($user, $roomCode) => $isRoomMember($user, $roomCode));
Broadcast::channel('crazy.room.{roomCode}', fn ($user, $roomCode) => $isRoomMember($user, $roomCode));
Broadcast::channel('codebreaker.room.{roomCode}', fn ($user, $roomCode) => $isRoomMember($user, $roomCode));
Broadcast::channel('chat.room.{roomCode}', fn ($user, $roomCode) => $isRoomMember($user, $roomCode));
