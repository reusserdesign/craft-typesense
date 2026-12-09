<?php

use reusser\search\support\SearchSummary;

it('totals searches, no-result share and click-through', function () {
    $summary = SearchSummary::totals([
        ['query' => 'a', 'searches' => 6, 'found' => 4, 'clicks' => 3],
        ['query' => 'b', 'searches' => 2, 'found' => 0, 'clicks' => 0],
        ['query' => 'c', 'searches' => 2, 'found' => 9, 'clicks' => 5],
    ]);

    expect($summary)->toBe(['searches' => 10, 'queries' => 3, 'zeroRate' => 0.2, 'ctr' => 0.5]);
});

it('returns zeros with no searches', function () {
    expect(SearchSummary::totals([]))->toBe(['searches' => 0, 'queries' => 0, 'zeroRate' => 0.0, 'ctr' => 0.0]);
});

it('only allows set day ranges', function (mixed $in, int $out) {
    expect(SearchSummary::days($in))->toBe($out);
})->with([[7, 7], ['90', 90], [null, 30], ['12', 30], ['x', 30]]);
