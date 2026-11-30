<?php

use reusser\typesense\support\FilterBuilder;

it('returns empty string for no filters', function () {
    expect(FilterBuilder::build([]))->toBe('');
});

it('joins scalar, numeric, list and range filters', function () {
    $filter = FilterBuilder::build([
        'section' => 'blogPostings',
        'year' => 2024,
        'categories' => ['faith', 'youth'],
        'postDate' => ['>=' => 100, '<=' => 200],
    ]);

    expect($filter)->toBe('section:=`blogPostings` && year:=2024 && categories:=[`faith`,`youth`] && postDate:>=100 && postDate:<=200');
});

it('skips null and empty values', function () {
    expect(FilterBuilder::build(['section' => null, 'year' => '', 'categories' => [], 'type' => 'news']))
        ->toBe('type:=`news`');
});

it('escapes backticks in values', function () {
    expect(FilterBuilder::build(['title' => 'a`b']))->toBe('title:=`ab`');
});

it('passes raw strings through', function () {
    expect(FilterBuilder::build(['raw' => 'year:>2000']))->toBe('year:>2000');
});

it('rejects unsafe field names', function () {
    FilterBuilder::build(['bad field' => 'x']);
})->throws(InvalidArgumentException::class);

it('treats booleans as booleans', function () {
    expect(FilterBuilder::build(['featured' => true]))->toBe('featured:=true');
});
