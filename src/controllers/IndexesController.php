<?php

namespace reusser\typesense\controllers;

use Craft;
use craft\web\Controller;
use reusser\typesense\Plugin;
use yii\web\Response;

class IndexesController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requirePermission('utility:typesense');

        return parent::beforeAction($action);
    }

    public function actionRebuild(): Response
    {
        $this->requirePostRequest();
        $handle = $this->request->getBodyParam('handle') ?: null;

        Plugin::getInstance()->sync->queueRebuild($handle);

        return $this->asSuccess(Craft::t('app', 'Rebuild queued.'));
    }

    public function actionRepair(): Response
    {
        $this->requirePostRequest();
        $handle = (string) $this->request->getRequiredBodyParam('handle');
        Plugin::getInstance()->indexes->get($handle);

        Plugin::getInstance()->sync->queueRepair($handle);

        return $this->asSuccess(Craft::t('app', 'Repair queued.'));
    }
}
