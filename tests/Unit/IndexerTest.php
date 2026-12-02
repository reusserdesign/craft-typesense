<?php

use reusser\typesense\tests\Support\InMemoryEngine;

use craft\elements\Entry;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\services\Indexer;

function contentDef(): IndexDefinition
{
    return IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);
}

function docs(int $count): Generator
{
    for ($i = 1; $i <= $count; $i++) {
        yield ['id' => "$i-1", 'title' => "Doc $i", 'elementId' => $i, 'siteId' => 1];
    }
}

it('prefixes collection names', function () {
    $indexer = new Indexer(fakeEngine(), 'local_');

    expect($indexer->collectionName(contentDef()))->toBe('local_content');
});

it('imports in batches', function () {
    $engine = fakeEngine();
    $indexer = new Indexer($engine, 'local_', batchSize: 2);
    $engine->createCollection(['name' => 'local_content']);

    $count = $indexer->import(contentDef(), docs(5));

    expect($count)->toBe(5)
        ->and(array_column($engine->importCalls, 'count'))->toBe([2, 2, 1])
        ->and($engine->collections['local_content'])->toHaveCount(5);
});

it('rebuilds into a fresh collection and swaps the alias', function () {
    $engine = fakeEngine();
    $indexer = new Indexer($engine, 'local_', batchSize: 100, suffix: fn () => 'v2');
    $engine->createCollection(['name' => 'local_content_v1']);
    $engine->upsertAlias('local_content', 'local_content_v1');

    $count = $indexer->rebuild(contentDef(), docs(3));

    expect($count)->toBe(3)
        ->and($engine->getAlias('local_content'))->toBe('local_content_v2')
        ->and($engine->collections)->not->toHaveKey('local_content_v1')
        ->and($engine->collections['local_content_v2'])->toHaveCount(3);
});

it('first rebuild creates alias when none exists', function () {
    $engine = fakeEngine();
    $indexer = new Indexer($engine, 'local_', suffix: fn () => 'v1');

    $indexer->rebuild(contentDef(), docs(1));

    expect($engine->getAlias('local_content'))->toBe('local_content_v1');
});

it('drops a non-aliased collection squatting on the alias name', function () {
    $engine = fakeEngine();
    $engine->createCollection(['name' => 'local_content']);
    $indexer = new Indexer($engine, 'local_', suffix: fn () => 'v1');

    $indexer->rebuild(contentDef(), docs(1));

    expect($engine->getAlias('local_content'))->toBe('local_content_v1')
        ->and(array_keys($engine->collections))->toBe(['local_content_v1']);
});

it('upserts a document', function () {
    $engine = fakeEngine();
    $engine->createCollection(['name' => 'local_content']);
    $indexer = new Indexer($engine, 'local_');

    $indexer->sync(contentDef(), '4-1', ['id' => '4-1', 'title' => 'A']);

    expect($engine->collections['local_content']['4-1']['title'])->toBe('A');
});

it('deletes when document is null', function () {
    $engine = fakeEngine();
    $engine->createCollection(['name' => 'local_content']);
    $engine->upsert('local_content', ['id' => '4-1']);
    $indexer = new Indexer($engine, 'local_');

    $indexer->sync(contentDef(), '4-1', null);

    expect($engine->collections['local_content'])->toBeEmpty();
});

it('flush drops alias and collection', function () {
    $engine = fakeEngine();
    $indexer = new Indexer($engine, 'local_', suffix: fn () => 'v1');
    $indexer->rebuild(contentDef(), docs(2));

    $indexer->flush(contentDef());

    expect($engine->collectionExists('local_content'))->toBeFalse()
        ->and($engine->getAlias('local_content'))->toBeNull();
});

it('uses unique collection names for back-to-back rebuilds', function () {
    $engine = fakeEngine();
    $indexer = new Indexer($engine, 'local_');

    $indexer->rebuild(contentDef(), docs(1));
    $first = $engine->getAlias('local_content');
    $indexer->rebuild(contentDef(), docs(1));

    expect($engine->getAlias('local_content'))->not->toBe($first);
});

