<?php

namespace App\Services\Questions;

use App\Models\GeoQuestion;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds the question bank from the source files in database/data/questions:
 *
 *  - curated*.json   hand-written questions (curated.json, curated-africa.json, ...)
 *  - countries.json  one row of facts per country, from which capital,
 *                    continent, currency and flag questions are generated
 *
 * Generated questions are correct by construction: the answer and the wrong
 * options all come from the same fact table. Every question gets a stable id,
 * so re-importing never loses a player's "already seen" history.
 */
class QuestionBankBuilder
{
    private const POINTS = ['easy' => 100, 'medium' => 120, 'hard' => 140];
    private const DIFFICULTY_BY_TIER = [1 => 'easy', 2 => 'medium', 3 => 'hard'];
    /** Country names that read correctly only with "the" in front. */
    private const NEEDS_ARTICLE = [
        'United Kingdom', 'United States', 'Netherlands', 'Philippines', 'Bahamas', 'Gambia', 'Maldives',
        'Seychelles', 'Comoros', 'Czech Republic', 'Dominican Republic', 'Central African Republic',
        'Democratic Republic of the Congo', 'Republic of the Congo', 'United Arab Emirates',
        'Marshall Islands', 'Solomon Islands',
    ];

    /** Flags too alike to be offered as each other's wrong answer. */
    private const LOOKALIKE_FLAGS = [
        ['Netherlands', 'Luxembourg'], ['Mali', 'Guinea'], ['Australia', 'New Zealand'],
        ['Indonesia', 'Singapore'], ['Slovakia', 'Slovenia'], ['Honduras', 'El Salvador', 'Nicaragua'],
    ];

    private const CONTINENTS = [
        'AF' => 'Africa', 'AS' => 'Asia', 'EU' => 'Europe',
        'NA' => 'North America', 'SA' => 'South America', 'OC' => 'Oceania',
    ];

    /**
     * @return array<int, array<string, mixed>> rows ready for the geo_questions table
     */
    public function build(?string $directory = null): array
    {
        $directory ??= database_path('data/questions');

        $files = glob("{$directory}/curated*.json") ?: [];
        sort($files);
        if ($files === []) {
            throw new RuntimeException("Question source file not found: {$directory}/curated.json");
        }

        $rows = [];
        foreach ($files as $file) {
            $rows = array_merge($rows, $this->curated($this->read($file)['questions']));
        }

        $rows = array_merge($rows, $this->fromCountries($this->read("{$directory}/countries.json")['countries']));

        return $this->validated($rows);
    }

    // ------------------------------------------------------------- sources

    private function curated(array $questions): array
    {
        $rows = [];

        foreach ($questions as $question) {
            $id = 'cur-' . substr($question['region'], 0, 3) . '-' . substr(GeoQuestion::fingerprint($question['question']), 0, 10);

            $rows[] = $this->row(
                $id,
                $question['region'],
                $question['topic'],
                $question['difficulty'],
                $question['question'],
                $question['answer'],
                $question['wrong'],
                $question['explanation'] ?? null,
                'curated'
            );
        }

        return $rows;
    }

    private function fromCountries(array $countries): array
    {
        $rows = [];
        $byContinent = [];
        foreach ($countries as $country) {
            $byContinent[$country['continent']][] = $country;
        }

        $withCurrency = array_values(array_filter($countries, fn ($c) => !empty($c['currency'])));

        foreach ($countries as $country) {
            $slug = $this->slug($country['name']);
            $the = in_array($country['name'], self::NEEDS_ARTICLE, true) ? "the {$country['name']}" : $country['name'];
            $region = $country['name'] === 'Ethiopia' ? 'ethiopia' : ($country['continent'] === 'AF' ? 'africa' : 'world');
            $tier = (int) $country['tier'];
            $neighbours = array_values(array_filter($byContinent[$country['continent']], fn ($c) => $c['name'] !== $country['name']));

            if (!empty($country['capital'])) {
                $capitals = array_column(array_filter($neighbours, fn ($c) => !empty($c['capital'])), 'capital');

                $rows[] = $this->row(
                    "gen-capital-{$slug}", $region, 'geography', self::DIFFICULTY_BY_TIER[$tier],
                    "What is the capital of {$the}?",
                    $country['capital'], $this->choose($capitals, 3, "capital-{$slug}"),
                    "{$country['capital']} is the capital of {$country['name']}.", 'generated'
                );

                $rows[] = $this->row(
                    "gen-capital-of-{$slug}", $region, 'geography', self::DIFFICULTY_BY_TIER[min(3, $tier + 1)],
                    "{$country['capital']} is the capital of which country?",
                    $country['name'], $this->choose(array_column($neighbours, 'name'), 3, "capital-of-{$slug}"),
                    "{$country['capital']} is the capital of {$country['name']}.", 'generated'
                );
            }

            // Only for less familiar countries outside Africa, and never for
            // countries that straddle two continents.
            if ($country['continent'] !== 'AF' && $tier >= 2 && empty($country['spans_continents'])) {
                $others = array_values(array_diff(self::CONTINENTS, [self::CONTINENTS[$country['continent']]]));

                $rows[] = $this->row(
                    "gen-continent-{$slug}", $region, 'geography', $tier === 2 ? 'easy' : 'medium',
                    "On which continent is {$the}?",
                    self::CONTINENTS[$country['continent']], $this->choose($others, 3, "continent-{$slug}"),
                    "{$country['name']} is in " . self::CONTINENTS[$country['continent']] . '.', 'generated'
                );
            }

            if (!empty($country['iso2'])) {
                $alike = array_merge(...array_filter(self::LOOKALIKE_FLAGS, fn ($group) => in_array($country['name'], $group, true)) ?: [[]]);
                $others = array_values(array_diff(array_column($neighbours, 'name'), $alike));

                $rows[] = $this->row(
                    "gen-flag-{$slug}", $region, 'geography', self::DIFFICULTY_BY_TIER[$tier],
                    'Which country flies this flag? ' . $this->flag($country['iso2']),
                    $country['name'], $this->choose($others, 3, "flag-{$slug}"),
                    "That is the flag of {$the}.", 'generated',
                    // Every flag question reads the same once the emoji is stripped.
                    GeoQuestion::fingerprint("flag of {$country['iso2']}")
                );
            }

            if (!empty($country['currency'])) {
                // Options are the bare unit ("Birr", "Shilling"), not the full
                // name: "Kenyan shilling" would give the answer away.
                $unit = $this->currencyUnit($country['currency']);
                $pool = fn (array $from) => array_values(array_unique(array_filter(
                    array_map(fn ($c) => $this->currencyUnit($c['currency']), $from),
                    fn ($other) => $other !== $unit
                )));

                $sameContinent = $pool(array_filter($withCurrency, fn ($c) => $c['continent'] === $country['continent']));
                $wrong = count($sameContinent) >= 3 ? $sameContinent : $pool($withCurrency);

                $rows[] = $this->row(
                    "gen-currency-{$slug}", $region, 'culture', self::DIFFICULTY_BY_TIER[min(3, $tier + 1)],
                    "What is the currency of {$the}?",
                    $unit, $this->choose($wrong, 3, "currency-{$slug}"),
                    "The currency of {$country['name']} is the {$country['currency']}.", 'generated'
                );
            }
        }

        // "Mexico City is the capital of which country?" answers itself.
        return array_values(array_filter(
            $rows,
            fn ($row) => mb_stripos($row['question'], $row['options'][$row['correct_answer']]) === false
        ));
    }

