<?php

use reusser\search\support\CpNav;

it('shows every page to someone who can manage search', function () {
    expect(array_keys(CpNav::items(canRules: true, canManage: true, analytics: true)))
        ->toBe(['overview', 'terms', 'promoted', 'similar-words', 'redirects', 'suggested-searches', 'test', 'indexes', 'settings']);
});

it('hides search terms when analytics is off', function () {
    expect(CpNav::items(true, true, analytics: false))->not->toHaveKey('terms');
});

it('shows only rule pages to editors', function () {
    expect(array_keys(CpNav::items(canRules: true, canManage: false, analytics: true)))
        ->toBe(['promoted', 'similar-words', 'redirects', 'suggested-searches', 'test'])
        ->and(CpNav::landing(canRules: true, canManage: false))->toBe('site-search/promoted');
});

it('shows only health pages without the rules permission', function () {
    expect(array_keys(CpNav::items(canRules: false, canManage: true, analytics: true)))->toBe(['overview', 'terms', 'indexes', 'settings'])
        ->and(CpNav::landing(false, true))->toBe('site-search');
});

it('sends old URLs to the new pages', function (string $old, ?string $new) {
    expect(CpNav::legacyRedirect($old, ['content', 'news']))->toBe($new);
})->with([
    ['site-search/analytics', 'site-search/terms'],
    ['site-search/rules', 'site-search/promoted'],
    ['site-search/rules/news', 'site-search/promoted?index=news'],
    ['site-search/content', 'site-search/promoted?index=content'],
    ['site-search/rules/content/pin/new', 'site-search/promoted/new?index=content'],
    ['site-search/content/synonym/12', 'site-search/similar-words/12?index=content'],
    ['site-search/rules/news/redirect/3', 'site-search/redirects/3?index=news'],
    ['site-search/unknown', null],
    ['site-search/indexes', null],
]);
