<?php

namespace reusser\typesense\support;

/**
 * Typesense returns at most 250 hits per search. Bigger pages go out as several offset/limit searches in one
 * multi-search, then get stitched back together.
 */
final class Paging
{
    public const CHUNK = 250;

    /**
     * @param  array<string, mixed>  $params  from SearchParams::build()
     * @return array<int, array<string, mixed>>
     */
    public static function split(array $params): array
    {
        $perPage = (int) $params['per_page'];
        if ($perPage <= self::CHUNK) {
            return [$params];
        }

        $start = ((int) $params['page'] - 1) * $perPage;
        $base = $params;
        unset($base['page'], $base['per_page']);
        $chunks = [];

        for ($taken = 0; $taken < $perPage; $taken += self::CHUNK) {
            $chunk = $base + ['offset' => $start + $taken, 'limit' => min(self::CHUNK, $perPage - $taken)];
            // Only the first chunk needs facet counts
            if ($taken > 0) {
                unset($chunk['facet_by'], $chunk['max_facet_values']);
            }
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * @param  array<int, array<string, mixed>>  $responses  in the order split() returned
     * @return array<string, mixed>
     */
    public static function merge(array $responses): array
    {
        foreach ($responses as $response) {
            if (isset($response['error'])) {
                return $response;
            }
        }

        $merged = $responses[0] ?? ['found' => 0, 'hits' => []];
        foreach (array_slice($responses, 1) as $response) {
            array_push($merged['hits'], ...($response['hits'] ?? []));
        }

        return $merged;
    }
}
