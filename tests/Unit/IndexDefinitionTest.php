<?php

use craft\elements\Entry;
use reusser\typesense\models\IndexDefinition;

function validConfig(array $overrides = []): array
{
    return array_merge([
        'elementType' => Entry::class,
        'criteria' => fn ($query) => $query->section('blogPostings'),
        'transformer' => fn ($element) => ['title' => 'x'],
        'schema' => [
            'fields' => [
                ['name' => 'title', 'type' => 'string'],
                ['name' => 'section', 'type' => 'string', 'facet' => true],
            ],
            'default_sorting_field' => 'postDate',
        ],
        'queryBy' => ['title', 'summary'],
    ], $overrides);
}

it('builds from config', function () {
    $def = IndexDefinition::fromConfig('content', validConfig());

    expect($def->handle)->toBe('content')
        ->and($def->elementType)->toBe(Entry::class)
        ->and($def->queryBy)->toBe(['title', 'summary'])
        ->and($def->sites)->toBe('*');
});

it('rejects missing keys', function (string $key) {
    $config = validConfig();
    unset($config[$key]);
    IndexDefinition::fromConfig('content', $config);
})->with(['elementType', 'criteria', 'transformer', 'schema'])->throws(InvalidArgumentException::class);

it('rejects invalid handles', function () {
    IndexDefinition::fromConfig('Bad Handle!', validConfig());
})->throws(InvalidArgumentException::class);

it('defaults queryBy to string fields', function () {
    $config = validConfig();
    unset($config['queryBy']);
    $def = IndexDefinition::fromConfig('content', $config);

    expect($def->queryBy)->toBe(['title', 'section']);
});

it('produces a schema with the collection name and system fields', function () {
    $schema = IndexDefinition::fromConfig('content', validConfig())->schema('local_content_1');

    $names = array_column($schema['fields'], 'name');

    expect($schema['name'])->toBe('local_content_1')
        ->and($schema['default_sorting_field'])->toBe('postDate')
        ->and($names)->toContain('title', 'section', 'elementId', 'siteId');
});

it('does not duplicate system fields declared by the site', function () {
    $config = validConfig();
    $config['schema']['fields'][] = ['name' => 'siteId', 'type' => 'int32', 'facet' => true];
    $schema = IndexDefinition::fromConfig('content', $config)->schema('c');

    expect(array_count_values(array_column($schema['fields'], 'name'))['siteId'])->toBe(1);
});

it('checks site eligibility', function () {
    $all = IndexDefinition::fromConfig('content', validConfig());
    $some = IndexDefinition::fromConfig('content', validConfig(['sites' => [1, 3]]));

    expect($all->includesSite(7))->toBeTrue()
        ->and($some->includesSite(3))->toBeTrue()
        ->and($some->includesSite(2))->toBeFalse();
});

it('has no dependents by default', function () {
    $def = IndexDefinition::fromConfig('content', validConfig());

    expect($def->dependents(new stdClass))->toBe([]);
});

it('resolves dependents through the config callable', function () {
    $parent = new stdClass;
    $def = IndexDefinition::fromConfig('content', validConfig([
        'dependents' => fn ($element) => [$parent, null],
    ]));

    expect($def->dependents(new stdClass))->toBe([$parent]);
});

it('rejects non-callable dependents', function () {
    IndexDefinition::fromConfig('content', validConfig(['dependents' => 'nope']));
})->throws(InvalidArgumentException::class);

it('lists facet fields', function () {
    $def = IndexDefinition::fromConfig('content', [
        'elementType' => craft\elements\Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string'], ['name' => 'section', 'type' => 'string', 'facet' => true]]],
    ]);

    expect($def->facetFields())->toBe(['section', 'siteId']);
});

it('adds CP-edited rules to the config rules', function () {
    $def = IndexDefinition::fromConfig('content', validConfig([
        'synonyms' => [['umc', 'methodist']],
        'pins' => ['give' => [1], 'easter' => [2]],
    ]));

    $rules = $def->rules([1], ['synonyms' => ['jobs' => ['careers']], 'pins' => ['easter' => ['pin' => [9], 'hide' => []]]]);

    expect(array_values($rules['synonyms']))->toBe([['synonyms' => ['umc', 'methodist']], ['root' => 'jobs', 'synonyms' => ['careers']]])
        ->and($rules['overrides']['cfg-pin-easter']['includes'])->toBe([['id' => '9-1', 'position' => 1]])
        ->and($rules['overrides'])->toHaveKey('cfg-pin-give');
});

it('adds an auto-embedding field for semantic search', function () {
    $def = IndexDefinition::fromConfig('content', validConfig(['semantic' => ['fields' => ['title']]]));

    expect(collect($def->schema('x')['fields'])->firstWhere('name', 'embedding'))->toBe([
        'name' => 'embedding',
        'type' => 'float[]',
        'embed' => ['from' => ['title'], 'model_config' => ['model_name' => 'ts/all-MiniLM-L12-v2']],
    ]);
});

it('rejects semantic config that would fail at rebuild', function (array $semantic) {
    IndexDefinition::fromConfig('content', validConfig(['semantic' => $semantic]));
})->with([
    'no fields' => [[]],
    'unknown field' => [['fields' => ['nope']]],
    'bad alpha' => [['fields' => ['title'], 'alpha' => 2]],
])->throws(InvalidArgumentException::class);

it('adds the combined rank field when ranking has priority and recency', function () {
    $def = IndexDefinition::fromConfig('content', validConfig([
        'transformer' => fn ($e) => ['title' => 'x', 'priority' => 3, 'postDate' => 1700000000],
        'ranking' => ['priority' => 'priority', 'recency' => 'postDate'],
    ]));

    expect(collect($def->schema('x')['fields'])->firstWhere('name', 'rankScore'))->toBe(['name' => 'rankScore', 'type' => 'int64', 'sort' => true, 'optional' => true])
        ->and($def->transform($this->createMock(craft\base\ElementInterface::class))['rankScore'])->toBe(3 * 10_000_000_000 + 1700000000)
        ->and(collect(IndexDefinition::fromConfig('content', validConfig())->schema('x')['fields'])->firstWhere('name', 'rankScore'))->toBeNull();
});
