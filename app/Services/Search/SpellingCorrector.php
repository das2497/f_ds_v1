<?php

namespace App\Services\Search;

use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Suggests a corrected search term ("lmap" → "lamp") from the words in the
 * store's own product, category and subcategory names. Meant for searches
 * that found nothing, so a correctly spelled search is never second-guessed.
 */
class SpellingCorrector
{
    private const CACHE_KEY = 'search:vocabulary';

    private const CACHE_SECONDS = 600;

    /** Shorter words are too close to too many others to guess at. */
    private const MIN_WORD_LENGTH = 3;

    /** From this length, a half-typed word may match the start of a longer one. */
    private const MIN_PREFIX_LENGTH = 5;

    /** From this length, two mistakes are allowed instead of one. */
    private const TWO_MISTAKES_LENGTH = 8;

    private const MAX_WORDS = 8;

    /**
     * The corrected term in lower case, or null when there's nothing to fix.
     */
    public function correct(string $term): ?string
    {
        $term = Str::lower(Str::squish($term));
        $vocabulary = $this->vocabulary();

        $corrected = preg_replace_callback(
            "/[\\p{L}\\p{N}']+/u",
            fn (array $match) => $this->correctWord($match[0], $vocabulary) ?? $match[0],
            $term,
            self::MAX_WORDS,
        );

        return $corrected === null || $corrected === $term ? null : $corrected;
    }

    /**
     * @param  array<string, int>  $vocabulary
     */
    private function correctWord(string $word, array $vocabulary): ?string
    {
        if (mb_strlen($word) < self::MIN_WORD_LENGTH || preg_match('/\p{N}/u', $word) === 1) {
            return null;
        }

        $forms = array_filter(
            array_unique([$word, Str::singular($word)]),
            fn (string $form) => mb_strlen($form) >= self::MIN_WORD_LENGTH,
        );
        $best = null;
        $bestScore = null;

        foreach ($vocabulary as $candidate => $count) {
            $candidate = (string) $candidate;

            foreach ($forms as $form) {
                if (str_contains($candidate, $form)) {
                    return null; // Spelled like something the store has.
                }

                $score = $this->score($form, $candidate);

                // Fewest mistakes first, then whole words, then common ones.
                if ($score !== null && ($bestScore === null || [...$score, -$count] < $bestScore)) {
                    $best = $candidate;
                    $bestScore = [...$score, -$count];
                }
            }
        }

        return $best;
    }

    /**
     * @return array{int, int}|null mistakes and whether only the start of the candidate matched, or null when too different
     */
    private function score(string $word, string $candidate): ?array
    {
        $wordLetters = mb_str_split($word);
        $candidateLetters = mb_str_split($candidate);
        $length = count($wordLetters);
        $allowed = $length >= self::TWO_MISTAKES_LENGTH ? 2 : 1;

        // People rarely get the first letter wrong, except by swapping it
        // with the second.
        $sameStart = $wordLetters[0] === $candidateLetters[0];
        $swappedStart = isset($wordLetters[1], $candidateLetters[1])
            && $wordLetters[0] === $candidateLetters[1]
            && $wordLetters[1] === $candidateLetters[0];

        if (! $sameStart && ! $swappedStart) {
            return null;
        }

        if ($length === self::MIN_WORD_LENGTH) {
            return $this->isShortWordTypo($wordLetters, $candidateLetters) ? [1, 0] : null;
        }

        if (abs(count($candidateLetters) - $length) <= $allowed) {
            $distance = $this->distance($wordLetters, $candidateLetters);

            if ($distance <= $allowed) {
                return [$distance, 0];
            }
        }

        if ($length >= self::MIN_PREFIX_LENGTH) {
            foreach ([$length, $length + 1, $length - 1] as $prefixLength) {
                if ($prefixLength < count($candidateLetters)
                    && $this->distance($wordLetters, array_slice($candidateLetters, 0, $prefixLength)) <= 1) {
                    return [1, 1];
                }
            }
        }

        return null;
    }

    /**
     * Three-letter words are one letter away from many real ones (cup/cap,
     * cat/coat), so only clear slips count: two letters swapped (mgu → mug),
     * or a letter left out of something with no vowel (lmp → lamp).
     *
     * @param  list<string>  $word
     * @param  list<string>  $candidate
     */
    private function isShortWordTypo(array $word, array $candidate): bool
    {
        if (abs(count($candidate) - count($word)) > 1 || $this->distance($word, $candidate) !== 1) {
            return false;
        }

        if (count($candidate) === count($word)) {
            sort($word);
            sort($candidate);

            return $word === $candidate;
        }

        return count($candidate) > count($word) && array_intersect($word, ['a', 'e', 'i', 'o', 'u', 'y']) === [];
    }

    /**
     * Edit distance where swapping two neighbouring letters counts as one
     * mistake; PHP's levenshtein() counts two and isn't multibyte-safe.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function distance(array $a, array $b): int
    {
        $rows = [range(0, count($b))];

        foreach ($a as $i => $letterA) {
            $rows[$i + 1] = [$i + 1];

            foreach ($b as $j => $letterB) {
                $cost = $letterA === $letterB ? 0 : 1;
                $value = min($rows[$i][$j + 1] + 1, $rows[$i + 1][$j] + 1, $rows[$i][$j] + $cost);

                if ($i > 0 && $j > 0 && $letterA === $b[$j - 1] && $a[$i - 1] === $letterB) {
                    $value = min($value, $rows[$i - 1][$j - 1] + 1);
                }

                $rows[$i + 1][$j + 1] = $value;
            }
        }

        return $rows[count($a)][count($b)];
    }

    /**
     * Words from everything the store search can find, with how many
     * products use each.
     *
     * @return array<string, int>
     */
    private function vocabulary(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, function () {
            $counts = [];

            Product::query()
                ->with(['category:id,name', 'subcategory:id,name'])
                ->where('is_active', true)
                ->where('is_customizable', false)
                ->select(['id', 'title', 'category_id', 'subcategory_id'])
                ->chunkById(500, function ($products) use (&$counts) {
                    foreach ($products as $product) {
                        $text = Str::lower("{$product->title} {$product->category?->name} {$product->subcategory?->name}");
                        preg_match_all("/[\\p{L}\\p{N}']{3,}/u", $text, $matches);

                        foreach (array_unique($matches[0]) as $word) {
                            $counts[$word] = ($counts[$word] ?? 0) + 1;
                        }
                    }
                });

            return $counts;
        });
    }
}
