<?php

use reusser\typesense\engines\Engines;
use reusser\typesense\engines\meilisearch\MeilisearchEngine;
use reusser\typesense\engines\typesense\TypesenseEngine;
use reusser\typesense\models\Settings;
use reusser\typesense\tests\Support\InMemoryEngine;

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
