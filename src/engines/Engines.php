<?php

namespace reusser\search\engines;

use Closure;
use InvalidArgumentException;
use reusser\search\engines\meilisearch\MeilisearchEngine;
use reusser\search\engines\opensearch\OpenSearchEngine;
use reusser\search\engines\typesense\TypesenseEngine;
use reusser\search\models\Settings;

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
            EngineInterface::OPENSEARCH => fn (Settings $s) => OpenSearchEngine::create($s->clusterConnection('opensearch')),
            EngineInterface::ELASTICSEARCH => fn (Settings $s) => OpenSearchEngine::create($s->clusterConnection('elasticsearch'), EngineInterface::ELASTICSEARCH),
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
