<?php

use reusser\search\support\Drift;
use reusser\search\support\IndexStatus;

it('reports an index in sync', function () {
    $row = IndexStatus::row('content', 'site_content', 'site_content_1', 2, 2, Drift::compare(['1-1', '2-1'], ['1-1', '2-1']));

    expect($row)->toMatchArray(['handle' => 'content', 'docs' => 2, 'eligible' => 2, 'missing' => 0, 'stale' => 0, 'state' => 'ok']);
});

it('reports drift', function () {
    $row = IndexStatus::row('content', 'a', 'a_1', 1, 2, Drift::compare(['1-1', '2-1'], ['1-1', '3-1']));

    expect($row)->toMatchArray(['missing' => 1, 'stale' => 1, 'state' => 'drift', 'sample' => ['2-1', '3-1']]);
});

it('reports an index that was never built', function () {
    expect(IndexStatus::row('content', 'a', null, null, 5, null))->toMatchArray(['collection' => null, 'docs' => null, 'missing' => null, 'state' => 'missing']);
});
