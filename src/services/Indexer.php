<?php

namespace reusser\typesense\services;

use Closure;
use reusser\typesense\engines\EngineInterface;
use reusser\typesense\models\IndexDefinition;

/**
 * Writes documents to Typesense. Knows nothing about Craft elements, so it can be unit tested.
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
     * Zero-downtime rebuild: build a new collection, point the alias at it, drop the old one.
     *
     * @param  iterable<array<string, mixed>>  $documents
     */
    public function rebuild(IndexDefinition $index, iterable $documents): int
    {
        $alias = $this->collectionName($index);
        $collection = $alias . '_' . ($this->_suffix)();
        $previous = $this->engine->getAlias($alias);

        $this->engine->createCollection($index->schema($collection));
        $count = $this->import($index, $documents, $collection);

        // A real collection named like the alias would shadow it.
        if ($previous === null && $this->engine->collectionExists($alias)) {
            $this->engine->dropCollection($alias);
        }

        $this->engine->upsertAlias($alias, $collection);

        if ($previous !== null && $previous !== $collection) {
            $this->engine->dropCollection($previous);
        }

        return $count;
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

    public function flush(IndexDefinition $index): void
    {
        $alias = $this->collectionName($index);
        $collection = $this->engine->getAlias($alias);

        if ($collection !== null) {
            $this->engine->deleteAlias($alias);
            $this->engine->dropCollection($collection);
        }

        $this->engine->dropCollection($alias);
    }
}
