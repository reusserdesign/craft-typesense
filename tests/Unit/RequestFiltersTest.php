<?php

use reusser\typesense\support\RequestFilters;

it('maps query params onto facet fields', function () {
    $filters = RequestFilters::from(['section' => 'articles', 'lang' => 'ko', 'x' => 'y'], ['section' => 'section', 'lang' => 'language'], ['section', 'language']);

    expect($filters)->toBe(['section' => 'articles', 'language' => 'ko']);
});

it('ignores fields that are not facets', function () {
    expect(RequestFilters::from(['id' => '5'], ['id' => 'elementId'], ['section']))->toBe([]);
});

it('drops blanks and non-scalars, keeps lists of strings', function () {
    $filters = RequestFilters::from(
        ['section' => '', 'language' => ['ko', 'es', ['nested']], 'type' => ['a' => ['b']]],
        ['section' => 'section', 'language' => 'language', 'type' => 'type'],
        ['section', 'language', 'type'],
    );

    expect($filters)->toBe(['language' => ['ko', 'es']]);
});

it('accepts a list of params named like their fields', function () {
    expect(RequestFilters::from(['section' => 'news'], ['section'], ['section']))->toBe(['section' => 'news']);
});
