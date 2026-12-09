<?php

namespace reusser\typesense;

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
use reusser\typesense\engines\Engines;
use reusser\typesense\events\RegisterEnginesEvent;
use reusser\typesense\models\Settings;
use reusser\typesense\services\Analytics;
use reusser\typesense\services\Indexer;
use reusser\typesense\services\Indexes;
use reusser\typesense\services\RuleStore;
use reusser\typesense\services\Search;
use reusser\typesense\services\Sync;
use reusser\typesense\utilities\TypesenseUtility;
use reusser\typesense\variables\TypesenseVariable;
use yii\base\Event;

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

    public const PERMISSION_RULES = 'typesense-manageRules';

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
            $this->controllerNamespace = 'reusser\\typesense\\console\\controllers';
        }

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
        if (!$user->checkPermission(self::PERMISSION_RULES)) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['label'] = Craft::t('app', 'Search rules');
        $item['icon'] = 'magnifying-glass';

        return $item;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings;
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
                    'heading' => 'Typesense',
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
                $event->rules['typesense'] = 'typesense/rules/index';
                $event->rules['typesense/<index:[a-zA-Z][a-zA-Z0-9_]*>'] = 'typesense/rules/index';
                $event->rules['typesense/<index:[a-zA-Z][a-zA-Z0-9_]*>/<type:synonym|pin|redirect>/new'] = 'typesense/rules/edit';
                $event->rules['typesense/<index:[a-zA-Z][a-zA-Z0-9_]*>/<type:synonym|pin|redirect>/<id:\d+>'] = 'typesense/rules/edit';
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
                $variable->set('typesense', TypesenseVariable::class);
            },
        );
    }

    private function _registerUtility(): void
    {
        Event::on(
            Utilities::class,
            Utilities::EVENT_REGISTER_UTILITIES,
            function (RegisterComponentTypesEvent $event) {
                $event->types[] = TypesenseUtility::class;
            },
        );

        // Front-end partials: include('typesense/filters', {...}). A site template at templates/typesense/ overrides it.
        Event::on(
            View::class,
            View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS,
            function (RegisterTemplateRootsEvent $event) {
                $event->roots['typesense'] = __DIR__ . '/templates/site';
            },
        );
    }
}
