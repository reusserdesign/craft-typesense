<?php

use reusser\typesense\support\DocumentBuilder;
use reusser\typesense\support\ElementText;

it('adds id, elementId and siteId', function () {
    $doc = DocumentBuilder::build(['title' => 'Hello'], 12, 1);

    expect($doc)->toBe(['title' => 'Hello', 'id' => '12-1', 'elementId' => 12, 'siteId' => 1]);
});

it('returns null when transformer opts out', function ($value) {
    expect(DocumentBuilder::build($value, 12, 1))->toBeNull();
})->with([[false], [null]]);

it('builds stable ids', function () {
    expect(DocumentBuilder::id(5, 2))->toBe('5-2');
});

it('does not glue words across block tags', function () {
    expect(ElementText::clean('<p>creation.</p><p>Light &amp; <b>dark</b></p>'))
        ->toBe('creation. Light & dark');
});
