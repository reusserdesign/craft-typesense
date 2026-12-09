<?php

use craft\elements\Entry;
use reusser\search\engines\opensearch\OpenSearchQuery;
use reusser\search\engines\SearchRequest;
use reusser\search\models\IndexDefinition;

function osDef(array $extra = []): IndexDefinition
{
    return IndexDefinition::fromConfig('content', $extra + [
        'elementType' => Entry::class,
        'criteria' => fn ($q) => $q,
        'transformer' => fn ($e) => [],
        'queryBy' => ['title', 'body'],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'body', 'type' => 'string'],
            ['name' => 'section', 'type' => 'string', 'facet' => true],
            ['name' => 'tags', 'type' => 'string[]', 'facet' => true],
            ['name' => 'postDate', 'type' => 'int64', 'sort' => true],
            ['name' => 'featured', 'type' => 'bool'],
        ]],
    ]);
}

it('maps the schema to OpenSearch field types', function () {
    $props = OpenSearchQuery::mappings(osDef())['properties'];

    expect($props['title'])->toBe(['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]]])
        ->and($props['tags']['type'])->toBe('text')
        ->and($props['postDate'])->toBe(['type' => 'long'])
        ->and($props['featured'])->toBe(['type' => 'boolean'])
        ->and($props['siteId'])->toBe(['type' => 'integer'])
        ->and($props['elementId'])->toBe(['type' => 'integer']);
});

it('compiles filters to bool clauses on exact fields', function () {
    expect(OpenSearchQuery::filters(osDef(), [
        'section' => 'news',
        'siteId' => 1,
        'tags' => ['a', 'b'],
        'postDate' => ['>=' => 100, '<' => 200],
        'featured' => ['!=' => true],
    ]))->toBe([
        'filter' => [
            ['term' => ['section.keyword' => 'news']],
            ['term' => ['siteId' => 1]],
            ['terms' => ['tags.keyword' => ['a', 'b']]],
            ['range' => ['postDate' => ['gte' => 100]]],
            ['range' => ['postDate' => ['lt' => 200]]],
        ],
        'must_not' => [['term' => ['featured' => true]]],
    ]);
});

it('builds a weighted, typo-tolerant query with facets, highlights and paging', function () {
    $plan = OpenSearchQuery::plan(new SearchRequest(osDef(), 'hi', [
        'filters' => ['section' => 'news'], 'siteId' => 2, 'facets' => ['section'], 'page' => 3, 'perPage' => 10, 'sort' => 'postDate:desc',
    ]));
    $body = $plan['searches'][0];

    expect($plan['searches'])->toHaveCount(1)
        ->and($body['from'])->toBe(20)
        ->and($body['size'])->toBe(10)
        ->and($body['query']['bool']['must'][0]['multi_match'])->toMatchArray(['query' => 'hi', 'fields' => ['title^2', 'body^1'], 'fuzziness' => 'AUTO'])
        ->and($body['query']['bool']['filter'])->toBe([['term' => ['section.keyword' => 'news']], ['term' => ['siteId' => 2]]])
        ->and($body['aggs']['section'])->toBe(['terms' => ['field' => 'section.keyword', 'size' => 100]])
        ->and($body['sort'])->toBe([['postDate' => ['order' => 'desc']]])
        ->and(array_keys($body['highlight']['fields']))->toBe(['title', 'body']);
});

it('matches everything for an empty query and sorts by rank', function () {
    $plan = OpenSearchQuery::plan(new SearchRequest(osDef(['ranking' => ['priority' => 'priority', 'recency' => 'postDate']]), ''));

    expect($plan['searches'][0]['query']['bool']['must'])->toEqual([['match_all' => (object) []]])
        ->and($plan['searches'][0]['sort'])->toBe([['rankScore' => ['order' => 'desc', 'missing' => '_last']]]);
});

it('expands synonyms and applies pins from stored rules', function () {
    $rules = [
        'synonyms' => ['cfg-a' => ['synonyms' => ['jobs', 'careers']]],
        'overrides' => ['cfg-p' => [
            'rule' => ['query' => 'jobs', 'match' => 'exact'],
            'includes' => [['id' => '3-1', 'position' => 1]],
            'excludes' => [['id' => '2-1']],
        ]],
    ];
    $bool = OpenSearchQuery::plan(new SearchRequest(osDef(), 'Jobs'), $rules)['searches'][0]['query']['bool'];

    expect(array_column(array_column($bool['should'], 'multi_match'), 'query'))->toBe(['Jobs', 'careers'])
        ->and($bool['minimum_should_match'])->toBe(1)
        ->and($bool['should'][2]['constant_score']['filter'])->toBe(['ids' => ['values' => ['3-1']]])
        ->and($bool['must_not'])->toBe([['ids' => ['values' => ['2-1']]]]);
});

it('converts a response to the shared shape', function () {
    $response = OpenSearchQuery::normalize([
        'hits' => ['total' => ['value' => 2], 'hits' => [
            ['_source' => ['elementId' => 4], 'highlight' => ['title' => ['<mark>Prayer</mark> guide']]],
        ]],
        'aggregations' => ['featured' => ['buckets' => [['key' => 1, 'key_as_string' => 'true', 'doc_count' => 2]]]],
    ]);

    expect($response['found'])->toBe(2)
        ->and($response['hits'][0])->toBe(['document' => ['elementId' => 4], 'highlight' => ['title' => ['snippet' => '<mark>Prayer</mark> guide', 'matched_tokens' => ['Prayer']]]])
        ->and($response['facet_counts'][0])->toBe(['field_name' => 'featured', 'counts' => [['value' => 'true', 'count' => 2]]]);
});

it('reports per-search errors', function () {
    expect(OpenSearchQuery::normalize(['error' => ['reason' => 'bad field'], 'status' => 400])['error'])->toBe('bad field');
});

it('counts each filtered facet without its own filter', function () {
    $plan = OpenSearchQuery::plan(new SearchRequest(osDef(), 'hi', ['facets' => ['section'], 'filters' => ['section' => 'news']], faceted: true));

    expect($plan['searches'])->toHaveCount(2)
        ->and($plan['searches'][1]['size'])->toBe(0)
        ->and($plan['searches'][1]['query']['bool'])->not->toHaveKey('filter');
});

it('rejects filters on fields the schema lacks', function () {
    OpenSearchQuery::filters(osDef(), ['nope' => 1]);
})->throws(InvalidArgumentException::class, 'Unknown filter field "nope"');
