<?php

namespace reusser\typesense\support;

use reusser\typesense\models\IndexDefinition;

final class SearchParams
{
    public const MAX_PER_PAGE = 250;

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
            'per_page' => min(self::MAX_PER_PAGE, max(1, (int) ($options['perPage'] ?? 20))),
            'highlight_full_fields' => $queryBy,
        ];

        $filterBy = FilterBuilder::build($filters);
        if ($filterBy !== '') {
            $params['filter_by'] = $filterBy;
        }

        if (!empty($options['facets'])) {
            $params['facet_by'] = implode(',', $options['facets']);
            $params['max_facet_values'] = 100;
        }

        // Pinned hits skip filters by default, which would leak other sites' and sections' entries
        if ($index->pins !== []) {
            $params['filter_curated_hits'] = true;
        }

        // Later wins: ranking defaults, the index's own params, the sort option, raw params
        $params = array_merge($params, Ranking::params($index->ranking, $index->queryBy, $query), $index->searchParams($query));

        if (!empty($options['sort'])) {
            $params['sort_by'] = $options['sort'];
        }

        return array_merge($params, $options['params'] ?? []);
    }
}
