<?php

namespace reusser\typesense\engines;

/**
 * The slice of the Typesense API the plugin depends on.
 */
interface EngineInterface
{
    /**
     * @param  array<string, mixed>  $schema
     */
    public function createCollection(array $schema): void;

    public function dropCollection(string $name): void;

    public function collectionExists(string $name): bool;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCollections(): array;

    public function upsertAlias(string $alias, string $collection): void;

    public function getAlias(string $alias): ?string;

    public function deleteAlias(string $alias): void;

    /**
     * @param  array<int, array<string, mixed>>  $documents
     */
    public function import(string $collection, array $documents): void;

    /**
     * @param  array<string, mixed>  $document
     */
    public function upsert(string $collection, array $document): void;

    public function delete(string $collection, string $id): void;

    /**
     * Every document id in a collection.
     *
     * @return string[]
     */
    public function documentIds(string $collection): array;

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function search(string $collection, array $params): array;

    /**
     * Runs several searches against one collection in one request. Responses come back in the same order;
     * a failed search has an `error` key.
     *
     * @param  array<int, array<string, mixed>>  $searches
     * @return array<int, array<string, mixed>>
     */
    public function multiSearch(string $collection, array $searches): array;

    /**
     * Ids of a collection's synonyms or overrides.
     *
     * @param  'synonyms'|'overrides'  $type
     * @return string[]
     */
    public function rules(string $collection, string $type): array;

    /**
     * @param  'synonyms'|'overrides'  $type
     * @param  array<string, mixed>  $rule
     */
    public function upsertRule(string $collection, string $type, string $id, array $rule): void;

    /**
     * @param  'synonyms'|'overrides'  $type
     */
    public function deleteRule(string $collection, string $type, string $id): void;
}
