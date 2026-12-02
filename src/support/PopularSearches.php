<?php

namespace reusser\typesense\support;

/**
 * Suggested searches from analytics. These end up on every page, so anything a visitor could push in
 * (by replaying a beacon) or that could be personal is filtered out:
 * - searched on several different days, so a burst of replays doesn't count
 * - found something, 3–40 characters, no emails, links, domains or long digit runs
 * The caller also checks every word appears in an indexed title (see TypesenseVariable::popularSearches()).
 */
final class PopularSearches
{
    public const MIN_DAYS = 3;

    public const MAX_LENGTH = 40;

    /**
     * @param  array<int, array{query: string, searches: int, found: int, days?: int}>  $rows  most searched first
     * @return string[]
     */
    public static function candidates(array $rows): array
    {
        $queries = [];
        foreach ($rows as $row) {
            $query = $row['query'];
            if ($row['found'] > 0 && ($row['days'] ?? 0) >= self::MIN_DAYS && self::_looksSafe($query)) {
                $queries[] = $query;
            }
        }

        return $queries;
    }

    /**
     * @param  string[]  $queries  vetted, most searched first
     * @param  string[]  $fallback
     * @return string[]
     */
    public static function pick(array $queries, int $limit, array $fallback = []): array
    {
        $picked = [];
        foreach (array_merge($queries, $fallback) as $term) {
            $picked[mb_strtolower($term)] ??= $term;
        }

        return array_slice(array_values($picked), 0, $limit);
    }

    private static function _looksSafe(string $query): bool
    {
        $length = mb_strlen($query);

        return $length >= 3
            && $length <= self::MAX_LENGTH
            && !preg_match('/@|https?:|www\.|\.[a-z]{2,}\b|\d{5,}/iu', $query);
    }
}
