<?php

namespace reusser\typesense\engines\typesense;

use reusser\typesense\engines\Capabilities;
use reusser\typesense\engines\EngineInterface;
use reusser\typesense\engines\SearchRequest;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\support\Rules;
use reusser\typesense\support\ServerVersion;
use RuntimeException;
use Typesense\Client;
use Typesense\CurationSet;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\SynonymSet;

class TypesenseEngine implements EngineInterface
{
    private const RULE_TYPES = ['synonyms', 'overrides'];

    private ?bool $_sets = null;

    /** @var array<string, true> sets known to exist and be linked to their collection */
    private array $_readySets = [];

    /**
     * @param  Client  $client  searches and single-document writes
     * @param  Client|null  $bulkClient  collection creates and imports, with a longer timeout
     */
    public function __construct(
        private readonly Client $client,
        private readonly ?Client $bulkClient = null,
    ) {}

    /**
     * @param  array{host: string, port: int|string, protocol: string, apiKey: string, timeout?: int, writeTimeout?: int}  $config
     */
    public static function create(array $config): self
    {
        $client = fn (int $timeout) => new Client([
            'api_key' => $config['apiKey'],
            'nodes' => [[
                'host' => $config['host'],
                'port' => (string) $config['port'],
                'protocol' => $config['protocol'],
            ]],
            'connection_timeout_seconds' => $timeout,
        ]);

        return new self($client($config['timeout'] ?? 5), $client($config['writeTimeout'] ?? 300));
    }

    public function handle(): string
    {
        return self::TYPESENSE;
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities;
    }

    public function version(): ?string
    {
        $version = (string) ($this->client->debug->retrieve()['version'] ?? '');

        return $version === '' ? null : $version;
    }

