<?php

namespace reusser\typesense\controllers;

use Craft;
use craft\web\Controller;
use reusser\typesense\Plugin;
use yii\web\Response;

/**
 * Receives the beacon from the typesense/track partial. A beacon rather than logging during render, so pages
 * Blitz serves from cache still count.
 */
class SearchesController extends Controller
{
    protected array|int|bool $allowAnonymous = ['track'];

    public $enableCsrfValidation = false;

    public function actionTrack(): Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $handle = (string) $this->request->getBodyParam('index');

        if ($plugin->getSettings()->analytics && isset($plugin->indexes->all()[$handle])) {
            $plugin->analytics->log(
                $handle,
                (int) Craft::$app->getSites()->getCurrentSite()->id,
                (string) $this->request->getBodyParam('q'),
                (int) $this->request->getBodyParam('found'),
            );
        }

        $this->response->setStatusCode(204);

        return $this->response;
    }
}
