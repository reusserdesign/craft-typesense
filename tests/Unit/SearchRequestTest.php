<?php

use craft\elements\Entry;
use reusser\typesense\engines\SearchRequest;
use reusser\typesense\models\IndexDefinition;

function requestDef(): IndexDefinition
{
    return IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);
}

it('normalizes the query and paging', function () {
    $request = new SearchRequest(requestDef(), '  hello  ', ['page' => 0, 'perPage' => 5000]);

    expect($request->query)->toBe('hello')
        ->and($request->page)->toBe(1)
        ->and($request->perPage)->toBe(SearchRequest::MAX_RESULTS)
        ->and($request->faceted)->toBeFalse();
});

it('defaults to 20 per page', function () {
    expect((new SearchRequest(requestDef(), null))->perPage)->toBe(20);
});

it('treats flat params as Typesense params', function () {
    $request = new SearchRequest(requestDef(), 'q', ['params' => ['num_typos' => 0]]);

    expect($request->params('typesense'))->toBe(['num_typos' => 0])
        ->and($request->params('meilisearch'))->toBe([]);
});

it('picks params keyed by engine', function () {
    $request = new SearchRequest(requestDef(), 'q', ['params' => [
        'num_typos' => 0,
        'meilisearch' => ['matchingStrategy' => 'all'],
    ]]);

    expect($request->params('typesense'))->toBe(['num_typos' => 0])
        ->and($request->params('meilisearch'))->toBe(['matchingStrategy' => 'all']);
});

it('drops other engines params from the options an engine sees', function () {
    $request = new SearchRequest(requestDef(), 'q', ['params' => ['num_typos' => 0, 'meilisearch' => ['x' => 1]]]);

    expect($request->optionsFor('typesense')['params'])->toBe(['num_typos' => 0])
        ->and($request->optionsFor('meilisearch')['params'])->toBe(['x' => 1]);
});
