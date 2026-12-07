<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Round;
use App\Services\Games\SoloWordRace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** A round of solo Word Race in play: one guess per call, marked on the server. */
class SoloWordRaceController extends Controller
{
    /** Seconds after the clock in which a guess already on its way still counts. */
    private const GRACE_SECONDS = 3;

    public function guess(Request $request): JsonResponse
    {
        $data = $request->validate([
            'round_id' => 'required|integer',
            'word' => 'required|string|max:12',
        ]);

        return DB::transaction(function () use ($request, $data) {
            $round = Round::with('game')->whereKey($data['round_id'])->lockForUpdate()->first();
            $state = $round?->game_data['race'] ?? null;

            if (!$round || $round->user_id !== $request->user()->id || $round->game?->slug !== SoloWordRace::SLUG || !is_array($state)) {
                return response()->json(['success' => false, 'message' => 'Invalid round'], 422);
            }

            $limit = (int) $round->game->getConfigValue('time_limit', 180);
            $secondsIn = (int) $round->created_at->diffInSeconds(now());

            if ($round->completed_at || $secondsIn > $limit + self::GRACE_SECONDS) {
                return response()->json(['success' => false, 'message' => 'This round is over', 'data' => SoloWordRace::view($state, true)], 409);
            }

            $result = SoloWordRace::guess($state, $data['word'], min($secondsIn, $limit), $limit);

            if ($result['outcome'] === 'marked') {
                $round->update(['game_data' => array_merge($round->game_data ?? [], ['race' => $state])]);
            }

            $message = match ($result['outcome']) {
                'invalid' => 'That is not a word we know.',
                'repeat' => 'You have already tried that word.',
                'done' => 'This round is over.',
                default => null,
            };

            return response()->json([
                'success' => $result['outcome'] === 'marked',
                'message' => $message,
                'data' => ['outcome' => $result['outcome']] + SoloWordRace::view($state),
            ], $result['outcome'] === 'marked' ? 200 : 422);
        });
    }
}
