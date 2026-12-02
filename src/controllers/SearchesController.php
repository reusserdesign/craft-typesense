<?php

namespace reusser\typesense\controllers;

use Craft;
use craft\web\Controller;
use reusser\typesense\Plugin;
use reusser\typesense\support\QueryLog;
use yii\web\Response;

/**
 * Receives the beacon from the typesense/track partial. A beacon rather than logging during render, so pages
 * Blitz serves from cache still count.
 */
class SearchesController extends Controller
{
    protected array|int|bool $allowAnonymous = ['track', 'click'];

    public $enableCsrfValidation = false;

    public function actionTrack(): Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        // Only what the server signed when it rendered the results; the client can't pick the query or count
        $search = QueryLog::verify((string) $this->request->getBodyParam('token'), Craft::$app->getConfig()->getGeneral()->securityKey);

        if ($search !== null && $plugin->getSettings()->analytics && isset($plugin->indexes->all()[$search['index']])) {
            $plugin->analytics->log(
                $search['index'],
                (int) Craft::$app->getSites()->getCurrentSite()->id,
                $search['q'],
                $search['found'],
            );
        }

        $this->response->setStatusCode(204);

        return $this->response;
    }

    public function actionClick(): Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $click = QueryLog::verifyClick((string) $this->request->getBodyParam('token'), Craft::$app->getConfig()->getGeneral()->securityKey);

        if ($click !== null && $plugin->getSettings()->analytics && isset($plugin->indexes->all()[$click['index']])) {
            $plugin->analytics->logClick(
                $click['index'],
                (int) Craft::$app->getSites()->getCurrentSite()->id,
                $click['q'],
                $click['elementId'],
                $click['position'],
            );
        }

        $this->response->setStatusCode(204);

        return $this->response;
    }
}
