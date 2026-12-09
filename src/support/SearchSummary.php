<?php

namespace reusser\search\support;

/**
 * Headline numbers for the CP overview and analytics pages.
 */
final class SearchSummary
{
    public const RANGES = [7, 30, 90];

    /**
     * @param  array<int, array{searches: int, found: int, clicks: int}>  $rows  from Analytics::withClicks()
     * @return array{searches: int, queries: int, zeroRate: float, ctr: float}
     */
    public static function totals(array $rows): array
    {
        $searches = $zero = $clicked = 0;
        foreach ($rows as $row) {
            $searches += $row['searches'];
            if ($row['found'] === 0) {
                $zero += $row['searches'];
            }
            // Same cap as ClickStats: one search can lead to several clicks
            $clicked += min($row['clicks'], $row['searches']);
        }

        return [
            'searches' => $searches,
            'queries' => count($rows),
            'zeroRate' => $searches ? round($zero / $searches, 2) : 0.0,
            'ctr' => $searches ? round($clicked / $searches, 2) : 0.0,
        ];
    }

    public static function days(mixed $value): int
    {
        $days = is_numeric($value) ? (int) $value : 0;

        return in_array($days, self::RANGES, true) ? $days : 30;
    }
}
