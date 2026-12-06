<?php

declare(strict_types=1);

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'avatar',
        'email',
        'phone',
        'password',
        'locale',
        'tokens_balance',
        'earned_tokens_balance',
        'level',
        'experience',
        'penalty_points',
        'penalty_expires_at',
        'is_suspended',
        'locked_bet_tokens',
        'last_login_at',
        'daily_bonus_claimed_at',
        'active_device_name',
        'active_device_ip',
        'active_device_token_id',
        'active_device_last_seen_at',
        'preferences',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'penalty_expires_at' => 'datetime',
        'is_suspended' => 'boolean',
        'locked_bet_tokens' => 'decimal:2',
        'last_login_at' => 'datetime',
        'daily_bonus_claimed_at' => 'datetime',
        'active_device_last_seen_at' => 'datetime',
        'preferences' => 'array',
    ];

    /**
     * Get the rounds for the user.
     */
    public function rounds(): HasMany
    {
        return $this->hasMany(Round::class);
    }

    /**
     * Get the transactions for the user.
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Get all subscription records for the user.
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Get latest active subscription for the user.
     */
    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->whereIn('status', ['active', 'trial', 'pending'])
            ->where(function ($query): void {
                $query->where(function ($activeQuery): void {
                    $activeQuery->where('status', 'active')
                        ->where(function ($q): void {
                            $q->whereNull('expires_at')
                              ->orWhere('expires_at', '>=', now());
                        });
                })->orWhere(function ($trialQuery): void {
                    $trialQuery->where('status', 'trial')
                        ->where(function ($q): void {
                            $q->whereNull('trial_end')
                              ->orWhere('trial_end', '>=', now());
                        });
                })->orWhere(function ($pendingQuery): void {
                    $pendingQuery->where('status', 'pending')
                        ->where(function ($q): void {
                            $q->whereNull('trial_end')
                              ->orWhere('trial_end', '>=', now());
                        });
                });
            })
            ->latestOfMany('updated_at');
    }

    /**
     * Get the marketplace purchases for the user.
     */
    public function marketplacePurchases(): HasMany
    {
        return $this->hasMany(UserMarketplacePurchase::class);
    }

    /**
     * Get the leaderboard entries for the user.
     */
    public function leaderboards(): HasMany
    {
        return $this->hasMany(Leaderboard::class);
    }

    /**
     * Get the penalty logs for the user.
     */
    public function penaltyLogs(): HasMany
    {
        return $this->hasMany(PenaltyLog::class);
    }

    /**
     * Check if user can afford a game cost.
     */
    public function canAfford(int $cost): bool
    {
        return $this->tokens_balance >= $cost;
    }

    /**
     * Spend tokens and create transaction.
     */
    public function spendTokens(int $amount, string $description, array $meta = []): Transaction
    {
        $this->decrement('tokens_balance', $amount);

        return $this->transactions()->create([
            'amount' => -$amount,
            'type' => 'powerup',
            'description' => $description,
            'meta' => $meta,
            'status' => 'completed',
        ]);
    }

    /**
     * Award tokens and create transaction.
     */
    public function awardTokens(int $amount, string $type, string $description, array $meta = []): Transaction
    {
        if ($this->shouldCreditPlayingBalance($type)) {
            $this->increment('tokens_balance', $amount);
        }

        if ($this->isEarnedRewardType($type)) {
            $this->increment('earned_tokens_balance', $amount);
        }

        return $this->transactions()->create([
            'amount' => $amount,
            'type' => $type,
            'description' => $description,
            'meta' => $meta,
            'status' => 'completed',
        ]);
    }

    /**
     * Determine whether awarded tokens should count as earned.
     */
    private function isEarnedRewardType(string $type): bool
    {
        return in_array($type, ['prize', 'bet_winnings', 'abandonment_reward'], true);
    }

    /**
     * Determine whether this award type should increase spendable playing balance.
     */
    private function shouldCreditPlayingBalance(string $type): bool
    {
        // Game outcomes (prize) should only increase earned tokens.
        return $type !== 'prize';
    }

    /**
     * Check if user can claim daily bonus.
     */
    public function canClaimDailyBonus(): bool
    {
        if (!$this->daily_bonus_claimed_at) {
            return true;
        }

        return $this->daily_bonus_claimed_at->isYesterday() || 
               $this->daily_bonus_claimed_at->lt(now()->startOfDay());
    }

    /**
     * Claim daily bonus tokens.
     */
    public function claimDailyBonus(): ?Transaction
    {
        if (!$this->canClaimDailyBonus()) {
            return null;
        }

        $this->update(['daily_bonus_claimed_at' => now()]);
        
        $bonusAmount = config('games.daily_bonus_tokens', 10);
        
        return $this->awardTokens(
            $bonusAmount,
            'daily_bonus',
            'Daily login bonus',
            ['bonus_date' => now()->toDateString()]
        );
    }

    /**
     * Calculate experience needed for next level.
     */
    public function experienceToNextLevel(): int
    {
        $currentLevel = $this->level ?? 1;
        $currentExperience = $this->experience ?? 0;
        
        // Simple formula: level * 100 XP needed for next level
        $experienceForNextLevel = $currentLevel * 100;
        
        return max(0, $experienceForNextLevel - $currentExperience);
    }

    /**
     * Add experience and handle level ups.
     */
    public function addExperience(int $amount): bool
    {
        $currentLevel = $this->level ?? 1;
        $currentExperience = $this->experience ?? 0;
        
        $newExperience = $currentExperience + $amount;
        $experienceForNextLevel = $currentLevel * 100;
        
        $leveledUp = false;
        
        // Check for level up
        while ($newExperience >= $experienceForNextLevel) {
            $currentLevel++;
            $newExperience -= $experienceForNextLevel;
            $experienceForNextLevel = $currentLevel * 100;
            $leveledUp = true;
        }
        
        $this->update([
            'level' => $currentLevel,
            'experience' => $newExperience
        ]);
        
        return $leveledUp;
    }

    /**
     * Check if user has enough available tokens (excluding locked bet tokens)
     */
    public function canAffordWithLocked(float $cost): bool
    {
        $availableTokens = $this->tokens_balance - $this->locked_bet_tokens;
        return $availableTokens >= $cost;
    }

    /**
     * Lock tokens for betting
     */
    public function lockTokensForBet(float $amount): void
    {
        $this->increment('locked_bet_tokens', $amount);
    }

    /**
     * Unlock tokens from betting
     */
    public function unlockTokensFromBet(float $amount): void
    {
        if ($amount <= 0) {
            return;
        }
        
        $currentLocked = $this->locked_bet_tokens;
        $newLocked = max(0, $currentLocked - $amount);
        
        $this->update(['locked_bet_tokens' => $newLocked]);
    }

    /**
     * Check if user is currently suspended
     */
    public function isSuspended(): bool
    {
        if (!$this->is_suspended) {
            return false;
        }

        // Check if suspension has expired
        if ($this->penalty_expires_at && now()->isAfter($this->penalty_expires_at)) {
            $this->update([
                'is_suspended' => false,
                'penalty_expires_at' => null
            ]);
            return false;
        }

        return true;
    }

    /**
     * Apply penalty to user
     */
    public function applyPenalty(string $violationType, string $description, array $metadata = [], ?float $tokenPenalty = null): PenaltyLog
    {
        // Create penalty log
        $penaltyLog = PenaltyLog::createPenalty(
            $this->id,
            $violationType,
            $description,
            $metadata,
            $tokenPenalty
        );

        // Update user penalty points
        $this->increment('penalty_points', $penaltyLog->penalty_points);

        // Apply token penalty if specified
        if ($tokenPenalty > 0) {
            $this->spendTokens((int) round($tokenPenalty), "Penalty: {$description}");
        }

        // Check if user should be suspended
        if (PenaltyLog::shouldSuspendUser($this->id)) {
            $totalPoints = $this->penaltyLogs()
                ->where('created_at', '>=', now()->subDays(30))
                ->sum('penalty_points');
            
            $suspensionHours = PenaltyLog::getSuspensionDuration((int) $totalPoints);
            
            $this->update([
                'is_suspended' => true,
                'penalty_expires_at' => now()->addHours($suspensionHours)
            ]);
        }

        return $penaltyLog;
    }

    /**
     * Get available tokens (excluding locked tokens)
     */
    public function getAvailableTokensAttribute(): float
    {
        return max(0, $this->tokens_balance - $this->locked_bet_tokens);
    }

    /**
     * Check if user can participate in multiplayer games
     */
    public function canPlayMultiplayer(): bool
    {
        return !$this->isSuspended();
    }

    /**
     * Check whether the user has subscription access (paid, trial, billing pending, or provider pending).
     */
    public function hasActiveSubscription(): bool
    {
        if (Subscription::gateDisabled() || \App\Support\TestPhones::has($this->phone)) {
            return true;
        }

        return $this->subscriptions()
            ->whereIn('status', ['active', 'trial', 'pending'])
            ->where(function ($query): void {
                $query->where(function ($activeQuery): void {
                    $activeQuery->where('status', 'active')
                        ->where(function ($q): void {
                            $q->whereNull('expires_at')
                              ->orWhere('expires_at', '>=', now());
                        });
                })->orWhere(function ($trialQuery): void {
                    $trialQuery->where('status', 'trial')
                        ->where(function ($q): void {
                            $q->whereNull('trial_end')
                              ->orWhere('trial_end', '>=', now());
                        });
                })->orWhere(function ($pendingQuery): void {
                    $pendingQuery->where('status', 'pending')
                        ->where(function ($q): void {
                            $q->whereNull('trial_end')
                              ->orWhere('trial_end', '>=', now());
                        });
                });
            })
            ->exists();
    }
}
