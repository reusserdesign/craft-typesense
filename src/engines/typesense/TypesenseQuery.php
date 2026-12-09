<?php

namespace reusser\typesense\engines\typesense;

use reusser\typesense\engines\EngineInterface;
use reusser\typesense\engines\SearchRequest;
use reusser\typesense\support\FacetedQuery;
use reusser\typesense\support\Paging;
use reusser\typesense\support\SearchParams;
use reusser\typesense\support\Snippets;

/**
 * Turns a SearchRequest into the Typesense searches it takes (page chunks, facet counts, a snippet search),
 * then folds their responses back into one.
 */
final class TypesenseQuery
{
    /**
     * @return array{searches: array<int, array<string, mixed>>, chunks: int, facets: int, snippets: bool, options: array<string, mixed>, faceted: bool}
     */
    public static function plan(SearchRequest $request): array
    {
        $options = $request->optionsFor(EngineInterface::TYPESENSE);

        if ($request->faceted) {
            $searches = FacetedQuery::searches($request->index, $request->query, $options);
            $main = $searches[0];
            $facetSearches = array_slice($searches, 1);
        } else {
            $main = SearchParams::build($request->index, $request->query, $options);
            $facetSearches = [];
        }

        [$main, $snippetSearch] = Snippets::split($main, $options['snippets'] ?? null);
        $chunks = Paging::split($main);

        return [
            'searches' => array_merge($chunks, $facetSearches, $snippetSearch ? [$snippetSearch] : []),
            'chunks' => count($chunks),
            'facets' => count($facetSearches),
            'snippets' => $snippetSearch !== null,
            'options' => $options,
            'faceted' => $request->faceted,
        ];
    }

    /**
     * @param  array{searches: array<int, array<string, mixed>>, chunks: int, facets: int, snippets: bool, options: array<string, mixed>, faceted: bool}  $plan
     * @param  array<int, array<string, mixed>>  $responses  in the order of $plan['searches']
     * @return array<string, mixed>
     */
    public static function combine(array $plan, array $responses): array
    {
        $main = Paging::merge(array_slice($responses, 0, $plan['chunks']));

        if ($plan['snippets']) {
            $main = Snippets::apply($main, $responses[$plan['chunks'] + $plan['facets']] ?? []);
        }

        if ($plan['faceted']) {
            $main = FacetedQuery::merge(
                array_merge([$main], array_slice($responses, $plan['chunks'], $plan['facets'])),
                $plan['options'],
            );
        }

        return $main;
    }
}
