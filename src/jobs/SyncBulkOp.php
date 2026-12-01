<?php

namespace reusser\typesense\jobs;

use craft\queue\BaseJob;
use reusser\typesense\Plugin;

/**
 * Syncs every element touched by a bulk operation (resave, Feed Me import, bulk actions).
 */
class SyncBulkOp extends BaseJob
{
    public string $key;

    public function execute($queue): void
    {
        $plugin = Plugin::getInstance();
        $types = array_unique(array_map(fn ($def) => $def->elementType, $plugin->indexes->all()));
        $done = 0;

        foreach ($types as $type) {
            $ids = $type::find()->inBulkOp($this->key)->siteId('*')->status(null)->trashed(null)->unique()->ids();
            $total = count($ids);

            foreach ($ids as $i => $id) {
                $this->setProgress($queue, $total ? $i / $total : 1);
                $plugin->sync->syncElement($type, (int) $id);
                $plugin->sync->syncDependents($type, (int) $id);
                $done++;
            }
        }
    }

    protected function defaultDescription(): ?string
    {
        return 'Syncing bulk changes to Typesense';
    }
}
