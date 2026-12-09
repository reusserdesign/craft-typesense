<?php

namespace reusser\search\engines\opensearch;

use InvalidArgumentException;
use reusser\search\engines\SearchRequest;
use reusser\search\engines\meilisearch\MeilisearchQuery;
use reusser\search\models\IndexDefinition;
use reusser\search\support\FacetedQuery;
use reusser\search\support\FilterParts;
use reusser\search\support\Paging;
use reusser\search\support\Ranking;
use reusser\search\support\Snippets;

/**
 * Translates between the plugin and OpenSearch/Elasticsearch: mappings from the schema, query DSL from a
 * SearchRequest, and responses back into the shared shape (see EngineInterface).
 *
 * String fields are `text` with a `keyword` subfield; filters, facets and sorts use the subfield. Synonyms are
 * expanded into the query and pins are boosted ids, both from rules stored in the index mapping's `_meta`, so
 * changing them never needs a reindex.
 */
final class OpenSearchQuery
{
    private const HIGHLIGHT_MAX = 100;

    /** Score added to pinned documents, minus their position, so they lead in pin order. */
    private const PIN_BOOST = 1_000_000;

    private const TYPES = [
        'int32' => 'integer',
        'int64' => 'long',
        'float' => 'double',
        'bool' => 'boolean',
        'int32[]' => 'integer',
        'int64[]' => 'long',
        'float[]' => 'double',
        'bool[]' => 'boolean',
    ];

    private const RANGE = ['>' => 'gt', '>=' => 'gte', '<' => 'lt', '<=' => 'lte'];

