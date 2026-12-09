<?php

use craft\elements\Entry;
use reusser\typesense\engines\SearchRequest;
use reusser\typesense\engines\typesense\TypesenseQuery;
use reusser\typesense\models\IndexDefinition;

function tsDef(): IndexDefinition
{
    return IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'body', 'type' => 'string'],
            ['name' => 'section', 'type' => 'string', 'facet' => true],
        ]],
    ]);
}

function tsHits(array $ids): array
{
    return ['found' => 600, 'hits' => array_map(fn ($id) => ['document' => ['elementId' => $id], 'highlight' => []], $ids)];
}

it('plans one search for a normal page', function () {
    $plan = TypesenseQuery::plan(new SearchRequest(tsDef(), 'hi', ['filters' => ['section' => 'news']]));

    expect($plan['searches'])->toHaveCount(1)
        ->and($plan['searches'][0]['q'])->toBe('hi')
        ->and($plan['searches'][0]['filter_by'])->toBe('section:=`news`');
});

it('chunks pages over 250 and stitches them back', function () {
    $plan = TypesenseQuery::plan(new SearchRequest(tsDef(), 'hi', ['perPage' => 600]));

    expect($plan['searches'])->toHaveCount(3);

    $response = TypesenseQuery::combine($plan, [tsHits([1, 2]), tsHits([3]), tsHits([4])]);

    expect(array_column(array_column($response['hits'], 'document'), 'elementId'))->toBe([1, 2, 3, 4]);
});

it('adds a count search per filtered facet when faceted', function () {
    $request = new SearchRequest(tsDef(), 'hi', ['facets' => ['section'], 'filters' => ['section' => 'news']], faceted: true);
    $plan = TypesenseQuery::plan($request);

    expect($plan['searches'])->toHaveCount(2)
        ->and($plan['searches'][1])->not->toHaveKey('filter_by');

    $response = TypesenseQuery::combine($plan, [
        ['found' => 1, 'hits' => [], 'facet_counts' => [['field_name' => 'section', 'counts' => [['value' => 'news', 'count' => 1]]]]],
        ['found' => 9, 'hits' => [], 'facet_counts' => [['field_name' => 'section', 'counts' => [['value' => 'news', 'count' => 1], ['value' => 'blog', 'count' => 8]]]]],
    ]);

    expect($response['facet_counts'][0]['counts'])->toHaveCount(2);
});

it('fetches page snippets in a trailing search', function () {
    $plan = TypesenseQuery::plan(new SearchRequest(tsDef(), 'hi', ['perPage' => 100, 'snippets' => ['perPage' => 10]]));

    expect($plan['searches'])->toHaveCount(2)
        ->and($plan['searches'][0]['highlight_fields'])->toBe('title');

    $response = TypesenseQuery::combine($plan, [
        tsHits([1, 2]),
        ['hits' => [['document' => ['elementId' => 2], 'highlight' => ['body' => ['snippet' => 'x']]]]],
    ]);

    expect($response['hits'][1]['highlight'])->toBe(['body' => ['snippet' => 'x']]);
});

it('only passes Typesense params through', function () {
    $plan = TypesenseQuery::plan(new SearchRequest(tsDef(), 'hi', ['params' => ['num_typos' => 0, 'meilisearch' => ['x' => 1]]]));

    expect($plan['searches'][0]['num_typos'])->toBe(0)
        ->and($plan['searches'][0])->not->toHaveKey('meilisearch');
});

it('returns the first error', function () {
    $plan = TypesenseQuery::plan(new SearchRequest(tsDef(), 'hi'));

    expect(TypesenseQuery::combine($plan, [['error' => 'bad']])['error'])->toBe('bad');
});
