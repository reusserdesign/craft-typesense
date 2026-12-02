<?php

namespace reusser\typesense\migrations;

use craft\db\Migration;

class Install extends Migration
{
    public const SEARCHES = '{{%typesense_searches}}';

    public const RULES = '{{%typesense_rules}}';

    public const CLICKS = '{{%typesense_clicks}}';

    public function safeUp(): bool
    {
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
