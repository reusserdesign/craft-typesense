<?php

use reusser\search\support\RuleRows;

it('splits words on commas and new lines', function () {
    expect(RuleRows::words("umc, Methodist\n united  methodist ,,"))->toBe(['umc', 'Methodist', 'united methodist']);
});

it('turns rows into config-shaped synonyms and pins', function () {
    $rules = RuleRows::toConfig([
        ['type' => 'synonym', 'query' => null, 'words' => ['umc', 'methodist']],
        ['type' => 'synonym', 'query' => 'donate', 'words' => ['giving']],
        ['type' => 'pin', 'query' => 'Easter', 'pinIds' => [5, 6], 'hideIds' => [9]],
        ['type' => 'pin', 'query' => '2024', 'pinIds' => [7], 'hideIds' => []],
    ]);

    expect($rules['synonyms'])->toBe([['umc', 'methodist'], 'donate' => ['giving']])
        ->and($rules['pins'])->toBe(['easter' => ['pin' => [5, 6], 'hide' => [9]], '2024' => ['pin' => [7], 'hide' => []]]);
});

it('adds CP rules to config rules, CP winning for the same pin query', function () {
    $merged = RuleRows::merge(
        ['synonyms' => [['a', 'b'], 'jobs' => ['careers']], 'pins' => ['Easter' => [1], 'give' => [2], '2024' => [3]]],
        ['synonyms' => [['c', 'd']], 'pins' => ['easter' => ['pin' => [9], 'hide' => []]]],
    );

    expect($merged['synonyms'])->toBe([['a', 'b'], 'jobs' => ['careers'], ['c', 'd']])
        ->and($merged['pins'])->toBe(['easter' => ['pin' => [9], 'hide' => []], 'give' => [2], '2024' => [3]]);
});

it('validates rows', function (array $row, array $errorKeys) {
    expect(array_keys(RuleRows::validate($row)))->toBe($errorKeys);
})->with([
    'ok multi-way' => [['type' => 'synonym', 'query' => null, 'words' => ['a', 'b']], []],
    'one word' => [['type' => 'synonym', 'query' => null, 'words' => ['a']], ['words']],
    'ok one-way' => [['type' => 'synonym', 'query' => 'a', 'words' => ['b']], []],
    'empty one-way' => [['type' => 'synonym', 'query' => 'a', 'words' => []], ['words']],
    'ok pin' => [['type' => 'pin', 'query' => 'x', 'pinIds' => [1], 'hideIds' => []], []],
    'hide only' => [['type' => 'pin', 'query' => 'x', 'pinIds' => [], 'hideIds' => [1]], []],
    'no query' => [['type' => 'pin', 'query' => ' ', 'pinIds' => [1], 'hideIds' => []], ['query']],
    'nothing' => [['type' => 'pin', 'query' => 'x', 'pinIds' => [], 'hideIds' => []], ['pinIds']],
    'ok suggest' => [['type' => 'suggest', 'query' => 'Advent'], []],
    'empty suggest' => [['type' => 'suggest', 'query' => ' '], ['query']],
    'bad type' => [['type' => 'nope'], ['type']],
]);

it('finds the rules a query triggers', function () {
    $rules = [
        'synonyms' => [['umc', 'united methodist'], 'donate' => ['giving'], ['jobs', 'careers']],
        'pins' => ['Easter Sunday' => [1], 'give' => ['pin' => [2], 'hide' => [3]]],
    ];

    expect(RuleRows::matching($rules, '  Easter   sunday '))->toBe(['synonyms' => [], 'pin' => ['pin' => [1], 'hide' => []]])
        ->and(RuleRows::matching($rules, 'United Methodist history')['synonyms'])->toBe([['umc', 'united methodist']])
        ->and(RuleRows::matching($rules, 'how to donate')['synonyms'])->toBe([['donate', 'giving']])
        // one-way only fires on its root, and words must match whole
        ->and(RuleRows::matching($rules, 'giving')['synonyms'])->toBe([])
        ->and(RuleRows::matching($rules, 'umcor')['synonyms'])->toBe([])
        ->and(RuleRows::matching($rules, 'give')['pin'])->toBe(['pin' => [2], 'hide' => [3]]);
});

it('turns redirect rows into a query => url map', function () {
    $config = RuleRows::toConfig([
        ['type' => 'redirect', 'query' => ' Jobs ', 'words' => ['/careers']],
    ]);

    expect($config['redirects'])->toBe(['jobs' => '/careers']);
});

it('validates redirects need a query and a url', function () {
    expect(RuleRows::validate(['type' => 'redirect', 'query' => '', 'words' => []]))->toHaveKeys(['query', 'words'])
        ->and(RuleRows::validate(['type' => 'redirect', 'query' => 'jobs', 'words' => ['javascript:alert(1)']]))->toHaveKey('words')
        ->and(RuleRows::validate(['type' => 'redirect', 'query' => 'jobs', 'words' => ['/careers']]))->toBe([])
        ->and(RuleRows::validate(['type' => 'redirect', 'query' => 'jobs', 'words' => ['https://example.org/x']]))->toBe([]);
});

it('merges config and CP redirects with the CP winning', function () {
    $merged = RuleRows::merge(['redirects' => ['Jobs' => '/a', 'give' => '/give']], ['redirects' => ['jobs' => '/b']]);

    expect($merged['redirects'])->toBe(['jobs' => '/b', 'give' => '/give']);
});

it('finds the redirect for a query regardless of case and spacing', function () {
    $rules = ['redirects' => ['jobs' => '/careers']];

    expect(RuleRows::redirectFor($rules, '  JOBS '))->toBe('/careers')
        ->and(RuleRows::redirectFor($rules, 'jobs near me'))->toBeNull();
});

it('lists suggested searches and keeps them out of engine config', function () {
    $rows = [
        ['type' => 'suggest', 'query' => ' Advent  study ', 'words' => []],
        ['type' => 'synonym', 'query' => null, 'words' => ['a', 'b']],
        ['type' => 'suggest', 'query' => 'advent study', 'words' => []],
        ['type' => 'suggest', 'query' => 'Lectionary', 'words' => []],
    ];

    expect(RuleRows::suggested($rows))->toBe(['Advent study', 'Lectionary'])
        ->and(RuleRows::toConfig($rows))->toBe(['synonyms' => [['a', 'b']], 'pins' => [], 'redirects' => []]);
});
