<?php

namespace reusser\typesense\tests\Support;

use reusser\typesense\engines\Capabilities;
use reusser\typesense\engines\EngineInterface;
use reusser\typesense\engines\SearchRequest;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\support\Rules;

/**
 * Test double that keeps indexes, aliases and rules in arrays and records imports and searches.
 */
class InMemoryEngine implements EngineInterface
{
    /** @var array<string, array<string, array<string, mixed>>> index => id => doc */
    public array $collections = [];

    /** @var array<string, string> alias => index */
    public array $aliases = [];

    /** @var array<int, array{collection: string, count: int}> */
    public array $importCalls = [];

    /** @var SearchRequest[] */
    public array $searchCalls = [];

    /** @var array<string, mixed>|null */
    public ?array $nextSearchResponse = null;

    /** @var array<string, array<string, array<string, array<string, mixed>>>> index => type => id => rule */
    public array $rules = [];

    public function handle(): string
    {
        return 'memory';
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities;
    }

    public function version(): ?string
    {
        return null;
    }

    public function createIndex(string $name, IndexDefinition $index): void
    {
        $this->createCollection(['name' => $name]);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    public function createCollection(array $schema): void
    {
        $this->collections[$schema['name']] = [];
    }

    public function dropIndex(string $name): void
    {
        unset($this->collections[$this->_resolve($name)]);
    }

    public function indexExists(string $name): bool
    {
        return isset($this->collections[$this->_resolve($name)]);
    }

    public function collectionExists(string $name): bool
    {
        return $this->indexExists($name);
    }

    public function documentCounts(): array
    {
        return array_map('count', $this->collections);
    }

    public function swap(string $alias, string $index): void
    {
        $previous = $this->aliases[$alias] ?? null;
        if ($previous === null) {
            unset($this->collections[$alias]);
        }

        $this->aliases[$alias] = $index;

        if ($previous !== null && $previous !== $index) {
            unset($this->collections[$previous]);
        }
    }

    public function resolve(string $alias): ?string
    {
        return $this->aliases[$alias] ?? null;
    }

    public function getAlias(string $alias): ?string
    {
        return $this->resolve($alias);
    }

    public function upsertAlias(string $alias, string $index): void
    {
        $this->aliases[$alias] = $index;
    }

    public function flush(string $alias): void
    {
        if (isset($this->aliases[$alias])) {
            unset($this->collections[$this->aliases[$alias]], $this->aliases[$alias]);
        }
        unset($this->collections[$alias]);
    }

    public function import(string $index, array $documents): void
    {
        $this->importCalls[] = ['collection' => $index, 'count' => count($documents)];

        foreach ($documents as $document) {
            $this->collections[$this->_resolve($index)][$document['id']] = $document;
        }
    }

    public function upsert(string $index, array $document): void
    {
        $this->collections[$this->_resolve($index)][$document['id']] = $document;
    }

    public function delete(string $index, string $id): void
    {
        unset($this->collections[$this->_resolve($index)][$id]);
    }

    public function documentIds(string $index): array
    {
        return array_map('strval', array_keys($this->collections[$this->_resolve($index)] ?? []));
    }

    public function search(string $index, SearchRequest $request): array
    {
        $this->searchCalls[] = $request;

        return $this->nextSearchResponse ?? ['found' => 0, 'hits' => [], 'facet_counts' => []];
    }

    public function syncRules(string $index, array $rules): void
    {
        $index = $this->_resolve($index);

        foreach (['synonyms', 'overrides'] as $type) {
            $wanted = $rules[$type] ?? [];
            foreach (Rules::stale(array_keys($this->rules[$index][$type] ?? []), $wanted) as $id) {
                unset($this->rules[$index][$type][$id]);
            }
            foreach ($wanted as $id => $rule) {
                $this->rules[$index][$type][$id] = $rule;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    public function upsertRule(string $index, string $type, string $id, array $rule): void
    {
        $this->rules[$this->_resolve($index)][$type][$id] = $rule;
    }

    private function _resolve(string $name): string
    {
        return $this->aliases[$name] ?? $name;
    }
}
