<?php

use craft\elements\Entry;
use reusser\typesense\engines\TypesenseEngine;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\services\Indexer;
use reusser\typesense\support\FacetedQuery;
use reusser\typesense\support\Paging;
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

it('applies synonyms and site-scoped pins', function () {
    $def = IndexDefinition::fromConfig('content', [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
        'synonyms' => [['jobs', 'careers']],
        'pins' => ['give' => ['pin' => [3], 'hide' => [2]]],
    ]);
    $docs = [];
    foreach ([1, 2] as $site) {
        $docs[] = ['id' => "1-$site", 'elementId' => 1, 'siteId' => $site, 'title' => 'Careers'];
        $docs[] = ['id' => "2-$site", 'elementId' => 2, 'siteId' => $site, 'title' => 'Give online'];
        $docs[] = ['id' => "3-$site", 'elementId' => 3, 'siteId' => $site, 'title' => 'Stewardship'];
    }
    $this->def = $def;
    $this->indexer->rebuild($def, $docs, rules: $def->rules([1, 2]));
    $alias = $this->indexer->collectionName($def);
    $ids = fn (string $q, int $site) => array_map(
        fn ($h) => $h['document']['elementId'],
        $this->engine->search($alias, SearchParams::build($def, $q, ['siteId' => $site]))['hits'],
    );

    // Site 2 has the same element ids, so a hit from the wrong site would still show up as 3; check found too
    expect($ids('jobs', 1))->toBe([1])
        ->and($ids('give', 1))->toBe([3])
        ->and($ids('Give', 2))->toBe([3])
        ->and($this->engine->search($alias, SearchParams::build($def, 'give', ['siteId' => 2]))['found'])->toBe(1);
});

it('pages past 250 hits with chunked multi-search', function () {
    $docs = [];
    for ($i = 1; $i <= 600; $i++) {
        $docs[] = ['id' => "$i-1", 'elementId' => $i, 'siteId' => 1, 'title' => "Prayer $i", 'year' => 2024];
    }
    $this->indexer = new Indexer($this->engine, $this->prefix);
    $this->indexer->rebuild($this->def, $docs);

    $params = SearchParams::build($this->def, 'prayer', ['perPage' => 600, 'facets' => ['year']]);
    $chunks = Paging::split($params);
    $res = Paging::merge($this->engine->multiSearch($this->indexer->collectionName($this->def), $chunks));
    $ids = array_map(fn ($h) => $h['document']['elementId'], $res['hits']);

    expect($chunks)->toHaveCount(3)
        ->and($ids)->toHaveCount(600)
        ->and(array_unique($ids))->toHaveCount(600)
        ->and($res['hits'][0])->toHaveKey('highlight')
        ->and($res['hits'][0]['document'])->toBe(['elementId' => $ids[0]])
        ->and($res['facet_counts'][0]['counts'][0]['count'])->toBe(600);
});

it('exports every document id', function () {
    $this->indexer->rebuild($this->def, [
        ['id' => '1-1', 'elementId' => 1, 'siteId' => 1, 'title' => 'One', 'year' => 2024],
        ['id' => '2-1', 'elementId' => 2, 'siteId' => 1, 'title' => 'Two', 'year' => 2025],
        ['id' => '3-1', 'elementId' => 3, 'siteId' => 1, 'title' => 'Three', 'year' => 2025],
    ]);

    $ids = $this->indexer->documentIds($this->def);
    sort($ids);

    expect($ids)->toBe(['1-1', '2-1', '3-1']);
});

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
    (new ReflectionProperty($this->engine, 'client'))->getValue($this->engine)->collections->create($def->schema($legacy));
    $this->engine->upsertAlias($alias, $legacy);
    $this->engine->import($legacy, [
        ['id' => '1-1', 'elementId' => 1, 'siteId' => 1, 'title' => 'Careers'],
        ['id' => '2-1', 'elementId' => 2, 'siteId' => 1, 'title' => 'Give online'],
        ['id' => '3-1', 'elementId' => 3, 'siteId' => 1, 'title' => 'Stewardship'],
    ]);

    $this->indexer->syncRules($def, $def->rules([1]));
    $this->indexer->syncRules($def, $def->rules([1])); // idempotent

    $ids = fn (string $q) => array_map(
        fn ($h) => $h['document']['elementId'],
        $this->engine->search($alias, SearchParams::build($def, $q, ['siteId' => 1]))['hits'],
    );

    expect($ids('jobs'))->toBe([1])
        ->and($ids('give')[0])->toBe(3)
        ->and($this->engine->rules($alias, 'synonyms'))->toHaveCount(1);
});
