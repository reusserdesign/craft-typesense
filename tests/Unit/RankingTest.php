<?php

use reusser\typesense\support\Ranking;

it('applies defaults: sum_score, weights from queryBy order, typo matches always included', function () {
    $params = Ranking::params([], ['title', 'summary', 'content'], 'hope');

    expect($params)->toMatchArray([
        'text_match_type' => 'sum_score',
        'query_by_weights' => '4,2,1',
        'typo_tokens_threshold' => 100000,
        'sort_by' => '_text_match:desc',
    ]);
});

it('skips weights for a single field', function () {
    expect(Ranking::params([], ['title'], 'hope'))->not->toHaveKey('query_by_weights');
});

it('accepts explicit weights', function () {
    expect(Ranking::params(['weights' => [10, 1]], ['title', 'content'], 'x')['query_by_weights'])->toBe('10,1');
});

it('breaks ties with priority then recency', function () {
    expect(Ranking::params(['priority' => 'priority', 'recency' => 'postDate'], ['title'], 'hope')['sort_by'])
        ->toBe('_text_match:desc,priority:desc,postDate:desc');
});

it('puts the preferred language first for Latin-script queries, keeping three sort fields', function () {
    $ranking = ['priority' => 'priority', 'recency' => 'postDate', 'preferLanguage' => 'en'];

    expect(Ranking::params($ranking, ['title'], 'easter')['sort_by'])
        ->toBe('_eval(language:=en):desc,_text_match:desc,priority:desc')
        ->and(Ranking::params($ranking, ['title'], '부활절')['sort_by'])
        ->toBe('_text_match:desc,priority:desc,postDate:desc');
});

it('uses a custom language field', function () {
    expect(Ranking::params(['preferLanguage' => 'en', 'languageField' => 'lang'], ['title'], 'x')['sort_by'])
        ->toBe('_eval(lang:=en):desc,_text_match:desc');
});

it('sorts browse queries without relevance', function () {
    expect(Ranking::params(['priority' => 'priority', 'recency' => 'postDate'], ['title'], '')['sort_by'])
        ->toBe('priority:desc,postDate:desc');
});

it('can be turned off', function () {
    expect(Ranking::params(false, ['title', 'content'], 'x'))->toBe([]);
});
