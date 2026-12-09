<?php

namespace reusser\typesense\engines;

use Closure;
use InvalidArgumentException;
use reusser\typesense\engines\meilisearch\MeilisearchEngine;
use reusser\typesense\engines\typesense\TypesenseEngine;
use reusser\typesense\models\Settings;

/**
 * Builds the configured engine. More can be added from Plugin::EVENT_REGISTER_ENGINES.
 */
final class Engines
{
    /**
     * @return array<string, Closure(Settings): EngineInterface>
     */
    public static function defaults(): array
    {
        return [
            EngineInterface::TYPESENSE => fn (Settings $s) => TypesenseEngine::create($s->connection()),
            EngineInterface::MEILISEARCH => fn (Settings $s) => MeilisearchEngine::create($s->meilisearchConnection()),
        ];
    }

    /**
     * @param  array<string, callable(Settings): EngineInterface>  $factories
     */
    public static function make(string $handle, Settings $settings, array $factories): EngineInterface
    {
        if (!isset($factories[$handle])) {
            throw new InvalidArgumentException(sprintf(
                'Unknown search engine "%s". Available: %s.',
                $handle,
                implode(', ', array_keys($factories)),
            ));
        }

        return $factories[$handle]($settings);
    }
}
