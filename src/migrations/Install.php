<?php

namespace reusser\search\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\services\ProjectConfig;
use reusser\search\Plugin;

class Install extends Migration
{
    public const SEARCHES = '{{%sitesearch_searches}}';

    public const RULES = '{{%sitesearch_rules}}';

    public const CLICKS = '{{%sitesearch_clicks}}';

    /** Tables from when this plugin was installed as `typesense`. */
    private const LEGACY_TABLES = [
        '{{%typesense_searches}}' => self::SEARCHES,
        '{{%typesense_rules}}' => self::RULES,
        '{{%typesense_clicks}}' => self::CLICKS,
    ];

    public function safeUp(): bool
    {
        $this->adoptLegacyInstall();

        $this->createSearchesTable();
        $this->createRulesTable();
        $this->createClicksTable();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::CLICKS);
        $this->dropTableIfExists(self::RULES);
        $this->dropTableIfExists(self::SEARCHES);

        return true;
    }

    /**
     * Takes over a site that had the plugin installed as `typesense`: keeps its logged searches, clicks and
     * rules, and removes the old plugin record so Craft stops reporting it missing.
     */
    public function adoptLegacyInstall(): void
    {
        foreach (self::LEGACY_TABLES as $old => $new) {
            if ($this->db->tableExists($old) && !$this->db->tableExists($new)) {
                $this->renameTable($old, $new);
            }
        }

        $legacy = Plugin::LEGACY_HANDLE;
        if (!(new Query)->from(Table::PLUGINS)->where(['handle' => $legacy])->exists($this->db)) {
            return;
        }

        Db::delete(Table::PLUGINS, ['handle' => $legacy], db: $this->db);
        Db::delete(Table::MIGRATIONS, ['track' => "plugin:$legacy"], db: $this->db);

        $projectConfig = Craft::$app->getProjectConfig();
        if ($projectConfig->get(ProjectConfig::PATH_PLUGINS . '.' . $legacy, true) !== null) {
            $projectConfig->remove(ProjectConfig::PATH_PLUGINS . '.' . $legacy, 'Replaced by the site-search plugin');
        }
    }

    public function createSearchesTable(): void
    {
        if ($this->db->tableExists(self::SEARCHES)) {
            return;
        }

        $this->createTable(self::SEARCHES, [
            'id' => $this->primaryKey(),
            'indexHandle' => $this->string(64)->notNull(),
            'siteId' => $this->integer()->notNull(),
            'query' => $this->string(100)->notNull(),
            'found' => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
        ]);
        $this->createIndex(null, self::SEARCHES, ['dateCreated', 'indexHandle']);
        $this->createIndex(null, self::SEARCHES, ['query']);
        $this->addForeignKey(null, self::SEARCHES, ['siteId'], '{{%sites}}', ['id'], 'CASCADE');
    }

    /**
     * Synonyms and pins edited in the CP. Content, not project config, so editors can change them on production.
     */
    public function createRulesTable(): void
    {
        if ($this->db->tableExists(self::RULES)) {
            return;
        }

        $this->createTable(self::RULES, [
            'id' => $this->primaryKey(),
            'indexHandle' => $this->string(64)->notNull(),
            'type' => $this->string(16)->notNull(),
            'query' => $this->string(100),
            'words' => $this->json(),
            'pinIds' => $this->json(),
            'hideIds' => $this->json(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, self::RULES, ['indexHandle', 'type']);
    }

    /**
     * Which result people clicked for a query, and at what position. Like searches, no visitor data.
     */
    public function createClicksTable(): void
    {
        if ($this->db->tableExists(self::CLICKS)) {
            return;
        }

        $this->createTable(self::CLICKS, [
            'id' => $this->primaryKey(),
            'indexHandle' => $this->string(64)->notNull(),
            'siteId' => $this->integer()->notNull(),
            'query' => $this->string(100)->notNull(),
            'elementId' => $this->integer()->notNull(),
            'position' => $this->smallInteger()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
        ]);
        $this->createIndex(null, self::CLICKS, ['dateCreated', 'indexHandle']);
        $this->createIndex(null, self::CLICKS, ['query']);
        $this->addForeignKey(null, self::CLICKS, ['siteId'], '{{%sites}}', ['id'], 'CASCADE');
    }
}
