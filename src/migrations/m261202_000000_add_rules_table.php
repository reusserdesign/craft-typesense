<?php

namespace reusser\typesense\migrations;

use craft\db\Migration;

/**
 * CP-edited synonyms and pins for installs from before 1.4.
 */
class m261202_000000_add_rules_table extends Migration
{
    public function safeUp(): bool
    {
        (new Install)->createRulesTable();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Install::RULES);

        return true;
    }
}
