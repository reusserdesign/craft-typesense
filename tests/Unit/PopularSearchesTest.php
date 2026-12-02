<?php

use reusser\typesense\support\PopularSearches;

it('picks searches that found something, then tops up from the fallback', function () {
    $rows = [
        ['query' => 'easter', 'searches' => 30, 'found' => 900],
        ['query' => 'asdf', 'searches' => 20, 'found' => 0],
        ['query' => 'ab', 'searches' => 15, 'found' => 3],
        ['query' => 'lectionary 2026', 'searches' => 10, 'found' => 40],
        ['query' => 'once', 'searches' => 1, 'found' => 5],
    ];

    expect(PopularSearches::pick($rows, 4, ['Lectionary 2026', 'Stewardship', 'Small group study']))
        ->toBe(['easter', 'lectionary 2026', 'Stewardship', 'Small group study']);
});

it('uses only the fallback when nothing qualifies', function () {
    expect(PopularSearches::pick([], 2, ['A b', 'C d', 'E f']))->toBe(['A b', 'C d']);
});
