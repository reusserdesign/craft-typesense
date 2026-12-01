<?php

namespace reusser\typesense\migrations;

use craft\db\Migration;

class Install extends Migration
{
    public const SEARCHES = '{{%typesense_searches}}';

    public function safeUp(): bool
    {
        if ($this->db->tableExists(self::SEARCHES)) {
            return true;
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

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::SEARCHES);

        return true;
    }
}
