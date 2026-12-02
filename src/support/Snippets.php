<?php

namespace reusser\typesense\support;

/**
 * Building snippets from long body text for every one of 1,000 ranked hits took most of a search's time
 * (umc1125: 1.6 s of 2). With a `snippets` option, the big search only highlights the first query field and
 * one small extra search fetches full snippets for the page actually shown.
 */
final class Snippets
{
    /**
     * @param  array<string, mixed>  $params  from SearchParams::build()
     * @param  array{page?: int, perPage?: int}|null  $snippets
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}  [main search, snippet search]
     */
    public static function split(array $params, ?array $snippets): array
    {
        if ($snippets === null) {
            return [$params, null];
        }

        $page = array_diff_key($params, array_flip(['facet_by', 'max_facet_values', 'page', 'per_page']));
        $page = ['page' => max(1, (int) ($snippets['page'] ?? 1)), 'per_page' => max(1, min(250, (int) ($snippets['perPage'] ?? 20)))] + $page;

        $first = explode(',', (string) ($params['highlight_fields'] ?? $params['query_by'] ?? ''))[0];

        return [['highlight_fields' => $first] + $params, $page];
    }

    /**
     * @param  array<string, mixed>  $response  the main (merged) response
     * @param  array<string, mixed>  $snippetResponse
     * @return array<string, mixed>
     */
    public static function apply(array $response, array $snippetResponse): array
    {
        if (isset($snippetResponse['error']) || !isset($response['hits'])) {
            return $response;
        }

        $byId = [];
        foreach ($snippetResponse['hits'] ?? [] as $hit) {
            $byId[(int) ($hit['document']['elementId'] ?? 0)] = $hit['highlight'] ?? [];
        }

        foreach ($response['hits'] as $i => $hit) {
            $id = (int) ($hit['document']['elementId'] ?? 0);
            if (isset($byId[$id])) {
                $response['hits'][$i]['highlight'] = $byId[$id];
            }
        }

        return $response;
    }
}
