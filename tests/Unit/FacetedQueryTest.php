<?php

use craft\elements\Entry;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\support\FacetedQuery;

function facetDef(): IndexDefinition
{
    return IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'section', 'type' => 'string', 'facet' => true],
            ['name' => 'language', 'type' => 'string', 'facet' => true],
        ]],
        'ranking' => false,
    ]);
}

function counts(string $field, array $counts): array
{
    return ['field_name' => $field, 'counts' => array_map(fn ($v, $c) => ['value' => $v, 'count' => $c], array_keys($counts), $counts)];
}

it('needs one search when no facet is filtered', function () {
    $searches = FacetedQuery::searches(facetDef(), 'easter', ['facets' => ['section', 'language']]);

    expect($searches)->toHaveCount(1)
        ->and($searches[0]['facet_by'])->toBe('section,language');
});

it('adds a count search per filtered facet that drops only its own filter', function () {
    $searches = FacetedQuery::searches(facetDef(), 'easter', [
        'facets' => ['section', 'language'],
        'filters' => ['section' => 'articles', 'language' => 'ko', 'siteId' => 1],
    ]);

    expect($searches)->toHaveCount(3)
        ->and($searches[0]['filter_by'])->toBe('section:=`articles` && language:=`ko` && siteId:=1')
        ->and($searches[1])->toMatchArray(['facet_by' => 'section', 'filter_by' => 'language:=`ko` && siteId:=1', 'per_page' => 1])
        ->and($searches[2])->toMatchArray(['facet_by' => 'language', 'filter_by' => 'section:=`articles` && siteId:=1', 'per_page' => 1]);
});

it('merges each facet count from its own search', function () {
    $options = ['facets' => ['section', 'language'], 'filters' => ['language' => 'ko']];
    $responses = [
        ['found' => 25, 'hits' => [], 'facet_counts' => [counts('section', ['articles' => 25]), counts('language', ['ko' => 25])]],
        ['found' => 624, 'hits' => [], 'facet_counts' => [counts('language', ['en' => 597, 'ko' => 25, 'es' => 2])]],
    ];

    $merged = FacetedQuery::merge($responses, $options);

    expect($merged['found'])->toBe(25)
        ->and(array_column($merged['facet_counts'], 'field_name'))->toBe(['section', 'language'])
        ->and($merged['facet_counts'][1]['counts'])->toHaveCount(3);
});

it('passes errors through', function () {
    $merged = FacetedQuery::merge([['error' => 'boom', 'code' => 500]], ['facets' => ['section']]);

    expect($merged['error'])->toBe('boom');
});

it('keeps the site scope on count searches when only one facet is filtered', function () {
    $searches = FacetedQuery::searches(facetDef(), 'easter', [
        'facets' => ['section'],
        'filters' => ['section' => 'articles'],
        'siteId' => 2,
    ]);

    expect($searches[1]['filter_by'])->toBe('siteId:=2');
});
