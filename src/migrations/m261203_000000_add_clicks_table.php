<?php

namespace reusser\typesense\migrations;

use craft\db\Migration;

/**
 * Click tracking for installs from before 1.5.
 */
class m261203_000000_add_clicks_table extends Migration
{
    public function safeUp(): bool
    {
        (new Install)->createClicksTable();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Install::CLICKS);

        return true;
    }
}
