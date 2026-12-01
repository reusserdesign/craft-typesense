<?php

namespace reusser\typesense\support;

use reusser\typesense\models\IndexDefinition;

/**
 * Disjunctive faceting: each facet's counts ignore its own filter but keep the others', so every option stays
 * visible after one is picked. Built as one multi-search: the main search, plus a count-only search for each
 * facet that has a filter.
 */
final class FacetedQuery
{
    /**
     * @param  array<string, mixed>  $options  same as SearchParams::build()
     * @return array<int, array<string, mixed>>
     */
    public static function searches(IndexDefinition $index, ?string $query, array $options): array
    {
        $searches = [SearchParams::build($index, $query, $options)];
        $filters = $options['filters'] ?? [];

        foreach (self::_filteredFacets($options) as $facet) {
            $without = $filters;
            unset($without[$facet]);

            $searches[] = array_merge(SearchParams::build($index, $query, [
                'filters' => $without,
                'facets' => [$facet],
            ] + $options), ['per_page' => 1, 'page' => 1, 'include_fields' => 'id']);

            if (FilterBuilder::build($without) === '') {
                unset($searches[array_key_last($searches)]['filter_by']);
            }
        }

        return $searches;
    }

    /**
     * @param  array<int, array<string, mixed>>  $responses  in the order searches() returned
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public static function merge(array $responses, array $options): array
    {
        $main = $responses[0] ?? ['found' => 0, 'hits' => []];
        if (isset($main['error'])) {
            return $main;
        }

        $counts = [];
        foreach ($main['facet_counts'] ?? [] as $facet) {
            $counts[$facet['field_name']] = $facet;
        }

        foreach (self::_filteredFacets($options) as $i => $facet) {
            foreach ($responses[$i + 1]['facet_counts'] ?? [] as $count) {
                if ($count['field_name'] === $facet) {
                    $counts[$facet] = $count;
                }
            }
        }

        $main['facet_counts'] = array_values(array_intersect_key(
            array_replace(array_flip($options['facets'] ?? []), $counts),
            $counts,
        ));

        return $main;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return string[]
     */
    private static function _filteredFacets(array $options): array
    {
        $filters = $options['filters'] ?? [];

        return array_values(array_filter(
            $options['facets'] ?? [],
            fn (string $facet) => isset($filters[$facet]) && $filters[$facet] !== '' && $filters[$facet] !== [],
        ));
    }
}
