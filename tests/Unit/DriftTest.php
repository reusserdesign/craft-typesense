<?php

use reusser\typesense\support\Drift;

it('reports nothing when the index matches', function () {
    $drift = Drift::compare(['1-1', '2-1'], ['2-1', '1-1']);

    expect($drift->missing)->toBe([])
        ->and($drift->stale)->toBe([])
        ->and($drift->inSync())->toBeTrue();
});

it('finds documents Craft expects but the index lacks', function () {
    $drift = Drift::compare(['1-1', '2-1', '3-2'], ['1-1']);

    expect($drift->missing)->toBe(['2-1', '3-2'])
        ->and($drift->stale)->toBe([])
        ->and($drift->inSync())->toBeFalse();
});

it('finds documents in the index that no longer belong', function () {
    $drift = Drift::compare(['1-1'], ['1-1', '9-1', '9-2']);

    expect($drift->stale)->toBe(['9-1', '9-2'])
        ->and($drift->missing)->toBe([]);
});

it('ignores duplicate ids', function () {
    $drift = Drift::compare(['1-1', '1-1'], ['2-1', '2-1']);

    expect($drift->missing)->toBe(['1-1'])
        ->and($drift->stale)->toBe(['2-1']);
});

it('lists the element ids to re-sync, once each', function () {
    $drift = Drift::compare(['1-1', '1-2', '2-1'], ['5-1', 'junk']);

    expect($drift->elementIds())->toBe([1, 2, 5]);
});

it('caps the sample it shows', function () {
    $drift = Drift::compare(array_map(fn ($i) => "$i-1", range(1, 30)), []);

    expect($drift->sample(5))->toBe(['1-1', '2-1', '3-1', '4-1', '5-1']);
});
