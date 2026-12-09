<?php

namespace reusser\search\jobs;

use craft\queue\BaseJob;
use reusser\search\Plugin;

class RebuildIndex extends BaseJob
{
    public string $handle;

    public function execute($queue): void
    {
        $plugin = Plugin::getInstance();
        $plugin->sync->rebuild($plugin->indexes->get($this->handle));
    }

    protected function defaultDescription(): ?string
    {
        return "Rebuilding Typesense index “{$this->handle}”";
    }
}
