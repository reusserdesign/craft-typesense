<?php

namespace reusser\typesense\engines\meilisearch;

use InvalidArgumentException;
use reusser\typesense\engines\EngineInterface;
use reusser\typesense\engines\SearchRequest;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\support\FacetedQuery;
use reusser\typesense\support\Paging;
use reusser\typesense\support\Ranking;
use reusser\typesense\support\Snippets;

/**
 * Translates between the plugin and Meilisearch: index settings from a definition, multi-search queries from a
 * SearchRequest, and Meilisearch responses back into the shared response shape (see EngineInterface).
 */
final class MeilisearchQuery
{
    private const OPERATORS = ['=', '!=', '>', '>=', '<', '<='];

    /** Pages bigger than this skip highlighting; snippets for them come from a `snippets` search. */
    private const HIGHLIGHT_MAX = 100;

    private const CROP_WORDS = 30;

    private const NUMERIC = ['int32', 'int64', 'float'];

    /**
     * Same input as FilterBuilder: scalar, list (any of), or operator map. `raw` is appended verbatim.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function filter(array $filters): string
    {
        $parts = [];

        foreach ($filters as $field => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if ($field === 'raw') {
                $parts[] = (string) $value;

                continue;
            }

            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $field)) {
                throw new InvalidArgumentException("Invalid filter field \"$field\".");
            }

            if (is_array($value) && array_is_list($value)) {
                $parts[] = sprintf('%s IN [%s]', $field, implode(', ', array_map(self::_value(...), $value)));

                continue;
            }

            if (is_array($value)) {
                foreach ($value as $operator => $operand) {
                    if (!in_array($operator, self::OPERATORS, true)) {
                        throw new InvalidArgumentException("Invalid filter operator \"$operator\".");
                    }
                    $parts[] = sprintf('%s %s %s', $field, $operator, self::_value($operand));
                }

                continue;
            }

            $parts[] = sprintf('%s = %s', $field, self::_value($value));
        }

        return implode(' AND ', $parts);
    }

    /**
     * Index settings for a definition. Meilisearch ranks earlier searchable attributes higher, so queryBy order
     * stands in for field weights.
     *
     * @return array<string, mixed>
     */
    public static function settings(IndexDefinition $index): array
    {
        $fields = $index->schema('')['fields'];

        $sortable = array_values(array_map(
            fn (array $f) => $f['name'],
            array_filter($fields, fn (array $f) => !empty($f['sort']) || in_array($f['type'], self::NUMERIC, true)),
        ));

        $rules = ['words', 'typo', 'proximity', 'attribute', 'sort', 'exactness'];
        if (Ranking::combines($index->ranking)) {
            $rules[] = Ranking::RANK_FIELD . ':desc';
        } elseif ($index->ranking !== false) {
            foreach (['priority', 'recency'] as $key) {
                if (!empty($index->ranking[$key])) {
                    $rules[] = $index->ranking[$key] . ':desc';
                }
            }
        }

        return [
            'searchableAttributes' => array_values($index->queryBy),
            'filterableAttributes' => array_values(array_unique([...$index->facetFields(), 'elementId'])),
            'sortableAttributes' => array_values(array_unique($sortable)),
            'rankingRules' => $rules,
            'pagination' => ['maxTotalHits' => 10000],
            'faceting' => ['maxValuesPerFacet' => 100],
            // Years and version numbers must match exactly, as with Typesense
            'typoTolerance' => ['disableOnNumbers' => true],
        ];
    }

    /**
     * @return array{searches: array<int, array<string, mixed>>, facets: int, snippets: bool, options: array<string, mixed>, faceted: bool}
     */
    public static function plan(string $indexUid, SearchRequest $request): array
    {
        $options = $request->optionsFor(EngineInterface::MEILISEARCH);
        $snippets = $options['snippets'] ?? null;

        $main = self::_query($indexUid, $request, $options, $request->page, $request->perPage, $snippets === null && $request->perPage <= self::HIGHLIGHT_MAX);

        $facetSearches = [];
        if ($request->faceted) {
            foreach (self::_filteredFacets($options) as $facet) {
                $without = $options;
                unset($without['filters'][$facet]);
                $count = self::_query($indexUid, $request, ['facets' => [$facet]] + $without, 1, 0, false);
                $facetSearches[] = $count;
            }
        }

        $snippetSearch = null;
        if ($snippets !== null) {
            $snippetOptions = $options;
            unset($snippetOptions['facets']);
            $snippetSearch = self::_query(
                $indexUid,
                $request,
                $snippetOptions,
                max(1, (int) ($snippets['page'] ?? 1)),
                max(1, min(Paging::CHUNK, (int) ($snippets['perPage'] ?? 20))),
                true,
            );
        }

        return [
            'searches' => array_merge([$main], $facetSearches, $snippetSearch ? [$snippetSearch] : []),
            'facets' => count($facetSearches),
            'snippets' => $snippetSearch !== null,
            'options' => $options,
            'faceted' => $request->faceted,
        ];
    }

