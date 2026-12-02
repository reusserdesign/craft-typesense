<?php

use reusser\typesense\support\ClickStats;

it('adds click-through rate and average position to search counts', function () {
    $rows = ClickStats::merge(
        [
            ['indexHandle' => 'content', 'query' => 'easter', 'searches' => 10, 'found' => 50],
            ['indexHandle' => 'content', 'query' => 'jobs', 'searches' => 4, 'found' => 9],
        ],
        [['indexHandle' => 'content', 'query' => 'easter', 'clicks' => 4, 'position' => 2.25]],
    );

    expect($rows)->toBe([
        ['indexHandle' => 'content', 'query' => 'easter', 'searches' => 10, 'found' => 50, 'clicks' => 4, 'ctr' => 0.4, 'position' => 2.3],
        ['indexHandle' => 'content', 'query' => 'jobs', 'searches' => 4, 'found' => 9, 'clicks' => 0, 'ctr' => 0.0, 'position' => null],
    ]);
});

it('caps the rate at 100% when one search led to several clicks', function () {
    $rows = ClickStats::merge(
        [['indexHandle' => 'content', 'query' => 'x', 'searches' => 1, 'found' => 3]],
        [['indexHandle' => 'content', 'query' => 'x', 'clicks' => 3, 'position' => 1]],
    );

    expect($rows[0]['ctr'])->toBe(1.0);
});

it('lists searches that found results but got no clicks, most searched first', function () {
    $rows = ClickStats::merge(
        [
            ['indexHandle' => 'content', 'query' => 'a', 'searches' => 2, 'found' => 5],
            ['indexHandle' => 'content', 'query' => 'b', 'searches' => 9, 'found' => 5],
            ['indexHandle' => 'content', 'query' => 'c', 'searches' => 9, 'found' => 0],
            ['indexHandle' => 'content', 'query' => 'd', 'searches' => 1, 'found' => 5],
        ],
        [['indexHandle' => 'content', 'query' => 'a', 'clicks' => 1, 'position' => 1]],
    );

    expect(array_column(ClickStats::unclicked($rows, minSearches: 2), 'query'))->toBe(['b']);
});
