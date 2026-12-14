<?php

use craft\elements\Entry;
use reusser\search\engines\EngineInterface;
use reusser\search\engines\meilisearch\MeilisearchEngine;
use reusser\search\engines\opensearch\OpenSearchEngine;
use reusser\search\engines\SearchRequest;
use reusser\search\engines\typesense\TypesenseEngine;
use reusser\search\models\IndexDefinition;
use reusser\search\services\Indexer;

/**
 * The same behavior from every engine. Each runs only when its server is configured:
 *   TYPESENSE_TEST_API_KEY=xyz MEILISEARCH_TEST_URL=http://localhost:7700 MEILISEARCH_TEST_KEY=… OPENSEARCH_TEST_URL=http://localhost:9200 [OPENSEARCH_TEST_CA_CERT=/path/http_ca.crt] vendor/bin/pest --testsuite=Integration
 */
function contractEngine(string $handle): EngineInterface
{
    if ($handle === 'typesense') {
        $key = getenv('TYPESENSE_TEST_API_KEY');
        if (!$key) {
            test()->markTestSkipped('TYPESENSE_TEST_API_KEY not set');
        }

        return TypesenseEngine::create([
            'host' => getenv('TYPESENSE_TEST_HOST') ?: 'localhost',
            'port' => getenv('TYPESENSE_TEST_PORT') ?: 8108,
            'protocol' => getenv('TYPESENSE_TEST_PROTOCOL') ?: 'http',
            'apiKey' => $key,
        ]);
    }

    if ($handle === 'opensearch') {
        $url = getenv('OPENSEARCH_TEST_URL');
        if (!$url) {
            test()->markTestSkipped('OPENSEARCH_TEST_URL not set');
        }

        return OpenSearchEngine::create(['url' => $url, 'username' => (string) getenv('OPENSEARCH_TEST_USERNAME'), 'password' => (string) getenv('OPENSEARCH_TEST_PASSWORD'), 'caCert' => (string) getenv('OPENSEARCH_TEST_CA_CERT')]);
    }

    $url = getenv('MEILISEARCH_TEST_URL');
    if (!$url) {
        test()->markTestSkipped('MEILISEARCH_TEST_URL not set');
    }

    return MeilisearchEngine::create(['url' => $url, 'apiKey' => (string) getenv('MEILISEARCH_TEST_KEY')]);
}

function contractDef(array $extra = []): IndexDefinition
{
    return IndexDefinition::fromConfig('content', $extra + [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'queryBy' => ['title'],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'year', 'type' => 'int32', 'facet' => true],
        ]],
    ]);
}

function contractIds(array $response): array
{
    return array_map(fn ($h) => $h['document']['elementId'], $response['hits']);
}

beforeEach(function () {
    $this->prefix = 'pest_' . bin2hex(random_bytes(3)) . '_';
});

afterEach(function () {
    if (isset($this->engine)) {
        foreach (array_keys($this->engine->documentCounts()) as $name) {
            if (str_starts_with((string) $name, $this->prefix)) {
                $this->engine->flush((string) $name);
            }
        }
    }
});

dataset('engines', ['typesense', 'meilisearch', 'opensearch']);

it('rebuilds, searches, syncs and deletes', function (string $handle) {
    $this->engine = contractEngine($handle);
    $def = contractDef();
    $indexer = new Indexer($this->engine, $this->prefix, batchSize: 2);
    $docs = [
        ['id' => '1-1', 'elementId' => 1, 'siteId' => 1, 'title' => 'Prayer guide', 'year' => 2024],
        ['id' => '2-1', 'elementId' => 2, 'siteId' => 1, 'title' => 'Youth ministry', 'year' => 2023],
        ['id' => '3-1', 'elementId' => 3, 'siteId' => 1, 'title' => 'Prayer walk', 'year' => 2023],
    ];

    expect($indexer->rebuild($def, $docs))->toBe(3);

    $alias = $indexer->collectionName($def);
    $res = $this->engine->search($alias, new SearchRequest($def, 'prayer', ['facets' => ['year'], 'filters' => ['year' => 2023]]));
    expect($res['found'])->toBe(1)
        ->and(contractIds($res))->toBe([3])
        ->and($res['hits'][0]['highlight']['title']['snippet'])->toContain('<mark>');

    $indexer->sync($def, '2-1', ['id' => '2-1', 'elementId' => 2, 'siteId' => 1, 'title' => 'Prayer for youth', 'year' => 2023]);
    $indexer->sync($def, '1-1', null);

    expect(contractIds($this->engine->search($alias, new SearchRequest($def, 'prayer'))))->toEqualCanonicalizing([2, 3]);

    // A second rebuild replaces the contents, and only the alias is left
    $indexer->rebuild($def, $docs);
    expect(contractIds($this->engine->search($alias, new SearchRequest($def, 'prayer'))))->toEqualCanonicalizing([1, 3])
        ->and(array_filter(array_keys($this->engine->documentCounts()), fn ($n) => str_starts_with((string) $n, $this->prefix)))->toHaveCount(1);
})->with('engines');

