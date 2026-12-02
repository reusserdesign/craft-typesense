<?php

use reusser\typesense\support\Correction;

function hit(array $highlight): array
{
    return ['document' => ['elementId' => 1], 'highlight' => $highlight];
}

it('suggests the words the top hits matched when the query was misspelled', function () {
    $hits = [
        hit(['title' => ['matched_tokens' => ['Lectionary']]]),
        hit(['title' => ['matched_tokens' => ['lectionary']], 'summary' => ['matched_tokens' => ['Lectionary']]]),
    ];

    expect(Correction::suggest('lectonary', $hits))->toBe('lectionary');
});

it('keeps words that matched as typed and fixes the others', function () {
    $hits = [hit(['title' => ['matched_tokens' => ['Advent', 'worship']]])];

    expect(Correction::suggest('advent worhsip', $hits))->toBe('advent worship');
});

it('returns null when every word matched as typed', function () {
    $hits = [hit(['title' => ['matched_tokens' => ['Advent']]])];

    expect(Correction::suggest('Advent', $hits))->toBeNull();
});

it('treats prefixes of typed words as matches, not corrections', function () {
    $hits = [hit(['title' => ['matched_tokens' => ['Lectionary']]])];

    expect(Correction::suggest('lection', $hits))->toBeNull();
});

it('ignores far-off tokens and empty results', function () {
    expect(Correction::suggest('xyz', [hit(['title' => ['matched_tokens' => ['worship']]])]))->toBeNull()
        ->and(Correction::suggest('worhsip', []))->toBeNull()
        ->and(Correction::suggest('', [hit([])]))->toBeNull();
});

it('reads highlight arrays and nested snippet lists', function () {
    $hits = [hit(['categories' => [['matched_tokens' => ['Stewardship']]]])];

    expect(Correction::suggest('stewardshp', $hits))->toBe('stewardship');
});
