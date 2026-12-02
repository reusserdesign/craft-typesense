<?php

namespace reusser\typesense\support;

/**
 * Joins search counts with click counts per query, for the analytics utility.
 */
final class ClickStats
{
    /**
     * @param  array<int, array{indexHandle: string, query: string, searches: int, found: int}>  $searches
     * @param  array<int, array{indexHandle: string, query: string, clicks: int, position: float|int}>  $clicks
     * @return array<int, array{indexHandle: string, query: string, searches: int, found: int, clicks: int, ctr: float, position: float|null}>
     */
    public static function merge(array $searches, array $clicks): array
    {
        $byQuery = [];
        foreach ($clicks as $row) {
            $byQuery[$row['indexHandle'] . "\0" . $row['query']] = $row;
        }

        return array_map(function (array $row) use ($byQuery) {
            $click = $byQuery[$row['indexHandle'] . "\0" . $row['query']] ?? null;
            $clickCount = (int) ($click['clicks'] ?? 0);

            return $row + [
                'clicks' => $clickCount,
                // A search can lead to several clicks; the rate is about whether people found something
                'ctr' => $row['searches'] > 0 ? round(min(1, $clickCount / $row['searches']), 2) : 0.0,
                'position' => $click ? round((float) $click['position'], 1) : null,
            ];
        }, $searches);
    }

    /**
     * Searches that found results nobody clicked: the results are probably wrong.
     *
     * @param  array<int, array{query: string, searches: int, found: int, clicks: int}>  $rows  from merge()
     * @return array<int, array<string, mixed>>
     */
    public static function unclicked(array $rows, int $minSearches = 2): array
    {
        $rows = array_values(array_filter(
            $rows,
            fn (array $row) => $row['found'] > 0 && $row['clicks'] === 0 && $row['searches'] >= $minSearches,
        ));
        usort($rows, fn (array $a, array $b) => $b['searches'] <=> $a['searches'] ?: strcmp($a['query'], $b['query']));

        return $rows;
    }
}
