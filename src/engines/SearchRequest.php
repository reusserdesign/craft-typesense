<?php

namespace reusser\typesense\engines;

use reusser\typesense\models\IndexDefinition;

/**
 * One search as the site asked for it, before any engine turns it into its own query.
 *
 * Options are engine-neutral (filters, facets, sort, page, perPage, siteId, snippets) except `params`, which goes
 * to the engine as is. Flat `params` are Typesense params; key them by engine handle to target another
 * (`params: {meilisearch: {...}}`).
 */
final class SearchRequest
{
    /** Largest page an engine has to return. */
    public const MAX_RESULTS = 1000;

    public readonly string $query;

    public readonly int $page;

    public readonly int $perPage;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly IndexDefinition $index,
        ?string $query,
        public readonly array $options = [],
        public readonly bool $faceted = false,
    ) {
        $this->query = trim((string) $query);
        $this->page = max(1, (int) ($options['page'] ?? 1));
        $this->perPage = min(self::MAX_RESULTS, max(1, (int) ($options['perPage'] ?? 20)));
    }

    /**
     * @return array<string, mixed>
     */
    public function params(string $engine): array
    {
        $params = $this->options['params'] ?? [];
        if (isset($params[$engine]) && is_array($params[$engine])) {
            return $params[$engine];
        }

        if ($engine !== EngineInterface::TYPESENSE) {
            return [];
        }

        return array_diff_key($params, array_flip(EngineInterface::HANDLES));
    }

    /**
     * Options with `params` narrowed to one engine's.
     *
     * @return array<string, mixed>
     */
    public function optionsFor(string $engine): array
    {
        return ['params' => $this->params($engine)] + $this->options;
    }
}
