<?php

it('requires guzzle, which the OpenSearch engine uses directly', function () {
    $composer = json_decode(file_get_contents(__DIR__ . '/../../composer.json'), true);

    expect($composer['require'])->toHaveKey('guzzlehttp/guzzle');
});
