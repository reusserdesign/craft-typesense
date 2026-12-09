<?php

use reusser\search\support\FilterParts;

it('parses filters into field, operator, value parts', function () {
    expect(FilterParts::parse([
        'section' => 'news',
        'language' => ['en', 'es'],
        'postDate' => ['>=' => 1, '<' => 2],
        'empty' => '',
        'none' => null,
        'raw' => 'x = 1',
    ]))->toBe([
        ['section', '=', 'news'],
        ['language', 'in', ['en', 'es']],
        ['postDate', '>=', 1],
        ['postDate', '<', 2],
    ])->and(FilterParts::raw(['raw' => 'x = 1']))->toBe('x = 1');
});

it('rejects bad fields and operators', function () {
    expect(fn () => FilterParts::parse(['a b' => 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => FilterParts::parse(['a' => ['~' => 1]]))->toThrow(InvalidArgumentException::class);
});
