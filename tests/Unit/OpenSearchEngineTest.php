<?php

use craft\elements\Entry;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use reusser\search\engines\opensearch\OpenSearchEngine;
use reusser\search\engines\SearchRequest;
use reusser\search\models\IndexDefinition;

function os(array $responses, array &$history): OpenSearchEngine
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return new OpenSearchEngine(new Client(['handler' => $stack, 'base_uri' => 'http://os/']));
}

function oJson(int $status, array $body = []): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}

function oCalls(array $history): array
{
    return array_map(fn ($h) => $h['request']->getMethod() . ' ' . $h['request']->getUri()->getPath(), $history);
}

function oDef(): IndexDefinition
{
    return IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);
}

it('creates an index with mappings', function () {
    $history = [];
    os([oJson(200)], $history)->createIndex('idx_v1', oDef());
    $body = json_decode((string) $history[0]['request']->getBody(), true);

    expect(oCalls($history))->toBe(['PUT /idx_v1'])
        ->and($body['mappings']['properties']['title']['type'])->toBe('text');
});

it('points the alias at the new index and drops the old one', function () {
    $history = [];
    os([oJson(200, ['idx_v1' => ['aliases' => ['idx' => []]]]), oJson(200), oJson(200)], $history)->swap('idx', 'idx_v2');

    expect(oCalls($history))->toBe(['GET /_alias/idx', 'POST /_aliases', 'DELETE /idx_v1'])
        ->and(json_decode((string) $history[1]['request']->getBody(), true))->toBe(['actions' => [
            ['remove' => ['index' => 'idx_v1', 'alias' => 'idx']],
            ['add' => ['index' => 'idx_v2', 'alias' => 'idx']],
        ]]);
});

it('drops a real index squatting on the alias name before the first swap', function () {
    $history = [];
    os([oJson(404), new Response(200), oJson(200), oJson(200)], $history)->swap('idx', 'idx_v1');

    expect(oCalls($history))->toBe(['GET /_alias/idx', 'HEAD /idx', 'DELETE /idx', 'POST /_aliases']);
});

it('bulk imports and reports rejected documents', function () {
    $history = [];
    $engine = os([oJson(200, ['errors' => true, 'items' => [
        ['index' => ['status' => 201]],
        ['index' => ['status' => 400, 'error' => ['reason' => 'failed to parse field [year]']]],
    ]])], $history);

    expect(fn () => $engine->import('idx', [['id' => '1-1'], ['id' => '2-1', 'year' => 'x']]))
        ->toThrow(RuntimeException::class, 'rejected 1 of 2 documents. First error: failed to parse field [year]');
    expect((string) $history[0]['request']->getBody())->toStartWith('{"index":{"_index":"idx","_id":"1-1"}}' . "\n");
});

it('reads stored rules then sends every search in one msearch', function () {
    $history = [];
    $engine = os([
        oJson(200, ['idx_v1' => ['mappings' => ['_meta' => ['siteSearchRules' => ['synonyms' => ['cfg-a' => ['synonyms' => ['jobs', 'careers']]]]]]]]),
        oJson(200, ['responses' => [['hits' => ['total' => ['value' => 1], 'hits' => [['_source' => ['elementId' => 5]]]]]]]),
    ], $history);

    $response = $engine->search('idx', new SearchRequest(oDef(), 'jobs'));
    $lines = explode("\n", trim((string) $history[1]['request']->getBody()));

    expect(oCalls($history))->toBe(['GET /idx/_mapping', 'POST /_msearch'])
        ->and(json_decode($lines[0], true))->toBe(['index' => 'idx'])
        ->and(json_decode($lines[1], true)['query']['bool']['should'])->toHaveCount(2)
        ->and($response['hits'][0]['document']['elementId'])->toBe(5);
});

it('stores rules in the mapping meta', function () {
    $history = [];
    os([oJson(200)], $history)->syncRules('idx', ['synonyms' => ['cfg-a' => ['synonyms' => ['a', 'b']]]]);

    expect(oCalls($history))->toBe(['PUT /idx/_mapping'])
        ->and(json_decode((string) $history[0]['request']->getBody(), true)['_meta']['siteSearchRules']['synonyms'])->toHaveKey('cfg-a');
});

it('counts documents per index', function () {
    $history = [];
    $engine = os([oJson(200, [['index' => 'a', 'docs.count' => '3'], ['index' => 'b', 'docs.count' => null]])], $history);

    expect($engine->documentCounts())->toBe(['a' => 3, 'b' => 0]);
});

it('verifies TLS against a custom CA when one is given', function () {
    expect(OpenSearchEngine::clientOptions(['url' => 'https://es:9200', 'caCert' => '/certs/http_ca.crt'])['verify'])
        ->toBe('/certs/http_ca.crt');
});

it('keeps default TLS verification without a CA', function () {
    expect(OpenSearchEngine::clientOptions(['url' => 'https://es:9200', 'caCert' => '']))->not->toHaveKey('verify')
        ->and(OpenSearchEngine::clientOptions(['url' => 'https://es:9200']))->not->toHaveKey('verify');
});

it('names the engine it was built as in errors', function (string $handle, string $prefix) {
    $stack = HandlerStack::create(new MockHandler([oJson(400, ['error' => ['reason' => 'bad request']])]));
    $engine = new OpenSearchEngine(new Client(['handler' => $stack, 'base_uri' => 'http://os/']), $handle);

    expect(fn () => $engine->dropIndex('x'))->toThrow(RuntimeException::class, $prefix . ': bad request');
})->with([
    ['opensearch', 'OpenSearch'],
    ['elasticsearch', 'Elasticsearch'],
]);