it('drops the new collection and keeps the old one live when the import fails', function () {
    $engine = fakeEngine();
    $indexer = new Indexer($engine, 'local_');
    $indexer->rebuild(contentDef(), docs(2));
    $live = $engine->getAlias('local_content');

    $failing = (function () {
        yield ['id' => '1-1', 'title' => 'Doc 1', 'elementId' => 1, 'siteId' => 1];
        throw new RuntimeException('transformer blew up');
    })();

    expect(fn () => $indexer->rebuild(contentDef(), $failing))->toThrow(RuntimeException::class, 'transformer blew up')
        ->and($engine->getAlias('local_content'))->toBe($live)
        ->and(array_keys($engine->collections))->toBe([$live])
        ->and($engine->collections[$live])->toHaveCount(2);
});

it('cleans up when creating the collection fails partway', function () {
    // A timeout while Typesense loads an embedding model: the collection exists, but the call threw
    $engine = new class extends InMemoryEngine
    {
        public function createCollection(array $schema): void
        {
            parent::createCollection($schema);

            throw new RuntimeException('timed out');
        }
    };
    $engine->collections['local_content_old'] = [];
    $engine->upsertAlias('local_content', 'local_content_old');

    expect(fn () => (new Indexer($engine, 'local_'))->rebuild(contentDef(), docs(1)))->toThrow(RuntimeException::class, 'timed out')
        ->and(array_keys($engine->collections))->toBe(['local_content_old']);
});

it('runs afterSwap once the alias points at the new collection', function () {
    $engine = fakeEngine();
    $indexer = new Indexer($engine, 'local_');
    $indexer->rebuild(contentDef(), docs(1));

    $seen = null;
    $indexer->rebuild(contentDef(), docs(2), function () use ($engine, $indexer, &$seen) {
        $seen = $engine->getAlias('local_content');
        // An edit made mid-rebuild, re-synced after the swap, lands in the live collection
        $indexer->sync(contentDef(), '1-1', ['id' => '1-1', 'title' => 'Edited', 'elementId' => 1, 'siteId' => 1]);
    });

    $live = $engine->getAlias('local_content');
    expect($seen)->toBe($live)
        ->and($engine->collections[$live]['1-1']['title'])->toBe('Edited')
        ->and($engine->collections)->toHaveCount(1);
});

it('pushes rules into the new collection before the swap', function () {
    $engine = fakeEngine();
    $indexer = new Indexer($engine, 'local_', suffix: fn () => 'new');
    $rules = ['synonyms' => ['cfg-syn-a' => ['synonyms' => ['a', 'b']]], 'overrides' => ['cfg-pin-x' => ['rule' => []]]];

    $indexer->rebuild(contentDef(), docs(1), rules: $rules);

    expect($engine->rules['local_content_new'])->toBe($rules);
});

it('replaces config rules and leaves hand-made ones', function () {
    $engine = fakeEngine();
    $indexer = new Indexer($engine, 'local_');
    $indexer->rebuild(contentDef(), docs(1), rules: ['synonyms' => ['cfg-syn-old' => ['synonyms' => ['x', 'y']]], 'overrides' => []]);
    $engine->upsertRule('local_content', 'synonyms', 'manual', ['synonyms' => ['p', 'q']]);

    $indexer->syncRules(contentDef(), ['synonyms' => ['cfg-syn-new' => ['synonyms' => ['a', 'b']]], 'overrides' => []]);

    expect(array_keys($engine->rules[$engine->aliases['local_content']]['synonyms']))->toEqualCanonicalizing(['manual', 'cfg-syn-new']);
});

it('lists the ids in the live collection', function () {
    $engine = fakeEngine();
    $indexer = new Indexer($engine, 'local_', suffix: fn () => 'v1');
    $indexer->rebuild(contentDef(), [['id' => '1-1'], ['id' => '2-1']]);

    expect($indexer->documentIds(contentDef()))->toBe(['1-1', '2-1']);
});

it('lists no ids before the first build', function () {
    expect((new Indexer(fakeEngine(), 'local_'))->documentIds(contentDef()))->toBe([]);
});
