<?php

namespace reusser\typesense\engines;

use RuntimeException;
use Typesense\Client;
use Typesense\Exceptions\ObjectNotFound;

class TypesenseEngine implements EngineInterface
{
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
        $this->_bulk()->collections->create($schema);
    }

    public function dropCollection(string $name): void
    {
        try {
            $this->client->collections[$name]->delete();
        } catch (ObjectNotFound) {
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
        $response = $this->client->collections[$collection]->{$type}->retrieve();

        return array_column($response[$type] ?? [], 'id');
    }

    public function upsertRule(string $collection, string $type, string $id, array $rule): void
    {
        $this->client->collections[$collection]->{$type}->upsert($id, $rule);
    }

    public function deleteRule(string $collection, string $type, string $id): void
    {
        try {
            $this->client->collections[$collection]->{$type}[$id]->delete();
        } catch (ObjectNotFound) {
        }
    }

    private function _bulk(): Client
    {
        return $this->bulkClient ?? $this->client;
    }
}
