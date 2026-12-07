<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class MultiplayerRoom extends Model
{
    use HasFactory;

    protected $hidden = [
        'password',
    ];

    protected $fillable = [
        'room_code',
        'host_user_id',
        'game_id',
        'game_duration',
        'duration_minutes',
        'has_active_bets',
        'total_bet_pool',
        'abandonment_log',
        'room_name',
        'description',
        'status',
        'max_players',
        'current_players',
        'is_private',
        'password',
        'game_config',
        'game_state',
        'started_at',
        'completed_at',
        'winner_user_id',
        'final_scores'
    ];

    protected $casts = [
        'game_config' => 'array',
        'game_state' => 'array',
        'final_scores' => 'array',
        'abandonment_log' => 'array',
        'has_active_bets' => 'boolean',
        'is_private' => 'boolean',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /**
     * Never serialise live game state (hands, deck order, secret codes) into
     * generic room responses. Only the lobby's bet proposal is public; each
     * game controller builds its own per-player view from \$room->game_state.
     */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        if (array_key_exists('game_state', $attributes)) {
            $state = $attributes['game_state'];
            $attributes['game_state'] = is_array($state) && isset($state['bet_proposal'])
                ? ['bet_proposal' => $state['bet_proposal']]
                : null;
        }

        return $attributes;
    }

    protected static function boot()
    {
        parent::boot();
        
        static::creating(function ($room) {
            if (empty($room->room_code)) {
                $room->room_code = static::generateUniqueRoomCode();
            }
        });

        // Keep the turn clock of turn-based games in one place: whichever code
        // path saves the state, the deadline always matches whose turn it is.
        static::saving(function ($room) {
            if ($room->isDirty('game_state')) {
                $room->stampTurnClock();
            }
        });
    }

    /**
     * (Re)start the turn timer when the turn passes or a card is played.
     * Other saves by the same player only guarantee a short follow-up window.
     */
    protected function stampTurnClock(): void
    {
        $state = $this->game_state;

        if (!is_array($state) || !isset($state['players'], $state['current_player']) || ($state['phase'] ?? null) !== 'playing') {
            return;
        }

        $previous = json_decode((string) $this->getRawOriginal('game_state'), true);
        $turnOf = fn ($s) => is_array($s) && isset($s['players'][$s['current_player'] ?? -1])
            ? [$s['players'][$s['current_player']]['user_id'] ?? null, $s['turn_count'] ?? 0]
            : null;

        $turnSeconds = (int) config('games.games.crazy.turn_seconds', 30);
        $now = now();

        if (empty($state['turn_deadline']) || $turnOf($state) !== $turnOf($previous)) {
            $state['turn_started_at'] = $now->toISOString();
            $state['turn_deadline'] = $now->copy()->addSeconds($turnSeconds)->toISOString();
        } elseif ($now->copy()->addSeconds(12)->gt(\Carbon\Carbon::parse($state['turn_deadline']))) {
            $state['turn_deadline'] = $now->copy()->addSeconds(12)->toISOString();
        }

        $this->game_state = $state;
    }

    // Relationships
    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_user_id');
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(MultiplayerParticipant::class, 'room_id');
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(MultiplayerParticipant::class, 'room_id')->where('status', 'invited');
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'winner_user_id');
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->whereIn('status', ['waiting', 'starting', 'in_progress']);
    }

    public function scopePublic($query)
    {
        return $query->where('is_private', false);
    }

    public function scopeJoinable($query)
    {
        return $query->where('status', 'waiting')
                     ->whereRaw('current_players < max_players');
    }

    // Methods
    public static function generateUniqueRoomCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (static::where('room_code', $code)->exists());
        
        return $code;
    }

    public function canJoin(?User $user = null): bool
    {
        \Log::info('Checking if user can join room');
        \Log::info('Room status: ' . $this->status);
        \Log::info('Current players: ' . $this->current_players);
        \Log::info('Max players: ' . $this->max_players);
        if ($user) {
            \Log::info('User: ' . $user->name);
            \Log::info('User ID: ' . $user->id);
            \Log::info('User in room: ' . $this->participants()->where('user_id', $user->id)->exists());
        }
        
        if ($this->status !== 'waiting') {
            \Log::info('Room is not waiting');
            return false;
        }
        
        if ($this->current_players >= $this->max_players) {
            \Log::info('Room is full');
            return false;
        }
        
        if ($user && $this->participants()->where('user_id', $user->id)->exists()) {
            \Log::info('User already in room');
            return false;
        }
        
        return true;
    }

    public function addParticipant(User $user, bool $isHost = false): MultiplayerParticipant
    {
        $participant = $this->participants()->create([
            'user_id' => $user->id,
            'is_host' => $isHost,
            'status' => 'joined',
            'joined_at' => now(),
        ]);

        $this->increment('current_players');
        
        return $participant;
    }

    public function removeParticipant(User $user): bool
    {
        $participant = $this->participants()->where('user_id', $user->id)->first();
        
        if (!$participant) {
            return false;
        }

        $participant->delete();
        $this->decrement('current_players');
        
        // If host leaves, transfer to another participant or cancel room
        if ($participant->is_host && $this->current_players > 0) {
            $newHost = $this->participants()->where('is_host', false)->first();
            if ($newHost) {
                $newHost->update(['is_host' => true]);
                $this->update(['host_user_id' => $newHost->user_id]);
            }
        } elseif ($this->current_players <= 0) {
            $this->update(['status' => 'cancelled']);
        }
        
        return true;
    }

    public function startGame(): bool
    {
        $players = $this->participants()->where('status', '!=', 'invited')->count();

        if ($this->status !== 'waiting' || $players < 2) {
            return false;
        }

        $this->update([
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        // Everyone who joined is now playing; pending invitations are not players.
        $this->participants()->where('status', '!=', 'invited')->update(['status' => 'playing']);

        return true;
    }

    /**
     * A player has just taken a quick-match seat. A full room starts at once.
     * A game that gathers (the races: up to eight) starts a short countdown
     * when the second player sits down, so more can join before it begins.
     *
     * @return bool whether the game started
     */
    public function noteQuickSeat(): bool
    {
        if ($this->current_players >= $this->max_players) {
            return $this->startGame();
        }

        $gather = (int) ($this->game_config['quick_match_gather'] ?? 0);
        $until = $this->game_config['gather_until'] ?? null;
        $stale = $until && now()->gte(\Carbon\Carbon::parse($until));
        if ($gather > 0 && $this->current_players >= 2 && (!$until || $stale)) {
            $this->update(['game_config' => array_merge($this->game_config ?? [], [
                'gather_until' => now()->addSeconds($gather)->toISOString(),
            ])]);
        }

        return false;
    }

    /**
     * Start a gathering quick-match room whose countdown has run out. If
     * players left meanwhile and only one remains, the countdown is dropped
     * until someone else sits down.
     *
     * @return bool whether the game started
     */
    public function startIfGathered(): bool
    {
        $until = $this->game_config['gather_until'] ?? null;
        if ($this->status !== 'waiting' || !$until || now()->lt(\Carbon\Carbon::parse($until))) {
            return false;
        }

        if ($this->participants()->where('status', '!=', 'invited')->count() < 2) {
            $config = $this->game_config;
            unset($config['gather_until']);
            $this->update(['game_config' => $config]);

            return false;
        }

        return $this->startGame();
    }

    public function completeGame(): void
    {
        $participants = $this->participants()
            ->orderBy('score', 'desc')
            ->orderBy('finished_at', 'asc')
            ->get();

        $finalScores = [];
        $rank = 1;
        
        foreach ($participants as $participant) {
            $participant->update(['final_rank' => $rank]);
            $finalScores[] = [
                'user_id' => $participant->user_id,
                'username' => $participant->user->name,
                'score' => $participant->score,
                'rank' => $rank
            ];
            $rank++;
        }

        $winner = $participants->first();
        
        $this->update([
            'status' => 'completed',
            'completed_at' => now(),
            'winner_user_id' => $winner->user_id,
            'final_scores' => $finalScores
        ]);
    }

    public function getShareUrl(): string
    {
        return config('app.frontend_url') . "/multiplayer/join/{$this->room_code}";
    }
}
