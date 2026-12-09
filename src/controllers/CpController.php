<?php

namespace reusser\search\controllers;

use Craft;
use craft\web\Controller;
use reusser\search\Plugin;
use reusser\search\support\ClickStats;
use reusser\search\support\IndexStatus;
use reusser\search\support\SearchSummary;
use Throwable;
use yii\web\Response;

/**
 * The Site Search CP section: overview, index health, analytics and settings. Rules live in RulesController.
 */
class CpController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE);

        return parent::beforeAction($action);
    }

    public function actionOverview(): Response
    {
        $plugin = Plugin::getInstance();
        $status = $this->_status();
        $analytics = $plugin->getSettings()->analytics;

        return $this->renderTemplate('site-search/_cp/overview', $status + [
            'analytics' => $analytics,
            'summary' => $analytics ? SearchSummary::totals($plugin->analytics->withClicks(30, 1000)) : null,
            'zeroSearches' => $analytics ? $plugin->analytics->top(30, 5, zeroOnly: true) : [],
            'canEditRules' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_RULES),
        ]);
    }

    public function actionIndexes(): Response
    {
        return $this->renderTemplate('site-search/_cp/indexes', $this->_status());
    }

    public function actionAnalytics(): Response
    {
        $plugin = Plugin::getInstance();
        $days = SearchSummary::days($this->request->getQueryParam('days'));
        $withClicks = $plugin->analytics->withClicks($days, 1000);

        return $this->renderTemplate('site-search/_cp/analytics', [
            'enabled' => $plugin->getSettings()->analytics,
            'days' => $days,
            'ranges' => SearchSummary::RANGES,
            'summary' => SearchSummary::totals($withClicks),
            'topSearches' => array_slice($withClicks, 0, 50),
            'zeroSearches' => $plugin->analytics->top($days, 50, zeroOnly: true),
            'unclicked' => array_slice(ClickStats::unclicked($withClicks), 0, 50),
            'canEditRules' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_RULES),
        ]);
    }

    public function actionSettings(): Response
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();

        return $this->renderTemplate('site-search/_cp/settings', [
            'settings' => $settings,
            'engineHandle' => $settings->engineHandle(),
            'env' => $settings->envStatus(),
            'prefix' => $settings->prefix(),
            'indexes' => $plugin->indexes->all(),
        ]);
    }

    public function actionTestConnection(): Response
    {
        $this->requirePostRequest();

        try {
            $engine = Plugin::getInstance()->indexer->engine();
            $version = $engine->version();
            $engine->documentCounts();
        } catch (Throwable $e) {
            return $this->asFailure('Can’t reach the search engine: ' . $e->getMessage());
        }

        return $this->asSuccess(trim('Connected to ' . $engine->handle() . ' ' . ($version ?? '')) . '.');
    }

    /**
     * @return array{engine: string, error: string|null, rows: array<int, array<string, mixed>>}
     */
    private function _status(): array
    {
        $plugin = Plugin::getInstance();
        $rows = [];
        $error = null;
        $engineLabel = $plugin->getSettings()->engineHandle();

        try {
            $engine = $plugin->indexer->engine();
            $engineLabel = trim($engine->handle() . ' ' . ($engine->version() ?? ''));
            $counts = $engine->documentCounts();

            foreach ($plugin->indexes->all() as $def) {
                $alias = $plugin->indexer->collectionName($def);
                $collection = $engine->resolve($alias);
                $rows[] = IndexStatus::row(
                    $def->handle,
                    $alias,
                    $collection,
                    $collection ? ($counts[$collection] ?? 0) : null,
                    $def->query()->count(),
                    $collection ? $plugin->sync->drift($def) : null,
                );
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        return ['engine' => $engineLabel, 'error' => $error, 'rows' => $rows];
    }
}
