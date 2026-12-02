<?php

namespace reusser\typesense\support;

/**
 * Suggested searches from analytics: searched at least twice, found something, not too short.
 * Topped up from a fixed list so a new site still shows suggestions.
 */
final class PopularSearches
{
    /**
     * @param  array<int, array{query: string, searches: int, found: int}>  $rows  most searched first
     * @param  string[]  $fallback
     * @return string[]
     */
    public static function pick(array $rows, int $limit, array $fallback = []): array
    {
        $picked = [];
        foreach ($rows as $row) {
            if ($row['found'] > 0 && $row['searches'] >= 2 && mb_strlen($row['query']) >= 3) {
                $picked[mb_strtolower($row['query'])] = $row['query'];
            }
        }

        foreach ($fallback as $term) {
            $picked[mb_strtolower($term)] ??= $term;
        }

        return array_slice(array_values($picked), 0, $limit);
    }
}
