<?php

use reusser\search\support\RuleTypes;

it('maps URL slugs to rule types and back', function () {
    expect(RuleTypes::fromSlug('promoted'))->toBe('pin')
        ->and(RuleTypes::fromSlug('similar-words'))->toBe('synonym')
        ->and(RuleTypes::fromSlug('redirects'))->toBe('redirect')
        ->and(RuleTypes::fromSlug('pins'))->toBeNull()
        ->and(RuleTypes::slug('pin'))->toBe('promoted')
        ->and(RuleTypes::slug('synonym'))->toBe('similar-words');
});

it('has plain labels for each type', function () {
    expect(RuleTypes::label('pin'))->toBe('Promoted results')
        ->and(RuleTypes::singular('synonym'))->toBe('similar words')
        ->and(RuleTypes::label('redirect'))->toBe('Redirects');
});

it('lists types in nav order', function () {
    expect(RuleTypes::TYPES)->toBe(['pin', 'synonym', 'redirect', 'suggest']);
});

it('has a suggested searches type', function () {
    expect(RuleTypes::fromSlug('suggested-searches'))->toBe('suggest')
        ->and(RuleTypes::slug('suggest'))->toBe('suggested-searches')
        ->and(RuleTypes::label('suggest'))->toBe('Suggested searches')
        ->and(RuleTypes::singular('suggest'))->toBe('suggested search');
});
