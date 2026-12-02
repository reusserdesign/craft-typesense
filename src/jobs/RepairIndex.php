<?php

namespace reusser\typesense\jobs;

use craft\queue\BaseJob;
use reusser\typesense\Plugin;

class RepairIndex extends BaseJob
{
    public string $handle;

    public function execute($queue): void
    {
        $plugin = Plugin::getInstance();
        $plugin->sync->repair($plugin->indexes->get($this->handle));
    }

    protected function defaultDescription(): ?string
    {
        return "Repairing Typesense index “{$this->handle}”";
    }
}
