<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Game extends Model
{
    use HasFactory;

    protected $fillable = [
        'slug',
        'title',
        'description',
        'mechanic',
        'config',
        'token_cost',
        'max_score_reward',
        'enabled',
        'play_count',
        'instructions',
    ];

    protected $casts = [
        'config' => 'array',
        'enabled' => 'boolean',
        'instructions' => 'array',
    ];

    /**
     * Get the rounds for the game.
     */
    public function rounds(): HasMany
    {
        return $this->hasMany(Round::class);
    }

    /**
     * Get the leaderboard entries for the game.
     */
    public function leaderboards(): HasMany
    {
        return $this->hasMany(Leaderboard::class);
    }

    /**
     * Get completed rounds for the game.
     */
    public function completedRounds(): HasMany
    {
        return $this->rounds()->where('status', 'completed');
    }

    /**
     * Scope to only enabled games.
     */
    public function scopeEnabled($query)
    {
        return $query->where('enabled', true);
    }

    /**
     * Get route key name for model binding.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Increment play count.
     */
    public function incrementPlayCount(): void
    {
        $this->increment('play_count');
    }

    /**
     * Get game configuration value.
     */
    public function getConfigValue(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    /**
     * Calculate token reward based on score.
     */
    public function calculateReward(int $score): int
    {
        if ($score <= 0) {
            return 0;
        }

        $maxReward = max(1, (int) $this->max_score_reward);
        $maxScore = (int) $this->getConfigValue('max_score', config("games.reward_max_score.{$this->slug}", 1000));
        $maxScore = max(100, $maxScore);

        $normalized = min(1, $score / $maxScore);
        $calculated = (int) round($normalized * $maxReward);

        // Ensure valid completed games always award at least 1 token.
        return max(1, $calculated);
    }

    /**
     * Generate game seed for anti-cheat.
     */
    public function generateSeed(): string
    {
        return \App\Support\RoundSeed::generate();
    }
}
