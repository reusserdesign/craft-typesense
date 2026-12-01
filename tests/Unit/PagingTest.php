<?php

use reusser\typesense\support\Paging;

it('leaves searches of up to 250 alone', function () {
    $params = ['q' => 'x', 'page' => 2, 'per_page' => 250];

    expect(Paging::split($params))->toBe([$params]);
});

it('splits big pages into offset/limit chunks of 250', function () {
    $chunks = Paging::split(['q' => 'x', 'page' => 2, 'per_page' => 600, 'facet_by' => 'section']);

    expect($chunks)->toHaveCount(3)
        ->and(array_map(fn ($c) => [$c['offset'], $c['limit']], $chunks))->toBe([[600, 250], [850, 250], [1100, 100]])
        ->and($chunks[0])->not->toHaveKey('page')->not->toHaveKey('per_page')
        ->and($chunks[0]['facet_by'])->toBe('section')
        ->and($chunks[1])->not->toHaveKey('facet_by');
});

it('merges chunk hits in order and keeps the first chunk facets', function () {
    $merged = Paging::merge([
        ['found' => 520, 'hits' => [['a'], ['b']], 'facet_counts' => [['field_name' => 'section']]],
        ['found' => 520, 'hits' => [['c']]],
    ]);

    expect($merged['hits'])->toBe([['a'], ['b'], ['c']])
        ->and($merged['found'])->toBe(520)
        ->and($merged['facet_counts'])->toBe([['field_name' => 'section']]);
});

it('passes a chunk error through', function () {
    expect(Paging::merge([['found' => 1, 'hits' => []], ['error' => 'boom']]))->toBe(['error' => 'boom']);
});
