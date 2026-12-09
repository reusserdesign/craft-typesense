<?php

namespace reusser\typesense\events;

use reusser\typesense\engines\EngineInterface;
use reusser\typesense\models\Settings;
use yii\base\Event;

/**
 * Add an engine: `$event->engines['algolia'] = fn (Settings $settings) => new AlgoliaEngine(...);`
 */
class RegisterEnginesEvent extends Event
{
    /** @var array<string, callable(Settings): EngineInterface> handle => factory */
    public array $engines = [];
}
