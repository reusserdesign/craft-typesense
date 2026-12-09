<?php

namespace reusser\search\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use reusser\search\Plugin;
use reusser\search\support\ClickStats;
use reusser\search\support\CpNav;
use reusser\search\support\IndexStatus;
use reusser\search\support\SearchSummary;
use Throwable;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The Site Search CP section: overview, index health, analytics and settings. Rules live in RulesController.
 */
class CpController extends Controller
{
    public function beforeAction($action): bool
    {
        // Action URLs (actions/site-search/cp/…) aren't CP requests, but still need a logged-in user with the permission
        if ($action->id !== 'test-connection') {
            $this->requireCpRequest();
        }
        if ($action->id !== 'legacy') {
            $this->requirePermission(Plugin::PERMISSION_MANAGE);
        }

        return parent::beforeAction($action);
    }

    public function actionOverview(): Response
    {
        $plugin = Plugin::getInstance();
        $analytics = $plugin->getSettings()->analytics;
        $withClicks = $analytics ? $plugin->analytics->withClicks(30, 1000) : [];

        return $this->renderTemplate('site-search/_cp/overview', $this->_status() + [
            'analytics' => $analytics,
            'summary' => SearchSummary::totals($withClicks),
            'zeroSearches' => $analytics ? $plugin->analytics->top(30, 5, zeroOnly: true) : [],
            'unclicked' => array_slice(ClickStats::unclicked($withClicks), 0, 5),
            'canEditRules' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_RULES),
        ]);
    }

    public function actionIndexes(): Response
    {
        return $this->renderTemplate('site-search/_cp/indexes', $this->_status());
    }

    public function actionTerms(): Response
    {
        $plugin = Plugin::getInstance();
        $days = SearchSummary::days($this->request->getQueryParam('days'));
        $view = $this->request->getQueryParam('view');
        $view = in_array($view, ['zero', 'unclicked'], true) ? $view : 'all';
        $withClicks = $plugin->analytics->withClicks($days, 1000);
        $zero = $plugin->analytics->top($days, 100, zeroOnly: true);
        $unclicked = ClickStats::unclicked($withClicks);

        return $this->renderTemplate('site-search/_cp/terms', [
            'enabled' => $plugin->getSettings()->analytics,
            'days' => $days,
            'ranges' => SearchSummary::RANGES,
            'termView' => $view,
            'counts' => ['all' => count($withClicks), 'zero' => count($zero), 'unclicked' => count($unclicked)],
            'rows' => array_slice(match ($view) {
                'zero' => $zero,
                'unclicked' => $unclicked,
                default => $withClicks,
            }, 0, 100),
            'canEditRules' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_RULES),
        ]);
    }

    /**
     * Pre-2.1 URLs: send them to the page that replaced them.
     */
    public function actionLegacy(): Response
    {
        $url = CpNav::legacyRedirect(
            (string) preg_replace('#^.*?(site-search/)#', '$1', $this->request->getPathInfo()),
            array_keys(Plugin::getInstance()->indexes->all()),
        ) ?? throw new NotFoundHttpException('Page not found.');

        return $this->redirect(UrlHelper::cpUrl($url));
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
            return $this->asFailure('Couldn’t connect: ' . $e->getMessage());
        }

        return $this->asSuccess(trim('Connected to ' . $engine->handle() . ' ' . ($version ?? '')) . '. Search is reachable.');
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
