<?php

use reusser\typesense\models\SearchResult;

function response(): array
{
    return [
        'found' => 45,
        'hits' => [
            ['document' => ['id' => '9-1', 'elementId' => 9, 'title' => 'Nine'], 'highlight' => ['title' => ['snippet' => '<mark>Nine</mark>']]],
            ['document' => ['id' => '3-1', 'elementId' => 3, 'title' => 'Three'], 'highlight' => []],
            ['document' => ['id' => '5-1', 'elementId' => 5, 'title' => 'Gone'], 'highlight' => []],
        ],
        'facet_counts' => [
            ['field_name' => 'year', 'counts' => [['value' => '2024', 'count' => 10], ['value' => '2023', 'count' => 4]]],
        ],
    ];
}

function loader(): Closure
{
    // element 5 no longer exists in Craft (stale index)
    return fn (array $ids) => array_intersect_key(
        [3 => (object) ['id' => 3], 9 => (object) ['id' => 9]],
        array_flip($ids),
    );
}

it('hydrates elements in hit order and drops missing ones', function () {
    $result = new SearchResult(response(), page: 1, perPage: 20, loader: loader());

    expect(array_map(fn ($e) => $e->id, $result->getElements()))->toBe([9, 3]);
});

it('only calls the loader once', function () {
    $calls = 0;
    $result = new SearchResult(response(), 1, 20, function ($ids) use (&$calls) {
        $calls++;

        return [];
    });
    $result->getElements();
    $result->getElements();

    expect($calls)->toBe(1);
});

it('exposes paging math', function () {
    $result = new SearchResult(response(), page: 2, perPage: 20, loader: loader());

    expect($result->total)->toBe(45)
        ->and($result->totalPages)->toBe(3)
        ->and($result->hasNextPage())->toBeTrue()
        ->and($result->first)->toBe(21)
        ->and($result->last)->toBe(23);
});

it('has no next page on last page', function () {
    expect((new SearchResult(response(), 3, 20, loader()))->hasNextPage())->toBeFalse();
});

it('returns highlights per element', function () {
    $result = new SearchResult(response(), 1, 20, loader());

    expect($result->highlight(9, 'title'))->toBe('<mark>Nine</mark>')
        ->and($result->highlight(3, 'title'))->toBeNull();
});

it('returns facet counts as value => count', function () {
    $result = new SearchResult(response(), 1, 20, loader());

    expect($result->facet('year'))->toBe(['2024' => 10, '2023' => 4])
        ->and($result->facet('missing'))->toBe([]);
});

it('handles empty responses', function () {
    $result = new SearchResult(['found' => 0, 'hits' => []], 1, 20, loader());

    expect($result->getElements())->toBe([])
        ->and($result->totalPages)->toBe(0)
        ->and($result->first)->toBe(0)
        ->and($result->hasNextPage())->toBeFalse();
});

it('exposes element ids in hit order without loading elements', function () {
    $result = new SearchResult(response(), 1, 20, fn () => throw new RuntimeException('should not load'));

    expect($result->getIds())->toBe([9, 3, 5]);
});

it('flags failed searches', function () {
    $result = new SearchResult(['found' => 0, 'hits' => [], 'error' => 'down'], 1, 20, loader());

    expect($result->error)->toBe('down')
        ->and((new SearchResult(response(), 1, 20, loader()))->error)->toBeNull();
});

it('escapes highlights except bare mark tags', function () {
    $result = new SearchResult([
        'found' => 1,
        'hits' => [['document' => ['elementId' => 1], 'highlight' => ['summary' => [
            'snippet' => 'a <mark>b</mark> <mark onmouseover="x()">c</mark> <script>alert(1)</script> &amp;',
        ]]]],
    ], 1, 20, loader());

    expect((string) $result->safeHighlight(1, 'summary'))
        ->toBe('a <mark>b</mark> &lt;mark onmouseover=&quot;x()&quot;&gt;c</mark> &lt;script&gt;alert(1)&lt;/script&gt; &amp;amp;')
        ->and($result->safeHighlight(2, 'summary'))->toBeNull();
});
