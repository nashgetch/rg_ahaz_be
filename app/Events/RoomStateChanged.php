<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells everyone in a room that its lobby state changed (someone joined, left,
 * readied up, a bet was proposed or answered, the game started, ...).
 *
 * Deliberately a tiny signal with no room data: each client refetches the room
 * through the API, which applies that player's own access rules. Sent only to
 * the room's members, never to the global lobby.
 */
class RoomStateChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public string $roomCode,
        public string $type,
        public ?int $userId = null,
        public ?string $userName = null,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("room.{$this->roomCode}");
    }

    public function broadcastAs(): string
    {
        return 'room.changed';
    }

    public function broadcastWith(): array
    {
        return [
            'type' => $this->type,
            'user_id' => $this->userId,
            'user_name' => $this->userName,
            'timestamp' => now()->toISOString(),
        ];
    }

    /**
     * Send the signal without ever failing the request that caused it: the
     * change is already saved, and clients also resync on reconnect.
     */
    public static function send(string $roomCode, string $type, ?int $userId = null, ?string $userName = null): void
    {
        try {
            broadcast(new self($roomCode, $type, $userId, $userName));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
