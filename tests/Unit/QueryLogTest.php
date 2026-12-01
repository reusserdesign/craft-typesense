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

it('round-trips a signed search', function () {
    $token = QueryLog::sign('content', 'Easter', 722, 'secret');

    expect(QueryLog::verify($token, 'secret'))->toBe(['index' => 'content', 'q' => 'Easter', 'found' => 722]);
});

it('rejects tampered or foreign tokens', function (string $token) {
    expect(QueryLog::verify($token, 'secret'))->toBeNull();
})->with([
    'other key' => [fn () => QueryLog::sign('content', 'easter', 0, 'other')],
    'edited body' => [function () {
        [$body, $mac] = explode('.', QueryLog::sign('content', 'easter', 722, 'secret'));
        $data = json_decode(base64_decode(strtr($body, '-_', '+/')), true);
        $data[2] = 0;

        return rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=') . '.' . $mac;
    }],
    'garbage' => ['nope'],
    'empty' => [''],
]);
