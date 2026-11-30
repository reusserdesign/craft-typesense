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
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function search(string $collection, array $params): array;
}
