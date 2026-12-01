<?php

namespace reusser\typesense\support;

/**
 * Turns an index's `ranking` config into Typesense search params.
 *
 * Defaults (no config needed):
 * - `sum_score`, so a term matching in several fields beats one matching in a single field
 * - weights from `queryBy` order (4,2,1…), so a title match beats a body match
 * - typo matches always included. Typesense only adds them under 100 results by default, so a filtered
 *   search found more than an unfiltered one and facet counts didn't add up
 *
 * Options: `weights` (int[]), `priority` and `recency` (sortable fields used as tie-breakers),
 * `preferLanguage` (a language code ranked first for Latin-script queries) and `languageField` (default `language`).
 */
final class Ranking
{
    /** Typesense allows at most 3 sort fields. */
    private const MAX_SORT_FIELDS = 3;

    /**
     * @param  array<string, mixed>|false  $ranking
     * @param  string[]  $queryBy
     * @return array<string, mixed>
     */
    public static function params(array|false $ranking, array $queryBy, string $query): array
    {
        if ($ranking === false) {
            return [];
        }

        $query = trim($query);
        $params = [
            'text_match_type' => 'sum_score',
            'typo_tokens_threshold' => 100000,
        ];

        $weights = $ranking['weights'] ?? self::_defaultWeights(count($queryBy));
        if ($weights !== []) {
            $params['query_by_weights'] = implode(',', array_map('intval', $weights));
        }

        $sort = [];
        $isSearch = $query !== '' && $query !== '*';

        if ($isSearch && !empty($ranking['preferLanguage']) && Language::isLatin($query)) {
            $field = $ranking['languageField'] ?? 'language';
            $sort[] = sprintf('_eval(%s:=%s):desc', $field, $ranking['preferLanguage']);
        }

        if ($isSearch) {
            $sort[] = '_text_match:desc';
        }

        foreach (['priority', 'recency'] as $key) {
            if (!empty($ranking[$key])) {
                $sort[] = $ranking[$key] . ':desc';
            }
        }

        if ($sort !== []) {
            $params['sort_by'] = implode(',', array_slice($sort, 0, self::MAX_SORT_FIELDS));
        }

        return $params;
    }

    /**
     * @return int[]
     */
    private static function _defaultWeights(int $fields): array
    {
        if ($fields < 2) {
            return [];
        }

        // Halve per field, capped so long field lists stay within Typesense's 0–127 range
        return array_map(fn (int $i) => max(1, min(127, 2 ** ($fields - 1 - $i))), range(0, $fields - 1));
    }
}
