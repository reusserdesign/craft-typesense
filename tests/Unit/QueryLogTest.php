<?php

use reusser\typesense\support\QueryLog;

it('normalizes queries for counting', function (?string $in, ?string $out) {
    expect(QueryLog::normalize($in))->toBe($out);
})->with([
    ['  Easter   Sunday ', 'easter sunday'],
    ['부활절', '부활절'],
    ['a', null],
    ['', null],
    [null, null],
    [str_repeat('x', 300), str_repeat('x', 100)],
    ["hope\x00\n", 'hope'],
]);