    /**
     * @param  array{searches: array<int, array<string, mixed>>, facets: int, snippets: bool, options: array<string, mixed>, faceted: bool}  $plan
     * @param  array<int, array<string, mixed>>  $responses  raw Meilisearch results, in the order of $plan['searches']
     * @return array<string, mixed>
     */
    public static function combine(array $plan, array $responses): array
    {
        $responses = array_map(self::normalize(...), $responses);
        $main = $responses[0] ?? ['found' => 0, 'hits' => []];

        if ($plan['snippets']) {
            $main = Snippets::apply($main, $responses[1 + $plan['facets']] ?? []);
        }

        if ($plan['faceted']) {
            $main = FacetedQuery::merge(array_merge([$main], array_slice($responses, 1, $plan['facets'])), $plan['options']);
        }

        return $main;
    }

    /**
     * @param  array<string, mixed>  $response  one Meilisearch search result
     * @return array<string, mixed>
     */
    public static function normalize(array $response): array
    {
        if (isset($response['error']) || isset($response['message'], $response['code'])) {
            return ['found' => 0, 'hits' => [], 'error' => (string) ($response['error'] ?? $response['message'])];
        }

        $hits = [];
        foreach ($response['hits'] ?? [] as $hit) {
            $highlight = [];
            foreach ($hit['_formatted'] ?? [] as $field => $value) {
                $values = array_values(array_filter((array) $value, fn ($v) => is_string($v) && str_contains($v, '<mark>')));
                if ($field === 'elementId' || $values === []) {
                    continue;
                }
                preg_match_all('/<mark>(.*?)<\/mark>/su', implode(' ', $values), $m);
                $highlight[$field] = ['snippet' => $values[0], 'matched_tokens' => array_values(array_unique($m[1]))];
            }

            $hits[] = ['document' => ['elementId' => (int) ($hit['elementId'] ?? 0)], 'highlight' => $highlight];
        }

        $facets = [];
        foreach ($response['facetDistribution'] ?? [] as $field => $counts) {
            arsort($counts);
            $facets[] = [
                'field_name' => (string) $field,
                'counts' => array_map(fn ($value, $count) => ['value' => (string) $value, 'count' => (int) $count], array_keys($counts), $counts),
            ];
        }

        return [
            'found' => (int) ($response['totalHits'] ?? $response['estimatedTotalHits'] ?? count($hits)),
            'hits' => $hits,
            'facet_counts' => $facets,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $rules  synonym rules keyed by id
     * @return array<string, string[]>
     */
    public static function synonyms(array $rules): array
    {
        $map = [];

        foreach ($rules as $rule) {
            $words = $rule['synonyms'] ?? [];
            if (isset($rule['root'])) {
                $map[$rule['root']] = array_values(array_unique([...($map[$rule['root']] ?? []), ...$words]));

                continue;
            }

            foreach ($words as $word) {
                $others = array_values(array_filter($words, fn ($w) => $w !== $word));
                $map[$word] = array_values(array_unique([...($map[$word] ?? []), ...$others]));
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function _query(string $indexUid, SearchRequest $request, array $options, int $page, int $perPage, bool $highlight): array
    {
        $filters = $options['filters'] ?? [];
        if (isset($options['siteId'])) {
            $filters['siteId'] = (int) $options['siteId'];
        }

        $query = [
            'indexUid' => $indexUid,
            'q' => $request->query,
            'page' => $page,
            'hitsPerPage' => $perPage,
            'attributesToRetrieve' => ['elementId'],
        ];

        $filter = self::filter($filters);
        if ($filter !== '') {
            $query['filter'] = $filter;
        }

        if (!empty($options['facets'])) {
            $query['facets'] = array_values($options['facets']);
        }

        if (!empty($options['sort'])) {
            $query['sort'] = array_map('trim', explode(',', (string) $options['sort']));
        }

        if ($highlight && $request->query !== '') {
            $fields = array_values($request->index->queryBy);
            $query['attributesToRetrieve'] = ['elementId', ...$fields];
            $query['attributesToHighlight'] = $fields;
            $query['attributesToCrop'] = $fields;
            $query['cropLength'] = self::CROP_WORDS;
            $query['highlightPreTag'] = '<mark>';
            $query['highlightPostTag'] = '</mark>';
        }

        return array_merge($query, $options['params'] ?? []);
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

    private static function _value(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            default => '"' . addcslashes((string) $value, '"\\') . '"',
        };
    }
}
