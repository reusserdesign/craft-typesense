<?php

use reusser\typesense\support\RuleRows;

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
