<?php

use reusser\search\engines\Engines;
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
        ->and(Engines::make('meilisearch', new Settings(['meilisearchUrl' => 'http://localhost:7700']), Engines::defaults()))->toBeInstanceOf(MeilisearchEngine::class);
});

it('builds a registered engine', function () {
    $factories = Engines::defaults() + ['memory' => fn () => new InMemoryEngine];

    expect(Engines::make('memory', new Settings, $factories))->toBeInstanceOf(InMemoryEngine::class);
});

it('rejects an unknown engine', function () {
    Engines::make('nope', new Settings, Engines::defaults());
})->throws(InvalidArgumentException::class, 'Unknown search engine "nope"');