    /** "ET" -> the Ethiopian flag emoji (two regional-indicator letters). */
    private function flag(string $iso2): string
    {
        return implode('', array_map(
            fn (string $letter) => mb_chr(0x1F1E6 + ord($letter) - ord('A'), 'UTF-8'),
            str_split(strtoupper($iso2))
        ));
    }

    /** "Ethiopian birr" -> "Birr", "Pound sterling" -> "Pound". */
    private function currencyUnit(string $currency): string
    {
        if ($currency === 'Pound sterling') {
            return 'Pound';
        }

        $words = explode(' ', $currency);

        return mb_convert_case(end($words), MB_CASE_TITLE, 'UTF-8');
    }

    // ------------------------------------------------------------- helpers

    private function row(string $id, string $region, string $topic, string $difficulty, string $question, string $answer, array $wrong, ?string $explanation, string $source, ?string $textHash = null): array
    {
        // Shuffle deterministically so the answer position is spread evenly
        // but identical on every import.
        $options = $this->choose(array_merge([$answer], $wrong), 4, "order-{$id}");

        return [
            'question_id' => $id,
            'question' => $question,
            'text_hash' => $textHash ?? GeoQuestion::fingerprint($question),
            'options' => $options,
            'correct_answer' => array_search($answer, $options, true),
            'category' => $region,
            'topic' => $topic,
            'source' => $source,
            'difficulty' => $difficulty,
            'explanation' => $explanation ?? "The correct answer is {$answer}.",
            'points' => self::POINTS[$difficulty] ?? 100,
            'is_active' => true,
        ];
    }

    /** Pick $count items in an order fixed by $seed. */
    private function choose(array $items, int $count, string $seed): array
    {
        $items = array_values(array_unique($items));
        usort($items, fn ($a, $b) => strcmp(sha1($seed . '|' . $a), sha1($seed . '|' . $b)));

        return array_slice($items, 0, $count);
    }

    private function slug(string $name): string
    {
        return Str::slug($name);
    }

    private function read(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("Question source file not found: {$path}");
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data)) {
            throw new RuntimeException("Question source file is not valid JSON: {$path}");
        }

        return $data;
    }

    /**
     * Refuse to import anything malformed: a broken question in the bank
     * costs a player a strike they did not deserve.
     */
    private function validated(array $rows): array
    {
        $ids = [];
        $hashes = [];
        $errors = [];

        foreach ($rows as $row) {
            $label = "{$row['question_id']} ({$row['question']})";

            if (isset($ids[$row['question_id']])) {
                $errors[] = "Duplicate id: {$label}";
            }
            if (isset($hashes[$row['text_hash']])) {
                $errors[] = "Same question twice: {$label} and {$hashes[$row['text_hash']]}";
            }
            if (count($row['options']) !== 4 || count(array_unique($row['options'])) !== 4) {
                $errors[] = "Needs four different options: {$label}";
            }
            if (!is_int($row['correct_answer']) || $row['correct_answer'] < 0 || $row['correct_answer'] > 3) {
                $errors[] = "Answer is not one of the options: {$label}";
            }
            if (!in_array($row['category'], ['ethiopia', 'africa', 'world'], true)) {
                $errors[] = "Unknown region '{$row['category']}': {$label}";
            }
            if (isset($row['options'][$row['correct_answer']]) && mb_stripos($row['question'], $row['options'][$row['correct_answer']]) !== false) {
                $errors[] = "Question contains its own answer: {$label}";
            }
            if (!isset(self::POINTS[$row['difficulty']])) {
                $errors[] = "Unknown difficulty '{$row['difficulty']}': {$label}";
            }

            $ids[$row['question_id']] = true;
            $hashes[$row['text_hash']] = $row['question_id'];
        }

        if ($errors !== []) {
            throw new RuntimeException("Question bank has problems:\n - " . implode("\n - ", array_slice($errors, 0, 25)));
        }

        return $rows;
    }
}
