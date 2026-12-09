<?php

namespace reusser\search\support;

/**
 * Turns an index's `ranking` config into Typesense search params.
 *
 * Defaults (no config needed):
 * - `sum_score`, so a term matching in several fields beats one matching in a single field
 * - weights from `queryBy` order (4,2,1…), so a title match beats a body match
 * - no typos on numbers: years, episode and version numbers must match exactly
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
     * Priority and recency in one sortable number, so they take one sort slot. With the language preference
     * there were four sort keys and recency got dropped: equal matches came out oldest first.
     */
    public const RANK_FIELD = 'rankScore';

    /** Wider than any Unix timestamp we'll see, so priority always outranks recency. */
    private const PRIORITY_STEP = 10_000_000_000;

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
            // "2026" was one typo from every year 2020–2029, so old pages matched a year search as well as new ones
            'enable_typos_for_numerical_tokens' => false,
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

        if (self::_combines($ranking)) {
            $sort[] = self::RANK_FIELD . ':desc';
        } else {
            foreach (['priority', 'recency'] as $key) {
                if (!empty($ranking[$key])) {
                    $sort[] = $ranking[$key] . ':desc';
                }
            }
        }

        if ($sort !== []) {
            $params['sort_by'] = implode(',', array_slice($sort, 0, self::MAX_SORT_FIELDS));
        }

        return $params;
    }

    /**
     * Per-field weights in queryBy order: `ranking.weights`, or halving per field. Empty when unweighted.
     *
     * @param  array<string, mixed>|false  $ranking
     * @return int[]
     */
    public static function weights(array|false $ranking, int $fields): array
    {
        if ($ranking === false) {
            return [];
        }

        return array_map('intval', $ranking['weights'] ?? self::_defaultWeights($fields));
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

    /**
     * The combined priority/recency value for a document, or null when the ranking doesn't use both.
     *
     * @param  array<string, mixed>|false  $ranking
     * @param  array<string, mixed>  $document
     */
    public static function rankScore(array|false $ranking, array $document): ?int
    {
        if (!self::_combines($ranking)) {
            return null;
        }

        $priority = max(0, (int) ($document[$ranking['priority']] ?? 0));
        $recency = max(0, min(self::PRIORITY_STEP - 1, (int) ($document[$ranking['recency']] ?? 0)));

        return $priority * self::PRIORITY_STEP + $recency;
    }

    /**
     * @param  array<string, mixed>|false  $ranking
     */
    public static function combines(array|false $ranking): bool
    {
        return self::_combines($ranking);
    }

    /**
     * @param  array<string, mixed>|false  $ranking
     */
    private static function _combines(array|false $ranking): bool
    {
        return $ranking !== false && !empty($ranking['priority']) && !empty($ranking['recency']);
    }
}
