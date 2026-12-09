<?php

namespace reusser\typesense\services;

use Closure;
use reusser\typesense\engines\EngineInterface;
use reusser\typesense\models\IndexDefinition;
use Throwable;

/**
 * Writes documents to the search engine. Knows nothing about Craft elements, so it can be unit tested.
 */
class Indexer
{
    private Closure $_suffix;

    public function __construct(
        private readonly EngineInterface $engine,
        private readonly string $prefix = '',
        private readonly int $batchSize = 500,
        ?Closure $suffix = null,
    ) {
        $this->_suffix = $suffix ?? fn () => time() . '_' . bin2hex(random_bytes(3));
    }

    public function engine(): EngineInterface
    {
        return $this->engine;
    }

    /**
     * Name the site queries against. Always an alias once the index is built.
     */
    public function collectionName(IndexDefinition $index): string
    {
        return $this->prefix . $index->handle;
    }

    /**
     * @param  iterable<array<string, mixed>>  $documents
     */
    public function import(IndexDefinition $index, iterable $documents, ?string $collection = null): int
    {
        $collection ??= $this->collectionName($index);
        $batch = [];
        $count = 0;

        foreach ($documents as $document) {
            $batch[] = $document;
            if (count($batch) >= $this->batchSize) {
                $this->engine->import($collection, $batch);
                $count += count($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->engine->import($collection, $batch);
            $count += count($batch);
        }

        return $count;
    }

    /**
     * Builds a fresh collection, then swaps the alias to it. Search keeps reading the old collection until the swap.
     *
     * @param  iterable<array<string, mixed>>  $documents
     * @param  (callable(): void)|null  $afterSwap  re-syncs elements changed during the import; their saves went to the old collection
     * @param  array{synonyms?: array<string, array<string, mixed>>, overrides?: array<string, array<string, mixed>>}  $rules
     */
    public function rebuild(IndexDefinition $index, iterable $documents, ?callable $afterSwap = null, array $rules = []): int
    {
        $alias = $this->collectionName($index);
        $collection = $alias . '_' . ($this->_suffix)();

        try {
            // Inside the try: a create that times out (loading an embedding model) can still leave the index
            $this->engine->createIndex($collection, $index);
            $count = $this->import($index, $documents, $collection);
            $this->syncRules($index, $rules, $collection);
        } catch (Throwable $e) {
            // The old index stays live; don't leave the half-built one behind
            $this->engine->dropIndex($collection);

            throw $e;
        }

        $this->engine->swap($alias, $collection);

        if ($afterSwap !== null) {
            $afterSwap();
        }

        return $count;
    }

    /**
     * Makes the index's config rules (ids starting `cfg-`) match $rules. Rules added by hand are left alone.
     *
     * @param  array{synonyms?: array<string, array<string, mixed>>, overrides?: array<string, array<string, mixed>>}  $rules
     */
    public function syncRules(IndexDefinition $index, array $rules, ?string $collection = null): void
    {
        $this->engine->syncRules($collection ?? $this->collectionName($index), $rules);
    }

    /**
     * @param  array<string, mixed>|null  $document  null deletes
     */
    public function sync(IndexDefinition $index, string $id, ?array $document): void
    {
        $collection = $this->collectionName($index);

        if ($document === null) {
            $this->engine->delete($collection, $id);

            return;
        }

        $this->engine->upsert($collection, $document);
    }

    /**
     * Ids of every document in the live collection; none before the first build.
     *
     * @return string[]
     */
    public function documentIds(IndexDefinition $index): array
    {
        $collection = $this->collectionName($index);

        return $this->engine->indexExists($collection) ? $this->engine->documentIds($collection) : [];
    }

    public function flush(IndexDefinition $index): void
    {
        $this->engine->flush($this->collectionName($index));
    }
}
