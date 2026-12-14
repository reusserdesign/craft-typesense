<?php

use reusser\search\models\Settings;

it('reads the CA cert path for each cluster engine', function (string $engine) {
    $settings = new Settings();
    $settings->{$engine . 'CaCert'} = '/certs/' . $engine . '.crt';

    expect($settings->clusterConnection($engine)['caCert'])->toBe('/certs/' . $engine . '.crt');
})->with(['opensearch', 'elasticsearch']);

it('defaults the CA cert to the engine env var', function () {
    expect((new Settings())->elasticsearchCaCert)->toBe('$ELASTICSEARCH_CA_CERT')
        ->and((new Settings())->opensearchCaCert)->toBe('$OPENSEARCH_CA_CERT');
});