it('counts each facet without its own filter', function (string $handle) {
    $this->engine = contractEngine($handle);
    $def = contractDef();
    $indexer = new Indexer($this->engine, $this->prefix);
    $indexer->rebuild($def, [
        ['id' => '1-1', 'elementId' => 1, 'siteId' => 1, 'title' => 'Easter prayer', 'year' => 2024],
        ['id' => '2-1', 'elementId' => 2, 'siteId' => 1, 'title' => 'Easter walk', 'year' => 2023],
        ['id' => '3-1', 'elementId' => 3, 'siteId' => 1, 'title' => 'Easter hymn', 'year' => 2023],
    ]);

    $res = $this->engine->search($indexer->collectionName($def), new SearchRequest($def, 'easter', ['facets' => ['year'], 'filters' => ['year' => 2024]], faceted: true));

    expect($res['found'])->toBe(1)
        ->and(array_column($res['facet_counts'][0]['counts'], 'count', 'value'))->toEqual(['2023' => 2, '2024' => 1]);
})->with('engines');

it('scopes to a site and applies synonyms', function (string $handle) {
    $this->engine = contractEngine($handle);
    $def = contractDef(['synonyms' => [['jobs', 'careers']]]);
    $indexer = new Indexer($this->engine, $this->prefix);
    $docs = [];
    foreach ([1, 2] as $site) {
        $docs[] = ['id' => "1-$site", 'elementId' => 1, 'siteId' => $site, 'title' => 'Careers', 'year' => 2024];
        $docs[] = ['id' => "2-$site", 'elementId' => 2, 'siteId' => $site, 'title' => 'Give online', 'year' => 2024];
    }
    $indexer->rebuild($def, $docs, rules: $def->rules([1, 2]));
    $alias = $indexer->collectionName($def);

    $res = $this->engine->search($alias, new SearchRequest($def, 'jobs', ['siteId' => 2]));

    expect(contractIds($res))->toBe([1])
        ->and($res['found'])->toBe(1);
})->with('engines');

it('pins and hides results for an exact query, per site', function (string $handle) {
    $this->engine = contractEngine($handle);
    if (!$this->engine->capabilities()->pins) {
        $this->markTestSkipped("$handle has no pins");
    }
    $def = contractDef(['pins' => ['give' => ['pin' => [3], 'hide' => [2]]]]);
    $indexer = new Indexer($this->engine, $this->prefix);
    $docs = [];
    foreach ([1, 2] as $site) {
        $docs[] = ['id' => "1-$site", 'elementId' => 1, 'siteId' => $site, 'title' => 'Give today', 'year' => 2024];
        $docs[] = ['id' => "2-$site", 'elementId' => 2, 'siteId' => $site, 'title' => 'Give online', 'year' => 2024];
        $docs[] = ['id' => "3-$site", 'elementId' => 3, 'siteId' => $site, 'title' => 'Stewardship', 'year' => 2024];
    }
    $indexer->rebuild($def, $docs, rules: $def->rules([1, 2]));
    $res = $this->engine->search($indexer->collectionName($def), new SearchRequest($def, 'Give', ['siteId' => 2]));

    expect(contractIds($res))->toBe([3, 1])
        ->and($res['found'])->toBe(2);
})->with('engines');

it('returns big pages whole', function (string $handle) {
    $this->engine = contractEngine($handle);
    $def = contractDef();
    $indexer = new Indexer($this->engine, $this->prefix);
    $docs = [];
    for ($i = 1; $i <= 600; $i++) {
        $docs[] = ['id' => "$i-1", 'elementId' => $i, 'siteId' => 1, 'title' => "Prayer $i", 'year' => 2024];
    }
    $indexer->rebuild($def, $docs);

    $res = $this->engine->search($indexer->collectionName($def), new SearchRequest($def, 'prayer', ['perPage' => 600, 'facets' => ['year']]));
    $ids = contractIds($res);

    expect($ids)->toHaveCount(600)
        ->and(array_unique($ids))->toHaveCount(600)
        ->and($res['found'])->toBe(600)
        ->and($res['facet_counts'][0]['counts'][0]['count'])->toBe(600)
        ->and($indexer->documentIds($def))->toHaveCount(600);
})->with('engines');

it('reports a bad filter as an error, not an exception', function (string $handle) {
    $this->engine = contractEngine($handle);
    $def = contractDef();
    $indexer = new Indexer($this->engine, $this->prefix);
    $indexer->rebuild($def, [['id' => '1-1', 'elementId' => 1, 'siteId' => 1, 'title' => 'x', 'year' => 2024]]);

    $res = rescue(fn () => $this->engine->search($indexer->collectionName($def), new SearchRequest($def, 'x', ['filters' => ['nope' => 1]])));

    expect($res['error'] ?? null)->not->toBeNull();
})->with('engines');

function rescue(Closure $fn): array
{
    try {
        return $fn();
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
}
