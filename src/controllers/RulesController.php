<?php

namespace reusser\search\controllers;

use Craft;
use craft\elements\Entry;
use craft\helpers\Cp;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use reusser\search\models\IndexDefinition;
use reusser\search\Plugin;
use reusser\search\support\RuleRows;
use reusser\search\support\RuleTypes;
use Throwable;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * CP pages for promoted results, similar words and redirects, and the search tester. Each save pushes the index's rules to the search engine straight away.
 */
class RulesController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission(Plugin::PERMISSION_RULES);

        return parent::beforeAction($action);
    }

    public function actionIndex(string $slug): Response
    {
        $type = RuleTypes::fromSlug($slug) ?? throw new NotFoundHttpException('Page not found.');
        $def = $this->_requestedIndex();
        $store = Plugin::getInstance()->ruleStore;
        $config = match ($type) {
            'pin' => $def->pins,
            'synonym' => $def->synonyms,
            'redirect' => $def->redirects,
            default => [],
        };

        return $this->renderTemplate('site-search/_cp/rules/list', [
            'type' => $type,
            'slug' => $slug,
            'def' => $def,
            'indexes' => Plugin::getInstance()->indexes->all(),
            'rows' => $store->all($def->handle, $type),
            'config' => $config,
            'pinsSupported' => $type !== 'pin' || $this->_pinsSupported(),
        ]);
    }

    public function actionTest(): Response
    {
        $def = $this->_requestedIndex();
        $query = trim((string) $this->request->getQueryParam('q'));

        return $this->renderTemplate('site-search/_cp/test', [
            'def' => $def,
            'indexes' => Plugin::getInstance()->indexes->all(),
            'query' => $query,
            'test' => $query !== '' ? $this->_test($def, $query) : null,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $rule  the submitted rule after a failed save
     */
    public function actionEdit(string $slug, ?int $id = null, ?array $rule = null): Response
    {
        $type = RuleTypes::fromSlug($slug) ?? throw new NotFoundHttpException('Page not found.');

        if ($rule === null) {
            $prefill = trim((string) $this->request->getQueryParam('query'));
            $rule = $id ? Plugin::getInstance()->ruleStore->find($id) : [
                'type' => $type,
                // A pin needs the query itself; a synonym starts from it as its first word
                'query' => $type !== 'synonym' ? $prefill : null,
                'words' => $type === 'synonym' && $prefill !== '' ? [$prefill] : [],
                'pinIds' => [],
                'hideIds' => [],
            ];
        }
        if (!$rule || $rule['type'] !== $type) {
            throw new NotFoundHttpException('Rule not found.');
        }
        $def = isset($rule['indexHandle']) ? $this->_index($rule['indexHandle']) : $this->_requestedIndex();

        return $this->renderTemplate('site-search/_rules/edit', [
            'def' => $def,
            'slug' => $slug,
            'rule' => $rule,
            'errors' => $rule['errors'] ?? [],
            'pinned' => $this->_entries($rule['pinIds'] ?? []),
            'hidden' => $this->_entries($rule['hideIds'] ?? []),
            'pinsSupported' => $type !== 'pin' || $this->_pinsSupported(),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $def = $this->_index((string) $this->request->getRequiredBodyParam('index'));
        $type = (string) $this->request->getRequiredBodyParam('type');
        $id = (int) $this->request->getBodyParam('id') ?: null;

        if ($id && !Plugin::getInstance()->ruleStore->find($id)) {
            throw new NotFoundHttpException('Rule not found.');
        }

        $rule = [
            'id' => $id,
            'indexHandle' => $def->handle,
            'type' => $type,
            'query' => (string) $this->request->getBodyParam('query'),
            'words' => RuleRows::words((string) $this->request->getBodyParam('words')),
            'pinIds' => array_filter((array) $this->request->getBodyParam('pinIds')),
            'hideIds' => array_filter((array) $this->request->getBodyParam('hideIds')),
        ];

        $errors = Plugin::getInstance()->ruleStore->save($rule);
        if ($errors) {
            $this->setFailFlash(Craft::t('app', 'Couldn’t save rule.'));
            Craft::$app->getUrlManager()->setRouteParams(['rule' => $rule + ['errors' => $errors]]);

            return null;
        }

        return $this->_pushed($def, Craft::t('app', 'Rule saved.'), $type);
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $id = (int) $this->request->getRequiredBodyParam('id');
        $rule = Plugin::getInstance()->ruleStore->find($id) ?? throw new NotFoundHttpException('Rule not found.');
        $def = $this->_index($rule['indexHandle']);

        Plugin::getInstance()->ruleStore->delete($id);

        return $this->_pushed($def, Craft::t('app', 'Rule deleted.'), $rule['type']);
    }

    /**
     * The live top 20 for a query on the CP's selected site, plus which rules it sets off.
     *
     * @return array<string, mixed>
     */
    private function _test(IndexDefinition $def, string $query): array
    {
        $site = Cp::requestedSite() ?? Craft::$app->getSites()->getPrimarySite();
        $result = Plugin::getInstance()->search->search($def, $query, ['perPage' => 20, 'siteId' => (int) $site->id]);
        $rules = RuleRows::merge(
            ['synonyms' => $def->synonyms, 'pins' => $def->pins, 'redirects' => $def->redirects],
            Plugin::getInstance()->ruleStore->config($def->handle),
        );

        return [
            'site' => $site,
            'result' => $result,
            'matched' => RuleRows::matching($rules, $query),
            'redirect' => RuleRows::redirectFor($rules, $query),
        ];
    }

    private function _pushed(IndexDefinition $def, string $message, ?string $type = null): Response
    {
        // Suggestions are read straight from the database, so there's nothing to push
        if ($type === 'suggest') {
            $this->setSuccessFlash($message);
        } else {
            $this->_syncRules($def, $message);
        }

        $url = 'site-search/' . RuleTypes::slug($type ?? 'pin');

        return $this->redirect(count(Plugin::getInstance()->indexes->all()) > 1 ? UrlHelper::cpUrl($url, ['index' => $def->handle]) : $url);
    }

    private function _syncRules(IndexDefinition $def, string $message): void
    {
        try {
            Plugin::getInstance()->sync->syncRules($def);
            $this->setSuccessFlash($message);
        } catch (Throwable $e) {
            Craft::warning('Search rule sync failed: ' . $e->getMessage(), __METHOD__);
            $this->setFailFlash($message . ' ' . Craft::t('app', 'The search engine couldn’t be reached, so it applies after the next rebuild.'));
        }
    }

    /**
     * The index picked with ?index=, or the first one.
     */
    private function _requestedIndex(): IndexDefinition
    {
        $indexes = Plugin::getInstance()->indexes->all();
        if (!$indexes) {
            throw new NotFoundHttpException('No search indexes configured.');
        }
        $handle = $this->request->getQueryParam('index');

        return is_string($handle) && isset($indexes[$handle]) ? $indexes[$handle] : reset($indexes);
    }

    private function _pinsSupported(): bool
    {
        try {
            return Plugin::getInstance()->indexer->engine()->capabilities()->pins;
        } catch (Throwable) {
            return true;
        }
    }

    private function _index(string $handle): IndexDefinition
    {
        return Plugin::getInstance()->indexes->all()[$handle] ?? throw new NotFoundHttpException('Index not found.');
    }

    /**
     * @param  int[]  $ids
     * @return Entry[]
     */
    private function _entries(array $ids): array
    {
        return $ids ? Entry::find()->id($ids)->fixedOrder()->status(null)->site('*')->unique()->all() : [];
    }
}
