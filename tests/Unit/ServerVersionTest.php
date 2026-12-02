<?php

use reusser\typesense\support\ServerVersion;

it('uses synonym and curation sets from Typesense 30', function (string $version, bool $sets) {
    expect(ServerVersion::usesSets($version))->toBe($sets);
})->with([
    ['29.0', false],
    ['28.0', false],
    ['0.25.2', false],
    ['30.0', true],
    ['30.1', true],
    ['31.0.rc1', true],
    ['v30.0', true],
    ['nightly', true],
    ['', true],
]);

it('names one synonym and one curation set per collection', function () {
    expect(ServerVersion::setName('local_content_123_abc', 'synonyms'))->toBe('local_content_123_abc_synonyms')
        ->and(ServerVersion::setName('local_content_123_abc', 'overrides'))->toBe('local_content_123_abc_curations');
});

it('maps each rule type to its collection schema key', function () {
    expect(ServerVersion::schemaKey('synonyms'))->toBe('synonym_sets')
        ->and(ServerVersion::schemaKey('overrides'))->toBe('curation_sets');
});
