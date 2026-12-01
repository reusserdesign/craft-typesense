<?php

use craft\elements\Entry;
use reusser\typesense\engines\TypesenseEngine;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\services\Indexer;
use reusser\typesense\support\FacetedQuery;
use reusser\typesense\support\SearchParams;

/**
 * Runs against a real Typesense node. Skipped unless TYPESENSE_TEST_API_KEY is set.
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
        foreach (array_column($this->engine->listCollections(), 'name') as $name) {
            if (str_starts_with($name, $this->prefix)) {
                $this->engine->dropCollection($name);
            }
        }
    }
});

it('rebuilds, searches, syncs and deletes', function () {
    $docs = [
        ['id' => '1-1', 'elementId' => 1, 'siteId' => 1, 'title' => 'Prayer guide', 'year' => 2024],
        ['id' => '2-1', 'elementId' => 2, 'siteId' => 1, 'title' => 'Youth ministry', 'year' => 2023],
        ['id' => '3-1', 'elementId' => 3, 'siteId' => 1, 'title' => 'Prayer walk', 'year' => 2023],
    ];

    expect($this->indexer->rebuild($this->def, $docs))->toBe(3);

    $alias = $this->indexer->collectionName($this->def);
    $res = $this->engine->search($alias, SearchParams::build($this->def, 'prayer', ['facets' => ['year'], 'filters' => ['year' => 2023]]));
    expect($res['found'])->toBe(1)
        ->and($res['hits'][0]['document']['elementId'])->toBe(3);

    $this->indexer->sync($this->def, '2-1', ['id' => '2-1', 'elementId' => 2, 'siteId' => 1, 'title' => 'Prayer for youth', 'year' => 2023]);
    $this->indexer->sync($this->def, '1-1', null);

    $res = $this->engine->search($alias, SearchParams::build($this->def, 'prayer', []));
    expect(array_map(fn ($h) => $h['document']['elementId'], $res['hits']))->toEqualCanonicalizing([2, 3]);

    // second rebuild swaps alias and drops old collection
    $before = $this->engine->getAlias($alias);
    $this->indexer->rebuild($this->def, $docs);
    expect($this->engine->getAlias($alias))->not->toBe($before)
        ->and($this->engine->collectionExists($before))->toBeFalse();
});

it('reports rejected documents', function () {
    $this->indexer->rebuild($this->def, [['id' => '9-1', 'elementId' => 9, 'siteId' => 1, 'title' => 'ok', 'year' => 'not-int']]);
})->throws(RuntimeException::class);

it('counts each facet without its own filter in one multi-search', function () {
    $this->indexer->rebuild($this->def, [
        ['id' => '1-1', 'elementId' => 1, 'siteId' => 1, 'title' => 'Easter prayer', 'year' => 2024],
        ['id' => '2-1', 'elementId' => 2, 'siteId' => 1, 'title' => 'Easter walk', 'year' => 2023],
        ['id' => '3-1', 'elementId' => 3, 'siteId' => 1, 'title' => 'Easter hymn', 'year' => 2023],
    ]);

    $options = ['facets' => ['year'], 'filters' => ['year' => 2024]];
    $collection = $this->indexer->collectionName($this->def);
    $responses = $this->engine->multiSearch($collection, FacetedQuery::searches($this->def, 'easter', $options));
    $merged = FacetedQuery::merge($responses, $options);

    expect($merged['found'])->toBe(1)
        ->and(array_column($merged['facet_counts'][0]['counts'], 'count', 'value'))->toEqual(['2023' => 2, '2024' => 1]);
});
