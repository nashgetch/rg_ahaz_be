<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Games\WordBank;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class WordValidationController extends Controller
{
    /**
     * Validate if a word is a real English word
     */
    public function validateWord(Request $request): JsonResponse
    {
        $request->validate([
            'word' => 'required|string|min:3|max:15'
        ]);

        $word = strtolower(trim($request->input('word')));
        
        // A lookup is a binary search of a small file: quicker than a cache.
        $isValid = $this->isValidWord($word);

        return response()->json([
            'success' => true,
            'data' => [
                'word' => $word,
                'is_valid' => $isValid
            ]
        ]);
    }

    /**
     * Validate multiple words at once
     */
    public function validateWords(Request $request): JsonResponse
    {
        $request->validate([
            'words' => 'required|array|min:1|max:10',
            'words.*' => 'required|string|min:3|max:15'
        ]);

        $words = array_map(function($word) {
            return strtolower(trim($word));
        }, $request->input('words'));

        $results = [];
        foreach ($words as $word) {
            // A lookup is a binary search of a small file: quicker than a cache.
            $isValid = $this->isValidWord($word);

            $results[] = [
                'word' => $word,
                'is_valid' => $isValid
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $results
        ]);
    }

    /**
     * Check if a word is valid
     */
    private function isValidWord(string $word): bool
    {
        return WordBank::isWord($word);
    }

    /**
     * How many words the games accept, by length.
     */
    public function getWordStats(): JsonResponse
    {
        $wordsByLength = [];
        foreach (range(WordBank::MIN_LENGTH, WordBank::MAX_LENGTH) as $length) {
            $wordsByLength[$length] = intdiv((int) @filesize(resource_path("dictionaries/valid/{$length}.txt")), $length + 1);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'total_words' => array_sum($wordsByLength),
                'words_by_length' => $wordsByLength,
                'min_length' => WordBank::MIN_LENGTH,
                'max_length' => WordBank::MAX_LENGTH,
            ]
        ]);
    }
}
