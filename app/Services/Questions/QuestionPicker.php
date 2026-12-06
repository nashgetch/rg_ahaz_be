<?php

namespace App\Services\Questions;

use App\Models\GeoQuestion;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Chooses the next questions for a player.
 *
 * A signed-in player is given questions they have never seen, mixed across
 * regions. Only when they have seen everything does the bank start again,
 * beginning with what they saw longest ago. Guests simply get a random mix.
 */
class QuestionPicker
{
    /** Share of each batch drawn from each region; the rest is filled from anywhere. */
    private const REGION_MIX = ['ethiopia' => 0.35, 'africa' => 0.30, 'world' => 0.35];

    /**
     * @param  string[]  $excludeIds  question_ids already used in the current game
     */
    public function pick(?User $user, int $count, array $excludeIds = []): Collection
    {
        $picked = collect();

        foreach (self::REGION_MIX as $region => $share) {
            $picked = $picked->merge(
                $this->unseen($user, (int) floor($count * $share), $excludeIds, $picked, $region)
            );
        }

        if ($picked->count() < $count) {
            $picked = $picked->merge($this->unseen($user, $count - $picked->count(), $excludeIds, $picked));
        }

        // The player has been through the whole bank: reuse the oldest first.
        if ($picked->count() < $count) {
            $picked = $picked->merge($this->leastRecentlySeen($user, $count - $picked->count(), $excludeIds, $picked));
        }

        $picked = $picked->shuffle()->take($count)->values();

        $this->remember($user, $picked);

        return $picked;
    }

    private function base(array $excludeIds, Collection $alreadyPicked)
    {
        return GeoQuestion::query()
            ->where('geo_questions.is_active', true)
            ->when($excludeIds !== [], fn ($q) => $q->whereNotIn('geo_questions.question_id', $excludeIds))
            ->when($alreadyPicked->isNotEmpty(), fn ($q) => $q->whereNotIn('geo_questions.id', $alreadyPicked->pluck('id')));
    }

    private function unseen(?User $user, int $count, array $excludeIds, Collection $alreadyPicked, ?string $region = null): Collection
    {
        if ($count <= 0) {
            return collect();
        }

        return $this->base($excludeIds, $alreadyPicked)
            ->when($region, fn ($q) => $q->where('geo_questions.category', $region))
            ->when($user, fn ($q) => $q->whereNotExists(function ($views) use ($user) {
                $views->select(DB::raw(1))
                    ->from('geo_question_views')
                    ->whereColumn('geo_question_views.geo_question_id', 'geo_questions.id')
                    ->where('geo_question_views.user_id', $user->id);
            }))
            ->inRandomOrder()
            ->limit($count)
            ->get();
    }

    private function leastRecentlySeen(?User $user, int $count, array $excludeIds, Collection $alreadyPicked): Collection
    {
        if ($count <= 0) {
            return collect();
        }

        $query = $this->base($excludeIds, $alreadyPicked);

        if (!$user) {
            return $query->inRandomOrder()->limit($count)->get();
        }

        return $query
            ->leftJoin('geo_question_views as views', function ($join) use ($user) {
                $join->on('views.geo_question_id', '=', 'geo_questions.id')->where('views.user_id', $user->id);
            })
            ->orderBy('views.last_seen_at')
            ->limit($count)
            ->get(['geo_questions.*']);
    }

    private function remember(?User $user, Collection $questions): void
    {
        if (!$user || $questions->isEmpty()) {
            return;
        }

        $now = now();

        DB::table('geo_question_views')->upsert(
            $questions->map(fn ($question) => [
                'user_id' => $user->id,
                'geo_question_id' => $question->id,
                'seen_count' => 1,
                'last_seen_at' => $now,
            ])->all(),
            ['user_id', 'geo_question_id'],
            ['seen_count' => DB::raw('seen_count + 1'), 'last_seen_at' => $now]
        );
    }
}
