<?php

namespace reusser\typesense\migrations;

use craft\db\Migration;

/**
 * Search logging for installs from before 1.2.
 */
class m261201_000000_add_searches_table extends Migration
{
    public function safeUp(): bool
    {
        (new Install)->createSearchesTable();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Install::SEARCHES);

        return true;
    }
}
