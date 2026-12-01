<?php

namespace reusser\typesense\tests\Support;

use reusser\typesense\engines\EngineInterface;

/**
 * Test double that records every call made against the engine.
 */
class InMemoryEngine implements EngineInterface
{
    /** @var array<string, array<string, array<string, mixed>>> collection => id => doc */
    public array $collections = [];

    /** @var array<string, string> alias => collection */
    public array $aliases = [];

    /** @var array<int, array{collection: string, count: int}> */
    public array $importCalls = [];

    /** @var array<int, array<string, mixed>> */
    public array $searchCalls = [];

    /** @var array<string, mixed>|null */
    public ?array $nextSearchResponse = null;

    public function createCollection(array $schema): void
    {
        $this->collections[$schema['name']] = [];
    }

    public function dropCollection(string $name): void
    {
        unset($this->collections[$this->_resolve($name)]);
    }

    public function collectionExists(string $name): bool
    {
        return isset($this->collections[$this->_resolve($name)]);
    }

    public function listCollections(): array
    {
        return array_map(
            fn (string $name, array $docs) => ['name' => $name, 'num_documents' => count($docs)],
            array_keys($this->collections),
            $this->collections,
        );
    }

    public function upsertAlias(string $alias, string $collection): void
    {
        $this->aliases[$alias] = $collection;
    }

    public function getAlias(string $alias): ?string
    {
        return $this->aliases[$alias] ?? null;
    }

    public function deleteAlias(string $alias): void
    {
        unset($this->aliases[$alias]);
    }

    public function import(string $collection, array $documents): void
    {
        $this->importCalls[] = ['collection' => $collection, 'count' => count($documents)];

        foreach ($documents as $document) {
            $this->collections[$this->_resolve($collection)][$document['id']] = $document;
        }
    }

    public function upsert(string $collection, array $document): void
    {
        $this->collections[$this->_resolve($collection)][$document['id']] = $document;
    }

    public function delete(string $collection, string $id): void
    {
        unset($this->collections[$this->_resolve($collection)][$id]);
    }

    public function search(string $collection, array $params): array
    {
        $this->searchCalls[] = ['collection' => $collection] + $params;

        return $this->nextSearchResponse ?? ['found' => 0, 'hits' => [], 'facet_counts' => []];
    }

    /** @var array<int, array<string, mixed>>|null */
    public ?array $nextMultiSearchResponses = null;

    public function multiSearch(string $collection, array $searches): array
    {
        foreach ($searches as $search) {
            $this->searchCalls[] = ['collection' => $collection] + $search;
        }

        return $this->nextMultiSearchResponses
            ?? array_fill(0, count($searches), ['found' => 0, 'hits' => [], 'facet_counts' => []]);
    }

    private function _resolve(string $name): string
    {
        return $this->aliases[$name] ?? $name;
    }
}