    public function createIndex(string $name, IndexDefinition $index): void
    {
        $this->_createCollection($index->schema($name));
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function _createCollection(array $schema): void
    {
        if ($this->_usesSets()) {
            // Typesense 30+: each collection gets its own synonym and curation set, linked at creation
            foreach (self::RULE_TYPES as $type) {
                $set = ServerVersion::setName($schema['name'], $type);
                $this->_set($type, $set)->upsert(['items' => []]);
                $key = ServerVersion::schemaKey($type);
                $schema[$key] = array_values(array_unique([...($schema[$key] ?? []), $set]));
                $this->_readySets[$set] = true;
            }
        }

        $this->_bulk()->collections->create($schema);
    }

    public function dropIndex(string $name): void
    {
        try {
            $this->client->collections[$name]->delete();
        } catch (ObjectNotFound) {
        }

        if ($this->_usesSets()) {
            foreach (self::RULE_TYPES as $type) {
                $set = ServerVersion::setName($name, $type);
                unset($this->_readySets[$set]);
                try {
                    $this->_set($type, $set)->delete();
                } catch (ObjectNotFound) {
                }
            }
        }
    }

    public function indexExists(string $name): bool
    {
        try {
            $this->client->collections[$name]->retrieve();

            return true;
        } catch (ObjectNotFound) {
            return false;
        }
    }

    public function documentCounts(): array
    {
        return array_column($this->client->collections->retrieve(), 'num_documents', 'name');
    }

    private function _upsertAlias(string $alias, string $collection): void
    {
        $this->client->aliases->upsert($alias, ['collection_name' => $collection]);
    }

    public function resolve(string $alias): ?string
    {
        try {
            return $this->client->aliases[$alias]->retrieve()['collection_name'] ?? null;
        } catch (ObjectNotFound) {
            return null;
        }
    }

    private function _deleteAlias(string $alias): void
    {
        try {
            $this->client->aliases[$alias]->delete();
        } catch (ObjectNotFound) {
        }
    }

    public function import(string $index, array $documents): void
    {
        if ($documents === []) {
            return;
        }

        $results = $this->_bulk()->collections[$index]->documents->import($documents, ['action' => 'upsert']);

        $failures = array_filter($results, fn (array $r) => !($r['success'] ?? false));

        if ($failures !== []) {
            $first = reset($failures);
            throw new RuntimeException(sprintf(
                'Typesense rejected %d of %d documents. First error: %s',
                count($failures),
                count($documents),
                $first['error'] ?? 'unknown',
            ));
        }
    }

    public function upsert(string $index, array $document): void
    {
        $this->client->collections[$index]->documents->upsert($document);
    }

    public function delete(string $index, string $id): void
    {
        try {
            $this->client->collections[$index]->documents[$id]->delete();
        } catch (ObjectNotFound) {
        }
    }

    public function documentIds(string $index): array
    {
        $jsonl = $this->_bulk()->collections[$index]->documents->export(['include_fields' => 'id']);
        $ids = [];

        foreach (explode("\n", $jsonl) as $line) {
            $id = json_decode($line, true)['id'] ?? null;
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function search(string $index, SearchRequest $request): array
    {
        $plan = TypesenseQuery::plan($request);

        $responses = count($plan['searches']) === 1
            ? [$this->client->collections[$index]->documents->search($plan['searches'][0])]
            : $this->_multiSearch($index, $plan['searches']);

        return TypesenseQuery::combine($plan, $responses);
    }

    public function swap(string $alias, string $index): void
    {
        $previous = $this->resolve($alias);

        // A real collection named like the alias would shadow it
        if ($previous === null && $this->indexExists($alias)) {
            $this->dropIndex($alias);
        }

        $this->_upsertAlias($alias, $index);

        if ($previous !== null && $previous !== $index) {
            $this->dropIndex($previous);
        }
    }

    public function flush(string $alias): void
    {
        $collection = $this->resolve($alias);

        if ($collection !== null) {
            $this->_deleteAlias($alias);
            $this->dropIndex($collection);
        }

        $this->dropIndex($alias);
    }

    public function syncRules(string $index, array $rules): void
    {
        foreach (self::RULE_TYPES as $type) {
            $wanted = $rules[$type] ?? [];

            foreach (Rules::stale($this->_rules($index, $type), $wanted) as $id) {
                $this->_deleteRule($index, $type, $id);
            }

            foreach ($wanted as $id => $rule) {
                $this->_upsertRule($index, $type, $id, $rule);
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $searches
     * @return array<int, array<string, mixed>>
     */
    private function _multiSearch(string $collection, array $searches): array
    {
        $response = $this->client->multiSearch->perform([
            'searches' => array_map(fn (array $search) => ['collection' => $collection] + $search, $searches),
        ]);

        return $response['results'] ?? [];
    }

    /**
     * @param  'synonyms'|'overrides'  $type
     * @return string[]
     */
    private function _rules(string $collection, string $type): array
    {
        if (!$this->_usesSets()) {
            $response = $this->client->collections[$collection]->{$type}->retrieve();

            return array_column($response[$type] ?? [], 'id');
        }

        try {
            $items = $this->_set($type, $this->_setName($collection, $type))->getItems()->retrieve();
        } catch (ObjectNotFound) {
            return [];
        }

        return array_column($items['items'] ?? $items, 'id');
    }

    /**
     * @param  'synonyms'|'overrides'  $type
     * @param  array<string, mixed>  $rule
     */
    private function _upsertRule(string $collection, string $type, string $id, array $rule): void
    {
        if (!$this->_usesSets()) {
            $this->client->collections[$collection]->{$type}->upsert($id, $rule);

            return;
        }

        $set = $this->_readySet($collection, $type);
        $this->_set($type, $set)->getItems()[$id]->upsert($rule);
    }

    /**
     * @param  'synonyms'|'overrides'  $type
     */
    private function _deleteRule(string $collection, string $type, string $id): void
    {
        try {
            if ($this->_usesSets()) {
                $this->_set($type, $this->_setName($collection, $type))->getItems()[$id]->delete();
            } else {
                $this->client->collections[$collection]->{$type}[$id]->delete();
            }
        } catch (ObjectNotFound) {
        }
    }

    private function _usesSets(): bool
    {
        return $this->_sets ??= ServerVersion::usesSets((string) $this->version());
    }

    /**
     * Rules are written through the alias; the set belongs to the collection behind it.
     *
     * @param  'synonyms'|'overrides'  $type
     */
    private function _setName(string $collection, string $type): string
    {
        return ServerVersion::setName($this->resolve($collection) ?? $collection, $type);
    }

    /**
     * Creates the set and links it to the collection if needed. Collections built before Typesense 30
     * (or before this plugin used sets) have neither.
     *
     * @param  'synonyms'|'overrides'  $type
     */
    private function _readySet(string $collection, string $type): string
    {
        $real = $this->resolve($collection) ?? $collection;
        $set = ServerVersion::setName($real, $type);

        if (isset($this->_readySets[$set])) {
            return $set;
        }

        try {
            $this->_set($type, $set)->retrieve();
        } catch (ObjectNotFound) {
            $this->_set($type, $set)->upsert(['items' => []]);
        }

        $key = ServerVersion::schemaKey($type);
        $linked = $this->client->collections[$real]->retrieve()[$key] ?? [];
        if (!in_array($set, $linked, true)) {
            $this->client->collections[$real]->update([$key => [...$linked, $set]]);
        }

        $this->_readySets[$set] = true;

        return $set;
    }

    /**
     * @param  'synonyms'|'overrides'  $type
     */
    private function _set(string $type, string $name): SynonymSet|CurationSet
    {
        return $type === 'synonyms' ? $this->client->synonymSets[$name] : $this->client->curationSets[$name];
    }

    private function _bulk(): Client
    {
        return $this->bulkClient ?? $this->client;
    }
}
