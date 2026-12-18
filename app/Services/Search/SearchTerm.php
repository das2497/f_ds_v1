<?php

namespace App\Services\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * How the store search reads what a shopper typed, shared by everything
 * that can be searched so products and categories match alike.
 */
class SearchTerm
{
    /**
     * Symbols on their own ("&", "-") are dropped, so "toys & games" and
     * "toys games" search alike. Capped to keep very long input cheap.
     *
     * @return non-empty-list<string>
     */
    public static function words(string $term): array
    {
        $words = collect(preg_split('/\s+/u', trim($term)) ?: [])
            ->filter(fn (string $word) => preg_match('/[\p{L}\p{N}]/u', $word) === 1)
            ->unique()
            ->take(8)
            ->values()
            ->all();

        return $words ?: [trim($term)];
    }

    /**
     * LIKE patterns for one search word. The word itself matches anywhere;
     * its other form (lamps/lamp, battery/batteries) only at the start of a
     * word, because a shortened form inside a word matches unrelated ones.
     *
     * @return non-empty-list<string>
     */
    public static function patterns(string $word): array
    {
        $patterns = ['%'.$word.'%'];

        // Not plurals, though Str::singular() would shorten them: "plus"
        // (plu) would find "plug", and "men" (man) would find "manual".
        $isSingular = preg_match('/(us|is|ss|^lens|^men)$/i', $word) === 1;

        foreach ([$isSingular ? $word : Str::singular($word), Str::plural($word)] as $form) {
            if (mb_strlen($form) >= 3 && mb_stripos($form, $word) === false) {
                $patterns[] = $form.'%';
                $patterns[] = '% '.$form.'%';
            }
        }

        return $patterns;
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  non-empty-list<string>  $patterns
     */
    public static function whereLikeAny(Builder $query, string $column, array $patterns): void
    {
        $query->where(function (Builder $q) use ($column, $patterns) {
            foreach ($patterns as $pattern) {
                $q->orWhere($column, 'like', $pattern);
            }
        });
    }

    /**
     * Requires every word of the term to appear in the column, in any order.
     *
     * @param  Builder<covariant Model>  $query
     */
    public static function whereMatches(Builder $query, string $column, string $term): void
    {
        foreach (self::words($term) as $word) {
            self::whereLikeAny($query, $column, self::patterns($word));
        }
    }
}
