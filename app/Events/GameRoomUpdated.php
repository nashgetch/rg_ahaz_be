<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * "Something changed in this game": a signal with no game data. Each player's
 * app then fetches its own view, so nothing hidden ever travels on the channel.
 */
class GameRoomUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param  ?array  $places  only phones looking at these places need to ask (Aya Jibo) */
    public function __construct(public string $roomCode, public string $reason = 'updated', public ?array $places = null) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("game.room.{$this->roomCode}");
    }

    public function broadcastAs(): string
    {
        return 'game.updated';
    }

    public function broadcastWith(): array
    {
        return ['reason' => $this->reason, 'timestamp' => now()->toISOString()] + ($this->places === null ? [] : ['places' => $this->places]);
    }

    /** Never fails the request that triggered it. */
    public static function send(string $roomCode, string $reason = 'updated', ?array $places = null): void
    {
        \App\Support\Broadcasts::later(new self($roomCode, $reason, $places));
    }
}
