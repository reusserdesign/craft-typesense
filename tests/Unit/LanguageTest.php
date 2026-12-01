<?php

use reusser\typesense\support\Language;

it('detects language from dominant script', function (string $text, ?string $expected) {
    expect(Language::detectScript($text))->toBe($expected);
})->with([
    'korean' => ['부활절 설교 Easter Sunday Sermon 부활주일 예배와 말씀', 'ko'],
    'japanese kana' => ['イースターの礼拝 ひらがな Easter', 'ja'],
    'chinese' => ['复活节主日崇拜 讲道', 'zh'],
    'russian' => ['Пасхальное воскресенье', 'ru'],
    'arabic' => ['عيد الفصح', 'ar'],
    'english' => ['Easter Sunday Sermon', null],
    'spanish is latin' => ['Domingo de Pascua sermón', null],
    'mostly english with a korean word' => ['A short guide to Easter worship planning for congregations, with one word 부활절', null],
    'empty' => ['', null],
]);

it('treats Latin-script queries as Latin', function () {
    expect(Language::isLatin('easter sunday'))->toBeTrue()
        ->and(Language::isLatin('pascua'))->toBeTrue()
        ->and(Language::isLatin('부활절'))->toBeFalse()
        ->and(Language::isLatin('123'))->toBeTrue();
});

it('weights dense CJK scripts against Latin letters', function () {
    // Real article ratio: 1362 Hangul of 4574 letters (29.8%), under the 30% threshold by raw count.
    $text = str_repeat('가', 1362) . ' ' . str_repeat('a', 4574 - 1362);
    expect(preg_match_all('/\p{Hangul}/u', $text) / preg_match_all('/\p{L}/u', $text))->toBeLessThan(0.3);

    expect(Language::detectScript($text))->toBe('ko');
});
