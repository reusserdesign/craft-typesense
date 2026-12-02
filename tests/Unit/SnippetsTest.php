<?php

use reusser\typesense\support\Snippets;

$params = [
    'q' => 'hope', 'query_by' => 'title,summary,content,embedding', 'highlight_fields' => 'title,summary,content',
    'page' => 1, 'per_page' => 1000, 'facet_by' => 'section', 'max_facet_values' => 100, 'include_fields' => 'elementId',
];

it('leaves params alone without a snippets option', function () use ($params) {
    expect(Snippets::split($params, null))->toBe([$params, null]);
});

it('highlights only the first field in the big search and the shown page in a small one', function () use ($params) {
    [$main, $page] = Snippets::split($params, ['page' => 3, 'perPage' => 20]);

    expect($main)->toBe(['highlight_fields' => 'title'] + $params)
        ->and($page)->toBe(['page' => 3, 'per_page' => 20] + array_diff_key($params, array_flip(['facet_by', 'max_facet_values', 'page', 'per_page'])));
});

it('copies the shown page highlights onto the main hits by element id', function () {
    $main = ['found' => 3, 'hits' => [
        ['document' => ['elementId' => 1], 'highlight' => ['title' => ['snippet' => 't1']]],
        ['document' => ['elementId' => 2], 'highlight' => ['title' => ['snippet' => 't2']]],
    ]];
    $page = ['hits' => [['document' => ['elementId' => 2], 'highlight' => ['content' => ['snippet' => 'c2']]]]];

    expect(Snippets::apply($main, $page)['hits'][1]['highlight'])->toBe(['content' => ['snippet' => 'c2']])
        ->and(Snippets::apply($main, $page)['hits'][0]['highlight'])->toBe(['title' => ['snippet' => 't1']])
        ->and(Snippets::apply($main, ['error' => 'x']))->toBe($main);
});
