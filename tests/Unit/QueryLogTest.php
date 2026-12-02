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

it('round-trips a signed click', function () {
    $token = QueryLog::signClick('content', 'Easter', 42, 3, 'secret');

    expect(QueryLog::verifyClick($token, 'secret'))->toBe(['index' => 'content', 'q' => 'Easter', 'elementId' => 42, 'position' => 3])
        ->and(QueryLog::verifyClick($token, 'other'))->toBeNull();
});

it('keeps search and click tokens apart', function () {
    expect(QueryLog::verifyClick(QueryLog::sign('content', 'easter', 5, 'secret'), 'secret'))->toBeNull()
        ->and(QueryLog::verify(QueryLog::signClick('content', 'easter', 5, 1, 'secret'), 'secret'))->toBeNull();
});

it('still accepts search tokens from 1.2 pages', function () {
    // Made by the 1.2 code: base64url(json) . base64url(hmac)
    $body = rtrim(strtr(base64_encode('["content","easter",722]'), '+/', '-_'), '=');
    $token = $body . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', $body, 'secret', true)), '+/', '-_'), '=');

    expect(QueryLog::verify($token, 'secret'))->toBe(['index' => 'content', 'q' => 'easter', 'found' => 722]);
});
