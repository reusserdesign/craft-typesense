<?php

namespace reusser\typesense\engines;

use reusser\typesense\support\ServerVersion;
use RuntimeException;
use Typesense\Client;
use Typesense\Exceptions\ObjectNotFound;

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

    public function createCollection(array $schema): void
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

    public function dropCollection(string $name): void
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

    public function collectionExists(string $name): bool
    {
        try {
            $this->client->collections[$name]->retrieve();

            return true;
        } catch (ObjectNotFound) {
            return false;
        }
    }

    public function listCollections(): array
    {
        return $this->client->collections->retrieve();
    }

    public function upsertAlias(string $alias, string $collection): void
    {
        $this->client->aliases->upsert($alias, ['collection_name' => $collection]);
    }

    public function getAlias(string $alias): ?string
    {
        try {
            return $this->client->aliases[$alias]->retrieve()['collection_name'] ?? null;
        } catch (ObjectNotFound) {
            return null;
        }
    }

    public function deleteAlias(string $alias): void
    {
        try {
            $this->client->aliases[$alias]->delete();
        } catch (ObjectNotFound) {
        }
    }

    public function import(string $collection, array $documents): void
    {
        if ($documents === []) {
            return;
        }

        $results = $this->_bulk()->collections[$collection]->documents->import($documents, ['action' => 'upsert']);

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

    public function upsert(string $collection, array $document): void
    {
        $this->client->collections[$collection]->documents->upsert($document);
    }

    public function delete(string $collection, string $id): void
    {
        try {
            $this->client->collections[$collection]->documents[$id]->delete();
        } catch (ObjectNotFound) {
        }
    }

    public function documentIds(string $collection): array
    {
        $jsonl = $this->_bulk()->collections[$collection]->documents->export(['include_fields' => 'id']);
        $ids = [];

        foreach (explode("\n", $jsonl) as $line) {
            $id = json_decode($line, true)['id'] ?? null;
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function search(string $collection, array $params): array
    {
        return $this->client->collections[$collection]->documents->search($params);
    }

    public function multiSearch(string $collection, array $searches): array
    {
        $response = $this->client->multiSearch->perform([
            'searches' => array_map(fn (array $search) => ['collection' => $collection] + $search, $searches),
        ]);

        return $response['results'] ?? [];
    }

    public function rules(string $collection, string $type): array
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

    public function upsertRule(string $collection, string $type, string $id, array $rule): void
    {
        if (!$this->_usesSets()) {
            $this->client->collections[$collection]->{$type}->upsert($id, $rule);

            return;
        }

        $set = $this->_readySet($collection, $type);
        $this->_set($type, $set)->getItems()[$id]->upsert($rule);
    }

    public function deleteRule(string $collection, string $type, string $id): void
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
        return $this->_sets ??= ServerVersion::usesSets((string) ($this->client->debug->retrieve()['version'] ?? ''));
    }

    /**
     * Rules are written through the alias; the set belongs to the collection behind it.
     *
     * @param  'synonyms'|'overrides'  $type
     */
    private function _setName(string $collection, string $type): string
    {
        return ServerVersion::setName($this->getAlias($collection) ?? $collection, $type);
    }

    /**
     * Creates the set and links it to the collection if needed. Collections built before Typesense 30
     * (or before this plugin used sets) have neither.
     *
     * @param  'synonyms'|'overrides'  $type
     */
    private function _readySet(string $collection, string $type): string
    {
        $real = $this->getAlias($collection) ?? $collection;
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
    private function _set(string $type, string $name): \Typesense\SynonymSet|\Typesense\CurationSet
    {
        return $type === 'synonyms' ? $this->client->synonymSets[$name] : $this->client->curationSets[$name];
    }

    private function _bulk(): Client
    {
        return $this->bulkClient ?? $this->client;
    }
}
