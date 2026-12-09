<?php

namespace reusser\search\events;

use reusser\search\engines\EngineInterface;
use reusser\search\models\Settings;
use yii\base\Event;

/**
 * Add an engine: `$event->engines['algolia'] = fn (Settings $settings) => new AlgoliaEngine(...);`
 */
class RegisterEnginesEvent extends Event
{
    /** @var array<string, callable(Settings): EngineInterface> handle => factory */
    public array $engines = [];
}
