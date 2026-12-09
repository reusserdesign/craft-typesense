<?php

use reusser\typesense\support\Rules;

it('builds multi-way and one-way synonyms with stable ids', function () {
    $rules = Rules::synonyms([
        ['UMC', 'Methodist', ' united methodist '],
        'jobs' => ['careers', 'employment'],
    ]);

    expect(array_values($rules))->toBe([
        ['synonyms' => ['umc', 'methodist', 'united methodist']],
        ['root' => 'jobs', 'synonyms' => ['careers', 'employment']],
    ])->and(array_keys($rules))->each->toStartWith('cfg-syn-')
        ->and(array_keys(Rules::synonyms([['umc', 'methodist']])))->toBe(array_keys(Rules::synonyms([['UMC', 'Methodist']])));
});

it('rejects synonym groups that can do nothing', function (array $config) {
    Rules::synonyms($config);
})->with([
    'one word' => [[['umc']]],
    'empty one-way' => [['jobs' => []]],
    'not a list' => [['umc']],
])->throws(InvalidArgumentException::class);

it('pins element ids on every site in order and hides others', function () {
    $rules = Rules::overrides([
        'Give' => [12, 34],
        'donate' => ['pin' => [12], 'hide' => [99]],
    ], [1, 2]);

    expect($rules)->toBe([
        'cfg-pin-give' => [
            'rule' => ['query' => 'give', 'match' => 'exact'],
            'includes' => [
                ['id' => '12-1', 'position' => 1], ['id' => '12-2', 'position' => 1],
                ['id' => '34-1', 'position' => 2], ['id' => '34-2', 'position' => 2],
            ],
        ],
        'cfg-pin-donate' => [
            'rule' => ['query' => 'donate', 'match' => 'exact'],
            'includes' => [['id' => '12-1', 'position' => 1], ['id' => '12-2', 'position' => 1]],
            'excludes' => [['id' => '99-1'], ['id' => '99-2']],
        ],
    ]);
});

it('keeps distinct ids for queries that slug the same', function () {
    expect(Rules::overrides(['give!' => [1], 'give?' => [2]], [1]))->toHaveCount(2);
});

it('lists config rules config no longer wants, leaving hand-made ones', function () {
    expect(Rules::stale(['cfg-a', 'cfg-b', 'manual'], ['cfg-a' => []]))->toBe(['cfg-b']);
});
