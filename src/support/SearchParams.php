<?php

namespace reusser\typesense\support;

use reusser\typesense\models\IndexDefinition;

final class SearchParams
{
    /** Largest page; anything over 250 is fetched in chunks (see Paging). */
    public const MAX_RESULTS = 1000;

    /**
     * @param  array{filters?: array<string, mixed>, facets?: string[], page?: int, perPage?: int, sort?: string, siteId?: int, params?: array<string, mixed>}  $options
     * @return array<string, mixed>
     */
    public static function build(IndexDefinition $index, ?string $query, array $options): array
    {
        $query = trim((string) $query);
        $queryBy = implode(',', $index->queryBy);

        $filters = $options['filters'] ?? [];
        if (isset($options['siteId'])) {
            $filters['siteId'] = (int) $options['siteId'];
        }

        $params = [
            'q' => $query === '' ? '*' : $query,
            'query_by' => $queryBy,
            'page' => max(1, (int) ($options['page'] ?? 1)),
            'per_page' => min(self::MAX_RESULTS, max(1, (int) ($options['perPage'] ?? 20))),
            // Results load from Craft by id, so only elementId and snippets come back. Returning whole documents
            // (and highlight_full_fields) meant megabytes of body text per search.
            'include_fields' => 'elementId',
            'highlight_fields' => $queryBy,
        ];

        $filterBy = FilterBuilder::build($filters);
        if ($filterBy !== '') {
            $params['filter_by'] = $filterBy;
        }

        if (!empty($options['facets'])) {
            $params['facet_by'] = implode(',', $options['facets']);
            $params['max_facet_values'] = 100;
        }

        // Pinned hits skip filters by default, which would leak other sites' and sections' entries.
        // Always on: pins can come from the CP too, and it costs nothing without them.
        $params['filter_curated_hits'] = true;

        // Later wins: ranking defaults, the index's own params, the sort option, raw params
        $params = array_merge($params, Ranking::params($index->ranking, $index->queryBy, $query), $index->searchParams($query));

        if (!empty($options['sort'])) {
            $params['sort_by'] = $options['sort'];
        }

        return array_merge($params, $options['params'] ?? []);
    }
}
