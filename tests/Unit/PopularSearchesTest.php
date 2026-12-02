<?php

use reusser\typesense\support\PopularSearches;

function popularRow(string $query, int $searches = 10, int $found = 5, int $days = 5): array
{
    return ['query' => $query, 'searches' => $searches, 'found' => $found, 'days' => $days];
}

it('picks searches made on several days that found something, then tops up from the fallback', function () {
    $rows = [
        popularRow('easter'),
        popularRow('asdf', found: 0),
        popularRow('ab'),
        popularRow('burst', searches: 500, days: 1),
        popularRow('lectionary 2026'),
    ];

    expect(PopularSearches::candidates($rows))->toBe(['easter', 'lectionary 2026'])
        ->and(PopularSearches::pick(['easter', 'lectionary 2026'], 4, ['Lectionary 2026', 'Stewardship', 'Small group study']))
        ->toBe(['easter', 'lectionary 2026', 'Stewardship', 'Small group study']);
});

it('never suggests anything that looks personal or like a link', function (string $query) {
    expect(PopularSearches::candidates([popularRow($query)]))->toBe([]);
})->with([
    'email' => ['jane.doe@example.com'],
    'url' => ['http://spam.example'],
    'www' => ['www.spam'],
    'domain' => ['cheap pills spam.com'],
    'phone' => ['call 6155551234'],
    'long' => [str_repeat('word ', 10)],
]);

it('uses only the fallback when nothing qualifies', function () {
    expect(PopularSearches::pick([], 2, ['A b', 'C d', 'E f']))->toBe(['A b', 'C d']);
});