    /**
     * @return array{properties: array<string, array<string, mixed>>}
     */
    public static function mappings(IndexDefinition $index): array
    {
        $properties = [];

        foreach ($index->schema('')['fields'] as $field) {
            if (isset($field['embed'])) {
                continue;
            }

            $type = (string) $field['type'];
            $properties[$field['name']] = in_array($type, ['string', 'string[]'], true)
                ? ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]]]
                : ['type' => self::TYPES[$type] ?? 'keyword'];
        }

        return ['properties' => $properties];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{filter: array<int, mixed>, must_not: array<int, mixed>}
     */
    public static function filters(IndexDefinition $index, array $filters): array
    {
        $out = ['filter' => [], 'must_not' => []];

        $known = array_column($index->schema('')['fields'], 'name');

        foreach (FilterParts::parse($filters) as [$field, $operator, $value]) {
            // OpenSearch matches nothing on an unmapped field instead of failing, which hides typos
            if (!in_array($field, $known, true)) {
                throw new InvalidArgumentException("Unknown filter field \"$field\".");
            }
            $exact = self::_exact($index, $field);
            match ($operator) {
                'in' => $out['filter'][] = ['terms' => [$exact => array_values($value)]],
                '=' => $out['filter'][] = ['term' => [$exact => $value]],
                '!=' => $out['must_not'][] = ['term' => [$exact => $value]],
                default => $out['filter'][] = ['range' => [$exact => [self::RANGE[$operator] => $value]]],
            };
        }

        // raw: a query DSL clause as JSON
        $raw = FilterParts::raw($filters);
        if ($raw !== null) {
            $out['filter'][] = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    /**
     * @param  array{synonyms?: array<string, array<string, mixed>>, overrides?: array<string, array<string, mixed>>}  $rules  stored rules
     * @return array{searches: array<int, array<string, mixed>>, facets: int, snippets: bool, options: array<string, mixed>, faceted: bool}
     */
    public static function plan(SearchRequest $request, array $rules = [], string $engine = 'opensearch'): array
    {
        $options = $request->optionsFor($engine);
        $snippets = $options['snippets'] ?? null;

        $searches = [self::_body($request, $options, $rules, $request->page, $request->perPage, $snippets === null && $request->perPage <= self::HIGHLIGHT_MAX)];

        $facets = 0;
        if ($request->faceted) {
            foreach (self::_filteredFacets($options) as $facet) {
                $without = $options;
                unset($without['filters'][$facet]);
                $searches[] = self::_body($request, ['facets' => [$facet]] + $without, $rules, 1, 0, false);
                $facets++;
            }
        }

        if ($snippets !== null) {
            $snippetOptions = $options;
            unset($snippetOptions['facets']);
            $searches[] = self::_body(
                $request,
                $snippetOptions,
                $rules,
                max(1, (int) ($snippets['page'] ?? 1)),
                max(1, min(Paging::CHUNK, (int) ($snippets['perPage'] ?? 20))),
                true,
            );
        }

        return ['searches' => $searches, 'facets' => $facets, 'snippets' => $snippets !== null, 'options' => $options, 'faceted' => $request->faceted];
    }

    /**
     * @param  array{searches: array<int, mixed>, facets: int, snippets: bool, options: array<string, mixed>, faceted: bool}  $plan
     * @param  array<int, array<string, mixed>>  $responses  _msearch responses, in order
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
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    public static function normalize(array $response): array
    {
        if (isset($response['error'])) {
            $error = $response['error'];
            $reason = is_array($error) ? ($error['root_cause'][0]['reason'] ?? $error['reason'] ?? json_encode($error)) : $error;

            return ['found' => 0, 'hits' => [], 'error' => (string) $reason];
        }

        $hits = [];
        foreach ($response['hits']['hits'] ?? [] as $hit) {
            $highlight = [];
            foreach ($hit['highlight'] ?? [] as $field => $fragments) {
                $snippet = (string) ($fragments[0] ?? '');
                preg_match_all('/<mark>(.*?)<\/mark>/su', implode(' ', $fragments), $m);
                $highlight[$field] = ['snippet' => $snippet, 'matched_tokens' => array_values(array_unique($m[1]))];
            }
            $hits[] = ['document' => ['elementId' => (int) ($hit['_source']['elementId'] ?? 0)], 'highlight' => $highlight];
        }

        $facets = [];
        foreach ($response['aggregations'] ?? [] as $field => $agg) {
            $facets[] = [
                'field_name' => (string) $field,
                'counts' => array_map(
                    fn (array $b) => ['value' => (string) ($b['key_as_string'] ?? $b['key']), 'count' => (int) $b['doc_count']],
                    $agg['buckets'] ?? [],
                ),
            ];
        }

        $total = $response['hits']['total'] ?? 0;

        return ['found' => (int) (is_array($total) ? ($total['value'] ?? 0) : $total), 'hits' => $hits, 'facet_counts' => $facets];
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array{synonyms?: array<string, array<string, mixed>>, overrides?: array<string, array<string, mixed>>}  $rules
     * @return array<string, mixed>
     */
    private static function _body(SearchRequest $request, array $options, array $rules, int $page, int $perPage, bool $highlight): array
    {
        $index = $request->index;
        $filters = $options['filters'] ?? [];
        if (isset($options['siteId'])) {
            $filters['siteId'] = (int) $options['siteId'];
        }

        $bool = array_filter(self::filters($index, $filters));
        $query = $request->query;

        if ($query === '') {
            $bool['must'] = [['match_all' => (object) []]];
        } else {
            $weights = Ranking::weights($index->ranking, count($index->queryBy));
            $fields = array_map(
                fn (string $f, int $i) => isset($weights[$i]) ? "$f^{$weights[$i]}" : $f,
                array_values($index->queryBy),
                array_keys(array_values($index->queryBy)),
            );
            $match = fn (string $q) => ['multi_match' => ['query' => $q, 'fields' => $fields, 'type' => 'best_fields', 'fuzziness' => 'AUTO']];

            $variants = self::_variants($query, MeilisearchQuery::synonyms($rules['synonyms'] ?? []));
            $pin = self::_pin($query, $rules['overrides'] ?? []);

            if (count($variants) === 1 && $pin === null) {
                $bool['must'] = [$match($query)];
            } else {
                $bool['should'] = array_map($match, $variants);
                foreach ($pin['includes'] ?? [] as $include) {
                    $bool['should'][] = ['constant_score' => [
                        'filter' => ['ids' => ['values' => [(string) $include['id']]]],
                        'boost' => self::PIN_BOOST - (int) $include['position'],
                    ]];
                }
                if (!empty($pin['excludes'])) {
                    $bool['must_not'] = [...($bool['must_not'] ?? []), ['ids' => ['values' => array_map(fn ($e) => (string) $e['id'], $pin['excludes'])]]];
                }
                $bool['minimum_should_match'] = 1;
            }
        }

        $body = [
            'from' => ($page - 1) * $perPage,
            'size' => $perPage,
            'track_total_hits' => true,
            '_source' => ['elementId'],
            'query' => ['bool' => $bool],
        ];

        $sort = self::_sort($request, $options);
        if ($sort !== []) {
            $body['sort'] = $sort;
        }

        foreach ($options['facets'] ?? [] as $facet) {
            $body['aggs'][$facet] = ['terms' => ['field' => self::_exact($index, $facet), 'size' => 100]];
        }

        if ($highlight && $query !== '') {
            $fields = [];
            foreach (array_values($index->queryBy) as $i => $field) {
                $fields[$field] = $i === 0 ? ['number_of_fragments' => 0] : ['fragment_size' => 200, 'number_of_fragments' => 1];
            }
            $body['highlight'] = ['pre_tags' => ['<mark>'], 'post_tags' => ['</mark>'], 'fields' => $fields];
        }

        return array_merge($body, $options['params'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<int, array<string, mixed>>
     */
    private static function _sort(SearchRequest $request, array $options): array
    {
        $index = $request->index;
        $sort = [];

        if (!empty($options['sort'])) {
            foreach (explode(',', (string) $options['sort']) as $part) {
                [$field, $order] = array_pad(explode(':', trim($part)), 2, 'asc');
                $sort[] = [self::_exact($index, $field) => ['order' => $order]];
            }

            return $sort;
        }

        $tieBreakers = [];
        if (Ranking::combines($index->ranking)) {
            $tieBreakers[] = Ranking::RANK_FIELD;
        } elseif ($index->ranking !== false) {
            foreach (['priority', 'recency'] as $key) {
                if (!empty($index->ranking[$key])) {
                    $tieBreakers[] = $index->ranking[$key];
                }
            }
        }

        if ($tieBreakers === []) {
            return [];
        }

        if ($request->query !== '') {
            $sort[] = ['_score' => ['order' => 'desc']];
        }
        foreach ($tieBreakers as $field) {
            $sort[] = [$field => ['order' => 'desc', 'missing' => '_last']];
        }

        return $sort;
    }

    /**
     * The query, plus a copy with each word that has synonyms swapped for each synonym.
     *
     * @param  array<string, string[]>  $synonyms
     * @return string[]
     */
    private static function _variants(string $query, array $synonyms): array
    {
        $variants = [$query];
        $lower = mb_strtolower($query);

        foreach ($synonyms as $word => $alternatives) {
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote((string) $word, '/') . '(?![\p{L}\p{N}])/u';
            if (!preg_match($pattern, $lower)) {
                continue;
            }
            foreach ($alternatives as $alternative) {
                $variants[] = (string) preg_replace($pattern, $alternative, $lower);
            }
        }

        return array_values(array_unique($variants));
    }

    /**
     * @param  array<string, array<string, mixed>>  $pins
     * @return array<string, mixed>|null
     */
    private static function _pin(string $query, array $pins): ?array
    {
        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $query)));

        foreach ($pins as $pin) {
            if (($pin['rule']['query'] ?? null) === $normalized) {
                return $pin;
            }
        }

        return null;
    }

    private static function _exact(IndexDefinition $index, string $field): string
    {
        foreach ($index->schema('')['fields'] as $f) {
            if ($f['name'] === $field && in_array($f['type'], ['string', 'string[]'], true)) {
                return "$field.keyword";
            }
        }

        return $field;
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
