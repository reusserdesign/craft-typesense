<?php

namespace reusser\search\engines;

use reusser\search\models\IndexDefinition;

/**
 * A search backend. Everything the plugin needs from one, in plugin terms: an "index" is the engine's
 * collection/index; an "alias" is the stable name the site searches, which a rebuild points at a fresh index.
 *
 * Search responses use one shape whatever the engine:
 *   found: int
 *   hits: [{document: {elementId: int}, highlight: {field: {snippet: string, matched_tokens: string[]}}}]
 *   facet_counts: [{field_name: string, counts: [{value: string, count: int}]}]
 *   error?: string
 *
 * Rules use one shape too (see support\Rules): synonyms `{root?: string, synonyms: string[]}` and pins
 * `{rule: {query: string}, includes?: [{id, position}], excludes?: [{id}]}`, keyed by id.
 */
interface EngineInterface
{
    public const TYPESENSE = 'typesense';

    public const MEILISEARCH = 'meilisearch';

    public const OPENSEARCH = 'opensearch';

    public const ELASTICSEARCH = 'elasticsearch';

    /** Handles that may key engine-specific `params`. */
    public const HANDLES = [self::TYPESENSE, self::MEILISEARCH, self::ELASTICSEARCH, self::OPENSEARCH];

    public function handle(): string;

    public function capabilities(): Capabilities;

    /**
     * Server version, for the utility page. Null when unknown.
     */
    public function version(): ?string;

    public function createIndex(string $name, IndexDefinition $index): void;

    public function dropIndex(string $name): void;

    public function indexExists(string $name): bool;

    /**
     * @return array<string, int>  index name => document count
     */
    public function documentCounts(): array;

    /**
     * Points $alias at $index and removes whatever it pointed at before.
     */
    public function swap(string $alias, string $index): void;

    /**
     * The index an alias serves, or null before the first build.
     */
    public function resolve(string $alias): ?string;

    /**
     * Removes an alias and the index behind it.
     */
    public function flush(string $alias): void;

    /**
     * @param  array<int, array<string, mixed>>  $documents
     */
    public function import(string $index, array $documents): void;

    /**
     * @param  array<string, mixed>  $document
     */
    public function upsert(string $index, array $document): void;

    public function delete(string $index, string $id): void;

    /**
     * @return string[]
     */
    public function documentIds(string $index): array;

    /**
     * @return array<string, mixed>  the response shape above
     */
    public function search(string $index, SearchRequest $request): array;

    /**
     * Makes the index's config rules (ids starting Rules::PREFIX) match $rules. Rules added by other means are
     * kept where the engine can tell them apart.
     *
     * @param  array{synonyms?: array<string, array<string, mixed>>, overrides?: array<string, array<string, mixed>>}  $rules
     */
    public function syncRules(string $index, array $rules): void;
}
