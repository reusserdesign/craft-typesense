<?php

namespace reusser\search\controllers;

use Craft;
use craft\elements\Entry;
use craft\helpers\Cp;
use craft\web\Controller;
use reusser\search\models\IndexDefinition;
use reusser\search\Plugin;
use reusser\search\support\RuleRows;
use Throwable;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * CP pages for editing synonyms and pins. Each save pushes the index's rules to the search engine straight away.
 */
class RulesController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission(Plugin::PERMISSION_RULES);

        return parent::beforeAction($action);
    }

    public function actionIndex(?string $index = null): Response
    {
        $indexes = Plugin::getInstance()->indexes->all();
        if (!$indexes) {
            throw new NotFoundHttpException('No search indexes configured.');
        }

        $def = $index ? $this->_index($index) : reset($indexes);
        $store = Plugin::getInstance()->ruleStore;
        $query = trim((string) $this->request->getQueryParam('q'));

        return $this->renderTemplate('site-search/_rules/index', [
            'query' => $query,
            'siteParam' => $this->request->getQueryParam('site'),
            'test' => $query !== '' ? $this->_test($def, $query) : null,
            'def' => $def,
            'indexes' => $indexes,
            'synonyms' => $store->all($def->handle, 'synonym'),
            'pins' => $store->all($def->handle, 'pin'),
            'pinsSupported' => Plugin::getInstance()->indexer->engine()->capabilities()->pins,
            'redirects' => $store->all($def->handle, 'redirect'),
            'configRedirects' => $def->redirects,
            'configSynonyms' => $def->synonyms,
            'configPins' => $def->pins,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $rule  the submitted rule after a failed save
     */
    public function actionEdit(string $index, string $type, ?int $id = null, ?array $rule = null): Response
    {
        $def = $this->_index($index);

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

        return $this->renderTemplate('site-search/_rules/edit', [
            'def' => $def,
            'rule' => $rule,
            'errors' => $rule['errors'] ?? [],
            'pinned' => $this->_entries($rule['pinIds'] ?? []),
            'hidden' => $this->_entries($rule['hideIds'] ?? []),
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
        try {
            Plugin::getInstance()->sync->syncRules($def);
            $this->setSuccessFlash($message);
        } catch (Throwable $e) {
            Craft::warning('Search rule sync failed: ' . $e->getMessage(), __METHOD__);
            $this->setFailFlash($message . ' ' . Craft::t('app', 'The search engine couldn’t be reached, so it applies after the next rebuild.'));
        }

        return $this->redirect('site-search/rules/' . $def->handle . ($type ? '#' . $type . 's' : ''));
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
