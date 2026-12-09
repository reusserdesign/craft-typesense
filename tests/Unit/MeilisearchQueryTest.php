<?php

use craft\elements\Entry;
use reusser\typesense\engines\meilisearch\MeilisearchQuery;
use reusser\typesense\engines\SearchRequest;
use reusser\typesense\models\IndexDefinition;

function meiliDef(array $extra = []): IndexDefinition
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
            ['name' => 'postDate', 'type' => 'int64', 'sort' => true],
        ]],
    ]);
}

it('compiles filters to Meilisearch syntax', function () {
    expect(MeilisearchQuery::filter([
        'section' => 'news',
        'siteId' => 1,
        'language' => ['en', 'es'],
        'postDate' => ['>=' => 100, '<' => 200],
        'featured' => true,
        'empty' => '',
        'raw' => 'a = 1',
    ]))->toBe('section = "news" AND siteId = 1 AND language IN ["en", "es"] AND postDate >= 100 AND postDate < 200 AND featured = true AND a = 1');
});

it('escapes quotes in filter values', function () {
    expect(MeilisearchQuery::filter(['title' => 'say "hi"']))->toBe('title = "say \"hi\""');
});

it('rejects bad filter fields and operators', function () {
    expect(fn () => MeilisearchQuery::filter(['a b' => 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => MeilisearchQuery::filter(['a' => ['~' => 1]]))->toThrow(InvalidArgumentException::class);
});

it('derives index settings from the definition', function () {
    $settings = MeilisearchQuery::settings(meiliDef(['ranking' => ['priority' => 'priority', 'recency' => 'postDate']]));

    expect($settings['searchableAttributes'])->toBe(['title', 'body'])
        ->and($settings['filterableAttributes'])->toEqualCanonicalizing(['section', 'siteId', 'elementId'])
        ->and($settings['sortableAttributes'])->toContain('postDate', 'rankScore')
        ->and(end($settings['rankingRules']))->toBe('rankScore:desc');
});

it('builds one search for a plain request', function () {
    $plan = MeilisearchQuery::plan('idx', new SearchRequest(meiliDef(), 'hi', [
        'filters' => ['section' => 'news'],
        'siteId' => 2,
        'facets' => ['section'],
        'sort' => 'postDate:desc',
        'page' => 2,
        'perPage' => 10,
    ]));
    $main = $plan['searches'][0];

    expect($plan['searches'])->toHaveCount(1)
        ->and($main['indexUid'])->toBe('idx')
        ->and($main['q'])->toBe('hi')
        ->and($main['page'])->toBe(2)
        ->and($main['hitsPerPage'])->toBe(10)
        ->and($main['filter'])->toBe('section = "news" AND siteId = 2')
        ->and($main['facets'])->toBe(['section'])
        ->and($main['sort'])->toBe(['postDate:desc'])
        ->and($main['attributesToHighlight'])->toBe(['title', 'body']);
});

it('skips highlighting on big pages unless snippets ask for it', function () {
    $plan = MeilisearchQuery::plan('idx', new SearchRequest(meiliDef(), 'hi', ['perPage' => 1000, 'snippets' => ['perPage' => 20]]));

    expect($plan['searches'])->toHaveCount(2)
        ->and($plan['searches'][0])->not->toHaveKey('attributesToHighlight')
        ->and($plan['searches'][1]['hitsPerPage'])->toBe(20)
        ->and($plan['searches'][1]['attributesToHighlight'])->toBe(['title', 'body']);
});

it('passes only Meilisearch params', function () {
    $plan = MeilisearchQuery::plan('idx', new SearchRequest(meiliDef(), 'hi', ['params' => ['num_typos' => 0, 'meilisearch' => ['matchingStrategy' => 'all']]]));

    expect($plan['searches'][0]['matchingStrategy'])->toBe('all')
        ->and($plan['searches'][0])->not->toHaveKey('num_typos');
});

it('converts a response to the shared shape', function () {
    $response = MeilisearchQuery::normalize([
        'totalHits' => 7,
        'hits' => [[
            'elementId' => 4,
            'title' => 'Prayer guide',
            '_formatted' => ['elementId' => '4', 'title' => '<mark>Prayer</mark> guide', 'body' => 'no match'],
        ]],
        'facetDistribution' => ['section' => ['news' => 2, 'blog' => 5]],
    ]);

    expect($response['found'])->toBe(7)
        ->and($response['hits'][0]['document'])->toBe(['elementId' => 4])
        ->and($response['hits'][0]['highlight'])->toBe(['title' => ['snippet' => '<mark>Prayer</mark> guide', 'matched_tokens' => ['Prayer']]])
        ->and($response['facet_counts'][0])->toBe(['field_name' => 'section', 'counts' => [['value' => 'blog', 'count' => 5], ['value' => 'news', 'count' => 2]]]);
});

it('counts each filtered facet without its own filter', function () {
    $request = new SearchRequest(meiliDef(), 'hi', ['facets' => ['section'], 'filters' => ['section' => 'news']], faceted: true);
    $plan = MeilisearchQuery::plan('idx', $request);

    expect($plan['searches'])->toHaveCount(2)
        ->and($plan['searches'][1])->not->toHaveKey('filter')
        ->and($plan['searches'][1]['hitsPerPage'])->toBe(0);

    $merged = MeilisearchQuery::combine($plan, [
        ['totalHits' => 1, 'hits' => [], 'facetDistribution' => ['section' => ['news' => 1]]],
        ['totalHits' => 9, 'hits' => [], 'facetDistribution' => ['section' => ['news' => 1, 'blog' => 8]]],
    ]);

    expect($merged['found'])->toBe(1)
        ->and(array_column($merged['facet_counts'][0]['counts'], 'count', 'value'))->toBe(['blog' => 8, 'news' => 1]);
});

it('turns synonym rules into a Meilisearch synonym map', function () {
    expect(MeilisearchQuery::synonyms([
        'a' => ['synonyms' => ['jobs', 'careers']],
        'b' => ['root' => 'tv', 'synonyms' => ['television']],
    ]))->toBe([
        'jobs' => ['careers'],
        'careers' => ['jobs'],
        'tv' => ['television'],
    ]);
});
