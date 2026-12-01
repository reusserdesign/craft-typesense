<?php

namespace reusser\typesense\jobs;

use craft\queue\BaseJob;
use reusser\typesense\Plugin;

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
