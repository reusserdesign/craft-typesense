<?php

namespace reusser\typesense\jobs;

use craft\queue\BaseJob;
use reusser\typesense\Plugin;

class SyncElement extends BaseJob
{
    public string $elementType;

    public int $elementId;

    public function execute($queue): void
    {
        Plugin::getInstance()->sync->syncElement($this->elementType, $this->elementId);
    }

    protected function defaultDescription(): ?string
    {
        return "Syncing element $this->elementId to Typesense";
    }
}
