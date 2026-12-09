<?php

use craft\elements\Entry;
use reusser\typesense\engines\typesense\TypesenseEngine;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\services\Indexer;
use reusser\typesense\engines\SearchRequest;

/**
 * Typesense-only behavior; shared behavior is in EngineContractTest. Runs against a real Typesense node. Skipped unless TYPESENSE_TEST_API_KEY is set.
 *   TYPESENSE_TEST_API_KEY=xyz vendor/bin/pest --testsuite=Integration
 */
beforeEach(function () {
    $key = getenv('TYPESENSE_TEST_API_KEY');
    if (!$key) {
        $this->markTestSkipped('TYPESENSE_TEST_API_KEY not set');
    }

    $this->engine = TypesenseEngine::create([
        'host' => getenv('TYPESENSE_TEST_HOST') ?: 'localhost',
        'port' => getenv('TYPESENSE_TEST_PORT') ?: 8108,
        'protocol' => getenv('TYPESENSE_TEST_PROTOCOL') ?: 'http',
        'apiKey' => $key,
    ]);
    $this->prefix = 'pest_' . bin2hex(random_bytes(3)) . '_';
    $this->def = IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'year', 'type' => 'int32', 'facet' => true],
        ]],
    ]);
    $this->indexer = new Indexer($this->engine, $this->prefix, batchSize: 2);
});

afterEach(function () {
    if (isset($this->indexer)) {
        $this->indexer->flush($this->def);
        // Anything a failed test left behind
        foreach (array_keys($this->engine->documentCounts()) as $name) {
            if (str_starts_with((string) $name, $this->prefix)) {
                $this->engine->dropIndex((string) $name);
            }
        }
    }
});

it('reports rejected documents', function () {
    $this->indexer->rebuild($this->def, [['id' => '9-1', 'elementId' => 9, 'siteId' => 1, 'title' => 'ok', 'year' => 'not-int']]);
})->throws(RuntimeException::class);

it('adds rules to a collection built without synonym or curation sets', function () {
    $def = IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
        'synonyms' => [['jobs', 'careers']],
        'pins' => ['give' => [3]],
    ]);
    $this->def = $def;
    $alias = $this->indexer->collectionName($def);

    // As an older plugin version (or Typesense 29, before an upgrade) left it: plain collection, no sets
    $legacy = $alias . '_legacy';
    $client = (new ReflectionProperty($this->engine, 'client'))->getValue($this->engine);
    $client->collections->create($def->schema($legacy));
    $client->aliases->upsert($alias, ['collection_name' => $legacy]);
    $this->engine->import($legacy, [
        ['id' => '1-1', 'elementId' => 1, 'siteId' => 1, 'title' => 'Careers'],
        ['id' => '2-1', 'elementId' => 2, 'siteId' => 1, 'title' => 'Give online'],
        ['id' => '3-1', 'elementId' => 3, 'siteId' => 1, 'title' => 'Stewardship'],
    ]);

    $this->indexer->syncRules($def, $def->rules([1]));
    $this->indexer->syncRules($def, $def->rules([1])); // idempotent

    $ids = fn (string $q) => array_map(
        fn ($h) => $h['document']['elementId'],
        $this->engine->search($alias, new SearchRequest($def, $q, ['siteId' => 1]))['hits'],
    );

    expect($ids('jobs'))->toBe([1])
        ->and($ids('give')[0])->toBe(3)
        ->and((new ReflectionMethod($this->engine, '_rules'))->invoke($this->engine, $alias, 'synonyms'))->toHaveCount(1);
});
