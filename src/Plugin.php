<?php

namespace reusser\search;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\BulkOpEvent;
use craft\events\ElementEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterTemplateRootsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\Elements;
use craft\services\Gc;
use craft\services\UserPermissions;
use craft\services\Utilities;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use reusser\search\engines\Engines;
use reusser\search\events\RegisterEnginesEvent;
use reusser\search\models\Settings;
use reusser\search\services\Analytics;
use reusser\search\services\Indexer;
use reusser\search\services\Indexes;
use reusser\search\services\RuleStore;
use reusser\search\services\Search;
use reusser\search\services\Sync;
use reusser\search\utilities\SearchUtility;
use reusser\search\variables\SearchVariable;
use yii\base\Event;
use yii\base\Module;

/**
 * @property-read Indexes $indexes
 * @property-read Analytics $analytics
 * @property-read Indexer $indexer
 * @property-read RuleStore $ruleStore
 * @property-read Sync $sync
 * @property-read Search $search
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.4.0';

    public bool $hasCpSettings = false;

    public bool $hasCpSection = true;

    /** Kept from the plugin's Typesense days so existing user permissions still apply. */
    /** Same as the utility permission, so existing grants carry over. */
    public const PERMISSION_MANAGE = 'utility:site-search';

    public const PERMISSION_RULES = 'typesense-manageRules';

    /** The plugin's handle before it supported other engines; its Twig variable, partials and commands still work. */
    public const LEGACY_HANDLE = 'typesense';

    /** Lets other packages add search engines; see RegisterEnginesEvent. */
    public const EVENT_REGISTER_ENGINES = 'registerEngines';

    /**
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        return [
            'components' => [
                'indexes' => Indexes::class,
                'analytics' => Analytics::class,
                'ruleStore' => RuleStore::class,
                'sync' => Sync::class,
                'search' => Search::class,
                'indexer' => function () {
                    $settings = self::getInstance()->getSettings();

                    $event = new RegisterEnginesEvent(['engines' => Engines::defaults()]);
                    Event::trigger(self::class, self::EVENT_REGISTER_ENGINES, $event);

                    return new Indexer(
                        Engines::make($settings->engineHandle(), $settings, $event->engines),
                        $settings->prefix(),
                        $settings->batchSize,
                    );
                },
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerNamespace = 'reusser\\search\\console\\controllers';
            // Deprecated: `php craft typesense/index/...`
            Craft::$app->setModule(self::LEGACY_HANDLE, [
                'class' => Module::class,
                'controllerNamespace' => $this->controllerNamespace,
            ]);
        }

        $this->_loadLegacyConfig();

        $this->_registerElementEvents();
        $this->_registerVariable();
        $this->_registerUtility();
        $this->_registerGc();
        $this->_registerCp();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCpNavItem(): ?array
    {
        $user = Craft::$app->getUser();
        $canRules = $user->checkPermission(self::PERMISSION_RULES);
        $canManage = $user->checkPermission(self::PERMISSION_MANAGE);
        if (!$canRules && !$canManage) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['label'] = Craft::t('app', 'Site Search');
        $item['icon'] = 'magnifying-glass';
        $item['subnav'] = array_filter([
            'overview' => $canManage ? ['label' => 'Overview', 'url' => 'site-search'] : null,
            'indexes' => $canManage ? ['label' => 'Indexes', 'url' => 'site-search/indexes'] : null,
            'rules' => $canRules ? ['label' => 'Rules', 'url' => 'site-search/rules'] : null,
            'analytics' => $canManage && $this->getSettings()->analytics ? ['label' => 'Analytics', 'url' => 'site-search/analytics'] : null,
            'settings' => $canManage ? ['label' => 'Settings', 'url' => 'site-search/settings'] : null,
        ]);
        if (!$canManage) {
            $item['url'] = 'site-search/rules';
        }

        return $item;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings;
    }

    /**
     * Sites that still have config/typesense.php and no config/site-search.php keep working.
     */
    private function _loadLegacyConfig(): void
    {
        $config = Craft::$app->getConfig();
        if (is_file($config->getConfigFilePath($this->handle)) || !is_file($config->getConfigFilePath(self::LEGACY_HANDLE))) {
            return;
        }

        $legacy = $config->getConfigFromFile(self::LEGACY_HANDLE);
        if (is_array($legacy) && $legacy !== []) {
            $this->getSettings()->setAttributes($legacy, false);
            Craft::$app->getDeprecator()->log('config/typesense.php', 'Rename config/typesense.php to config/site-search.php.');
        }
    }

    private function _registerElementEvents(): void
    {
        $handler = fn (ElementEvent $event) => $this->sync->onElementChanged($event->element);

        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $handler);
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, $handler);
        Event::on(Elements::class, Elements::EVENT_AFTER_RESTORE_ELEMENT, $handler);
        Event::on(Elements::class, Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI, $handler);

        Event::on(
            Elements::class,
            Elements::EVENT_AFTER_BULK_OP,
            fn (BulkOpEvent $event) => $this->sync->onBulkOpFinished($event->key),
        );
    }

    private function _registerCp(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function (RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => 'Site Search',
                    'permissions' => [
                        self::PERMISSION_RULES => ['label' => 'Manage search synonyms and pins'],
                    ],
                ];
            },
        );

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                $index = '<index:[a-zA-Z][a-zA-Z0-9_]*>';
                $event->rules['site-search'] = 'site-search/cp/overview';
                $event->rules['site-search/indexes'] = 'site-search/cp/indexes';
                $event->rules['site-search/analytics'] = 'site-search/cp/analytics';
                $event->rules['site-search/settings'] = 'site-search/cp/settings';
                $event->rules['site-search/rules'] = 'site-search/rules/index';
                $event->rules["site-search/rules/$index"] = 'site-search/rules/index';
                $event->rules["site-search/rules/$index/<type:synonym|pin|redirect>/new"] = 'site-search/rules/edit';
                $event->rules["site-search/rules/$index/<type:synonym|pin|redirect>/<id:\\d+>"] = 'site-search/rules/edit';
                // Pre-2.1 rule URLs
                $event->rules["site-search/$index"] = 'site-search/rules/index';
                $event->rules["site-search/$index/<type:synonym|pin|redirect>/new"] = 'site-search/rules/edit';
                $event->rules["site-search/$index/<type:synonym|pin|redirect>/<id:\\d+>"] = 'site-search/rules/edit';
            },
        );
    }

    private function _registerGc(): void
    {
        Event::on(Gc::class, Gc::EVENT_RUN, function () {
            $this->analytics->prune($this->getSettings()->analyticsRetentionDays);
        });
    }

    private function _registerVariable(): void
    {
        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            function (Event $event) {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('siteSearch', SearchVariable::class);
                // Deprecated: craft.typesense
                $variable->set(self::LEGACY_HANDLE, SearchVariable::class);
            },
        );
    }

    private function _registerUtility(): void
    {
        Event::on(
            Utilities::class,
            Utilities::EVENT_REGISTER_UTILITIES,
            function (RegisterComponentTypesEvent $event) {
                $event->types[] = SearchUtility::class;
            },
        );

        // Front-end partials: include('site-search/filters', {...}). A site template at templates/site-search/ overrides it.
        // The old typesense/ root still works.
        Event::on(
            View::class,
            View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS,
            function (RegisterTemplateRootsEvent $event) {
                $event->roots['site-search'] = __DIR__ . '/templates/site';
                $event->roots[self::LEGACY_HANDLE] = __DIR__ . '/templates/site';
            },
        );
    }
}
