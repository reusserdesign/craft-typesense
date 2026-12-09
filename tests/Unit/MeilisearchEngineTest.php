<?php

use craft\elements\Entry;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use reusser\typesense\engines\meilisearch\MeilisearchEngine;
use reusser\typesense\engines\SearchRequest;
use reusser\typesense\models\IndexDefinition;

/**
 * @param  Response[]  $responses
 */
function meili(array $responses, array &$history): MeilisearchEngine
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return new MeilisearchEngine(new Client(['handler' => $stack, 'base_uri' => 'http://meili/']), pollMs: 0);
}

function json(int $status, array $body = []): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}

function task(int $uid = 1): Response
{
    return json(202, ['taskUid' => $uid]);
}

function done(string $status = 'succeeded', ?string $error = null): Response
{
    return json(200, ['status' => $status, 'error' => $error ? ['message' => $error] : null]);
}

function calls(array $history): array
{
    return array_map(fn ($h) => $h['request']->getMethod() . ' ' . $h['request']->getUri()->getPath(), $history);
}

function engineDef(): IndexDefinition
{
    return IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);
}

it('creates an index with id as primary key, then applies settings', function () {
    $history = [];
    meili([task(), done(), task(2), done()], $history)->createIndex('idx_v1', engineDef());

    expect(calls($history))->toBe(['POST /indexes', 'GET /tasks/1', 'PATCH /indexes/idx_v1/settings', 'GET /tasks/2'])
        ->and(json_decode((string) $history[0]['request']->getBody(), true))->toBe(['uid' => 'idx_v1', 'primaryKey' => 'id']);
});

it('throws when an import task fails', function () {
    $history = [];
    $engine = meili([task(), done('failed', 'bad document')], $history);

    expect(fn () => $engine->import('idx', [['id' => '1-1']]))->toThrow(RuntimeException::class, 'bad document');
});

it('swaps a fresh index into place and drops the old contents', function () {
    $history = [];
    // alias exists; swap; then delete the index that now holds the old documents
    meili([json(200, ['uid' => 'idx']), task(), done(), task(2), done()], $history)->swap('idx', 'idx_v2');

    expect(calls($history))->toBe(['GET /indexes/idx', 'POST /swap-indexes', 'GET /tasks/1', 'DELETE /indexes/idx_v2', 'GET /tasks/2'])
        ->and(json_decode((string) $history[1]['request']->getBody(), true))->toBe([['indexes' => ['idx', 'idx_v2']]]);
});

it('creates the alias index before the first swap', function () {
    $history = [];
    meili([json(404), task(), done(), task(2), done(), task(3), done()], $history)->swap('idx', 'idx_v1');

    expect(calls($history))->toBe(['GET /indexes/idx', 'POST /indexes', 'GET /tasks/1', 'POST /swap-indexes', 'GET /tasks/2', 'DELETE /indexes/idx_v1', 'GET /tasks/3']);
});

it('resolves an alias to itself once it exists', function () {
    $history = [];
    $engine = meili([json(200, ['uid' => 'idx']), json(404)], $history);

    expect($engine->resolve('idx'))->toBe('idx')
        ->and($engine->resolve('idx'))->toBeNull();
});

it('sends all searches in one multi-search', function () {
    $history = [];
    $engine = meili([json(200, ['results' => [
        ['totalHits' => 1, 'hits' => [['elementId' => 5]], 'facetDistribution' => []],
    ]])], $history);

    $response = $engine->search('idx', new SearchRequest(engineDef(), 'hi'));

    expect(calls($history))->toBe(['POST /multi-search'])
        ->and($response['found'])->toBe(1)
        ->and($response['hits'][0]['document']['elementId'])->toBe(5);
});

it('reports search errors in the response', function () {
    $history = [];
    $engine = meili([json(400, ['message' => 'Attribute `x` is not filterable', 'code' => 'invalid_search_filter'])], $history);

    expect($engine->search('idx', new SearchRequest(engineDef(), 'hi'))['error'])->toContain('not filterable');
});

it('pages through document ids', function () {
    $history = [];
    $engine = meili([
        json(200, ['results' => [['id' => '1-1'], ['id' => '2-1']], 'total' => 3]),
        json(200, ['results' => [['id' => '3-1']], 'total' => 3]),
    ], $history);
    $engine->pageSize = 2;

    expect($engine->documentIds('idx'))->toBe(['1-1', '2-1', '3-1']);
});

it('replaces synonyms and skips pins', function () {
    $history = [];
    meili([task(), done()], $history)->syncRules('idx', [
        'synonyms' => ['cfg-a' => ['synonyms' => ['jobs', 'careers']]],
        'overrides' => ['cfg-pin' => ['rule' => ['query' => 'x']]],
    ]);

    expect(calls($history))->toBe(['PUT /indexes/idx/settings/synonyms', 'GET /tasks/1'])
        ->and(json_decode((string) $history[0]['request']->getBody(), true))->toBe(['jobs' => ['careers'], 'careers' => ['jobs']]);
});

it('counts documents per index', function () {
    $history = [];
    $engine = meili([json(200, ['indexes' => ['a' => ['numberOfDocuments' => 3], 'b' => ['numberOfDocuments' => 0]]])], $history);

    expect($engine->documentCounts())->toBe(['a' => 3, 'b' => 0]);
});
