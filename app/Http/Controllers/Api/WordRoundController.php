<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Round;
use App\Services\Games\WordRoundRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A round of Word Grid Blitz or Letter Leap in play. The server holds the
 * letters and the score (see WordRoundRules); each call here is one row read
 * and, when something changed, one row write.
 */
class WordRoundController extends Controller
{
    /** Seconds after the clock runs out in which a word already on its way still counts. */
    private const GRACE_SECONDS = 3;

    /** One word: the positions of the tiles, in order. */
    public function word(Request $request): JsonResponse
    {
        $data = $request->validate([
            'round_id' => 'required|integer',
            'tiles' => 'required|array|min:1|max:12',
            'tiles.*' => 'required|integer|min:0|max:15',
        ]);

        return $this->inRound($request, $data['round_id'], function (Round $round, array $state) use ($data) {
            $result = WordRoundRules::play($state, array_map('intval', $data['tiles']), (int) now()->getTimestampMs());

            if ($result['outcome'] === 'found') {
                $this->save($round, $state);
            }

            return response()->json(['success' => true, 'data' => $result + $this->summary($state, $result['outcome'] === 'found')]);
        });
    }

    /** Word Grid Blitz: the one reshuffle of the grid. */
    public function shuffle(Request $request): JsonResponse
    {
        $data = $request->validate(['round_id' => 'required|integer']);

        return $this->inRound($request, $data['round_id'], function (Round $round, array $state) {
            if (!WordRoundRules::shuffle($state)) {
                return response()->json(['success' => false, 'message' => 'The shuffle has been used.', 'data' => $this->summary($state, true)], 409);
            }

            $this->save($round, $state);

            return response()->json(['success' => true, 'data' => $this->summary($state, true)]);
        });
    }

    /** Where the round stands, for a player who reloaded the page. */
    public function state(Request $request): JsonResponse
    {
        $data = $request->validate(['round_id' => 'required|integer']);

        $round = Round::with('game')->find($data['round_id']);
        $state = $round?->game_data['words'] ?? null;

        if (!$round || $round->user_id !== $request->user()->id || !is_array($state)) {
            return response()->json(['success' => false, 'message' => 'Invalid round'], 422);
        }

        return response()->json(['success' => true, 'data' => WordRoundRules::view($state) + [
            'seconds_played' => (int) $round->created_at->diffInSeconds(now()),
        ]]);
    }

    // -------------------------------------------------------------- helpers

    /** Run $play on the caller's own live round, holding the row so two taps cannot both count. */
    private function inRound(Request $request, int $roundId, callable $play): JsonResponse
    {
        return DB::transaction(function () use ($request, $roundId, $play) {
            $round = Round::with('game')->whereKey($roundId)->lockForUpdate()->first();
            $state = $round?->game_data['words'] ?? null;

            if (!$round || $round->user_id !== $request->user()->id || !is_array($state)) {
                return response()->json(['success' => false, 'message' => 'Invalid round'], 422);
            }

            $limit = (int) $round->game->getConfigValue('time_limit', 180) + self::GRACE_SECONDS;
            if ($round->completed_at || $round->created_at->diffInSeconds(now()) > $limit) {
                return response()->json(['success' => false, 'message' => 'This round is over', 'data' => $this->summary($state, false)], 409);
            }

            return $play($round, $state);
        });
    }

    private function save(Round $round, array $state): void
    {
        $round->update(['game_data' => array_merge($round->game_data ?? [], ['words' => $state])]);
    }

    /** The score always; the letters only when they may have changed. */
    private function summary(array $state, bool $withLetters): array
    {
        return [
            'score' => (int) $state['score'],
            'words_found' => count($state['found']),
        ] + ($withLetters ? ['letters' => $state['letters'], 'shuffled' => (bool) $state['shuffled']] : []);
    }
}
