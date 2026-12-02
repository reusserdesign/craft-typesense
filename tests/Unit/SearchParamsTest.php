<?php

use craft\elements\Entry;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\support\SearchParams;

function searchDef(): IndexDefinition
{
    return IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string'], ['name' => 'summary', 'type' => 'string']]],
        'queryBy' => ['title', 'summary'],
    ]);
}

it('builds default params', function () {
    $params = SearchParams::build(searchDef(), 'hope', []);

    expect($params)->toMatchArray([
        'q' => 'hope',
        'query_by' => 'title,summary',
        'page' => 1,
        'per_page' => 20,
        'include_fields' => 'elementId',
        'highlight_fields' => 'title,summary',
    ])->and($params)->not->toHaveKey('filter_by')
        ->and($params)->not->toHaveKey('highlight_full_fields');
});

it('uses wildcard for blank query', function () {
    expect(SearchParams::build(searchDef(), '  ', [])['q'])->toBe('*');
});

it('maps options', function () {
    $params = SearchParams::build(searchDef(), 'x', [
        'filters' => ['section' => 'news'],
        'facets' => ['year', 'categories'],
        'page' => 3,
        'perPage' => 12,
        'sort' => 'postDate:desc',
        'siteId' => 1,
    ]);

    expect($params)->toMatchArray([
        'filter_by' => 'section:=`news` && siteId:=1',
        'facet_by' => 'year,categories',
        'max_facet_values' => 100,
        'page' => 3,
        'per_page' => 12,
        'sort_by' => 'postDate:desc',
    ]);
});

it('clamps paging', function () {
    $params = SearchParams::build(searchDef(), 'x', ['page' => -2, 'perPage' => 9999]);

    expect($params['page'])->toBe(1)->and($params['per_page'])->toBe(SearchParams::MAX_RESULTS);
});

it('passes raw typesense params through last', function () {
    $params = SearchParams::build(searchDef(), 'x', ['params' => ['num_typos' => 1, 'query_by' => 'title']]);

    expect($params['num_typos'])->toBe(1)->and($params['query_by'])->toBe('title');
});

it('applies index default search params, overridable per call', function () {
    $def = IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
        'searchParams' => ['typo_tokens_threshold' => 100, 'num_typos' => 2],
    ]);

    $params = SearchParams::build($def, 'x', ['params' => ['num_typos' => 1]]);

    expect($params['typo_tokens_threshold'])->toBe(100)->and($params['num_typos'])->toBe(1);
});

it('accepts searchParams as a callable of the query', function () {
    $def = IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
        'searchParams' => fn (string $query) => ['sort_by' => $query === 'a' ? 'x:desc' : 'y:desc'],
    ]);

    expect(SearchParams::build($def, 'a', [])['sort_by'])->toBe('x:desc')
        ->and(SearchParams::build($def, 'b', [])['sort_by'])->toBe('y:desc');
});

it('applies ranking defaults, lets index params and the sort option override them', function () {
    $def = IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string'], ['name' => 'summary', 'type' => 'string']]],
        'ranking' => ['recency' => 'postDate'],
        'searchParams' => ['typo_tokens_threshold' => 5],
    ]);

    $params = SearchParams::build($def, 'hope', []);
    expect($params)->toMatchArray([
        'text_match_type' => 'sum_score',
        'query_by_weights' => '2,1',
        'typo_tokens_threshold' => 5,
        'sort_by' => '_text_match:desc,postDate:desc',
    ]);

    expect(SearchParams::build($def, 'hope', ['sort' => 'title:asc'])['sort_by'])->toBe('title:asc');
});

it('always filters pinned hits', function () {
    $def = IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
        'pins' => ['give' => [1]],
    ]);

    expect(SearchParams::build($def, 'give', [])['filter_curated_hits'])->toBeTrue()
        // Pins can also come from the CP, which the definition doesn't know about
        ->and(SearchParams::build(searchDef(), 'give', [])['filter_curated_hits'])->toBeTrue();
});

function semanticDef(array $semantic = []): IndexDefinition
{
    return IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string'], ['name' => 'summary', 'type' => 'string']]],
        'queryBy' => ['title', 'summary'],
        'semantic' => $semantic + ['fields' => ['title', 'summary']],
    ]);
}

it('adds the embedding to natural-language queries only', function () {
    $long = SearchParams::build(semanticDef(), 'how do I start a small group', []);
    $short = SearchParams::build(semanticDef(), 'small group', []);

    expect($long['query_by'])->toBe('title,summary,embedding')
        ->and($long['query_by_weights'])->toBe('2,1,1')
        ->and($long['vector_query'])->toBe('embedding:([], alpha: 0.3)')
        ->and($long['highlight_fields'])->toBe('title,summary')
        ->and($short['query_by'])->toBe('title,summary')
        ->and($short)->not->toHaveKey('vector_query')
        ->and(SearchParams::build(semanticDef(), '', []))->not->toHaveKey('vector_query');
});

it('takes alpha and the word threshold from config', function () {
    $params = SearchParams::build(semanticDef(['alpha' => 0.5, 'minWords' => 1]), 'grief', []);

    expect($params['vector_query'])->toBe('embedding:([], alpha: 0.5)');
});
