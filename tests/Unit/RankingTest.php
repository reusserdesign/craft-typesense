<?php

use reusser\typesense\support\Ranking;

it('applies defaults: sum_score, weights from queryBy order, typo matches always included, no typos on numbers', function () {
    $params = Ranking::params([], ['title', 'summary', 'content'], 'hope');

    expect($params)->toMatchArray([
        'text_match_type' => 'sum_score',
        'query_by_weights' => '4,2,1',
        'typo_tokens_threshold' => 100000,
        'enable_typos_for_numerical_tokens' => false,
        'sort_by' => '_text_match:desc',
    ]);
});

it('skips weights for a single field', function () {
    expect(Ranking::params([], ['title'], 'hope'))->not->toHaveKey('query_by_weights');
});

it('accepts explicit weights', function () {
    expect(Ranking::params(['weights' => [10, 1]], ['title', 'content'], 'x')['query_by_weights'])->toBe('10,1');
});

it('breaks ties with priority then recency, combined into one sort field', function () {
    expect(Ranking::params(['priority' => 'priority', 'recency' => 'postDate'], ['title'], 'hope')['sort_by'])
        ->toBe('_text_match:desc,rankScore:desc');
});

it('uses a single tie-breaker as is', function () {
    expect(Ranking::params(['recency' => 'postDate'], ['title'], 'hope')['sort_by'])->toBe('_text_match:desc,postDate:desc')
        ->and(Ranking::params(['priority' => 'priority'], ['title'], 'hope')['sort_by'])->toBe('_text_match:desc,priority:desc');
});

it('keeps recency when the preferred language takes a sort slot', function () {
    // Typesense allows three sort fields; recency used to be dropped here, so equal matches came out oldest first
    $ranking = ['priority' => 'priority', 'recency' => 'postDate', 'preferLanguage' => 'en'];

    expect(Ranking::params($ranking, ['title'], 'easter')['sort_by'])
        ->toBe('_eval(language:=en):desc,_text_match:desc,rankScore:desc')
        ->and(Ranking::params($ranking, ['title'], '부활절')['sort_by'])
        ->toBe('_text_match:desc,rankScore:desc');
});

it('combines priority and recency so priority always wins', function () {
    $ranking = ['priority' => 'priority', 'recency' => 'postDate'];

    expect(Ranking::rankScore($ranking, ['priority' => 5, 'postDate' => 100]))->toBeGreaterThan(Ranking::rankScore($ranking, ['priority' => 4, 'postDate' => 4_000_000_000]))
        ->and(Ranking::rankScore($ranking, ['priority' => 4, 'postDate' => 200]))->toBeGreaterThan(Ranking::rankScore($ranking, ['priority' => 4, 'postDate' => 100]))
        ->and(Ranking::rankScore($ranking, ['priority' => 0, 'postDate' => -5]))->toBe(0)
        ->and(Ranking::rankScore(['recency' => 'postDate'], ['postDate' => 1]))->toBeNull();
});

it('uses a custom language field', function () {
    expect(Ranking::params(['preferLanguage' => 'en', 'languageField' => 'lang'], ['title'], 'x')['sort_by'])
        ->toBe('_eval(lang:=en):desc,_text_match:desc');
});

it('sorts browse queries without relevance', function () {
    expect(Ranking::params(['priority' => 'priority', 'recency' => 'postDate'], ['title'], '')['sort_by'])
        ->toBe('rankScore:desc');
});

it('can be turned off', function () {
    expect(Ranking::params(false, ['title', 'content'], 'x'))->toBe([]);
});
