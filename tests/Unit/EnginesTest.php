<?php

use reusser\search\engines\Engines;
use reusser\search\engines\opensearch\OpenSearchEngine;
use reusser\search\engines\meilisearch\MeilisearchEngine;
use reusser\search\engines\typesense\TypesenseEngine;
use reusser\search\models\Settings;
use reusser\search\tests\Support\InMemoryEngine;

it('defaults to Typesense', function () {
    expect((new Settings)->engineHandle())->toBe('typesense');
});

it('reads the engine from settings', function () {
    expect((new Settings(['engine' => 'Meilisearch']))->engineHandle())->toBe('meilisearch');
});

it('builds the built-in engines', function () {
    expect(Engines::make('typesense', new Settings(['apiKey' => 'x']), Engines::defaults()))->toBeInstanceOf(TypesenseEngine::class)
        ->and(Engines::make('meilisearch', new Settings(['meilisearchUrl' => 'http://localhost:7700']), Engines::defaults()))->toBeInstanceOf(MeilisearchEngine::class)
        ->and(Engines::make('opensearch', new Settings, Engines::defaults())->handle())->toBe('opensearch')
        ->and(Engines::make('elasticsearch', new Settings, Engines::defaults()))->toBeInstanceOf(OpenSearchEngine::class)
        ->and(Engines::make('elasticsearch', new Settings, Engines::defaults())->handle())->toBe('elasticsearch');
});

it('builds a registered engine', function () {
    $factories = Engines::defaults() + ['memory' => fn () => new InMemoryEngine];

    expect(Engines::make('memory', new Settings, $factories))->toBeInstanceOf(InMemoryEngine::class);
});

it('rejects an unknown engine', function () {
    Engines::make('nope', new Settings, Engines::defaults());
})->throws(InvalidArgumentException::class, 'Unknown search engine "nope"');

it('lists the env vars the current engine reads, without values', function () {
    putenv('CS_TEST_URL=http://secret:9200');
    $status = (new Settings(['engine' => 'opensearch', 'opensearchUrl' => '$CS_TEST_URL', 'opensearchApiKey' => '$CS_TEST_UNSET']))->envStatus();
    putenv('CS_TEST_URL');

    expect($status['opensearchUrl'])->toBe(['env' => 'CS_TEST_URL', 'set' => true])
        ->and($status['opensearchApiKey'])->toBe(['env' => 'CS_TEST_UNSET', 'set' => false])
        ->and($status)->not->toHaveKey('apiKey')
        ->and(json_encode($status))->not->toContain('secret');
});

it('lists Typesense env vars by default', function () {
    expect(array_keys((new Settings)->envStatus()))->toBe(['host', 'port', 'protocol', 'apiKey']);
});
