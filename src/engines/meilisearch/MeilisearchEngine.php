<?php

namespace reusser\typesense\engines\meilisearch;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use reusser\typesense\engines\Capabilities;
use reusser\typesense\engines\EngineInterface;
use reusser\typesense\engines\SearchRequest;
use reusser\typesense\models\IndexDefinition;
use RuntimeException;

/**
 * Meilisearch over its REST API. Meilisearch has no aliases: the alias is a real index, and a rebuild swaps the
 * fresh index's contents into it. It has no pinned results either, and synonyms are one map per index, so a
 * sync replaces any synonyms added outside the plugin.
 */
class MeilisearchEngine implements EngineInterface
{
    /** Documents per page when listing ids. */
    public int $pageSize = 1000;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly int $taskTimeoutMs = 300_000,
        private readonly int $pollMs = 50,
    ) {}

    /**
     * @param  array{url: string, apiKey?: string, timeout?: int, writeTimeout?: int}  $config
     */
    public static function create(array $config): self
    {
        $headers = ['Content-Type' => 'application/json'];
        if (!empty($config['apiKey'])) {
            $headers['Authorization'] = 'Bearer ' . $config['apiKey'];
        }

        return new self(
            new Client([
                'base_uri' => rtrim($config['url'], '/') . '/',
                'headers' => $headers,
                'timeout' => $config['timeout'] ?? 5,
            ]),
            ($config['writeTimeout'] ?? 300) * 1000,
        );
    }

    public function handle(): string
    {
        return self::MEILISEARCH;
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(pins: false, semantic: false, fieldWeights: false);
    }

    public function version(): ?string
    {
        return $this->_json('GET', 'version')['pkgVersion'] ?? null;
    }

    public function createIndex(string $name, IndexDefinition $index): void
    {
        $this->_createEmpty($name);
        $this->_wait($this->_json('PATCH', "indexes/$name/settings", MeilisearchQuery::settings($index)));
    }

    public function dropIndex(string $name): void
    {
        $task = $this->_json('DELETE', "indexes/$name", null, allow404: true);
        if ($task !== null) {
            $this->_wait($task);
        }
    }

    public function indexExists(string $name): bool
    {
        return $this->_json('GET', "indexes/$name", null, allow404: true) !== null;
    }

    public function documentCounts(): array
    {
        return array_map(fn (array $stats) => (int) ($stats['numberOfDocuments'] ?? 0), $this->_json('GET', 'stats')['indexes'] ?? []);
    }

    public function swap(string $alias, string $index): void
    {
        if (!$this->indexExists($alias)) {
            $this->_createEmpty($alias);
        }

        $this->_wait($this->_json('POST', 'swap-indexes', [['indexes' => [$alias, $index]]]));
        // $index now holds what the alias served before
        $this->dropIndex($index);
    }

    public function resolve(string $alias): ?string
    {
        return $this->indexExists($alias) ? $alias : null;
    }

    public function flush(string $alias): void
    {
        $this->dropIndex($alias);
    }

    public function import(string $index, array $documents): void
    {
        if ($documents === []) {
            return;
        }

        $this->_wait($this->_json('POST', "indexes/$index/documents?primaryKey=id", $documents));
    }

    public function upsert(string $index, array $document): void
    {
        // Waited on, like Typesense: syncs run in queue jobs, and a drift check right after must see the write
        $this->_wait($this->_json('POST', "indexes/$index/documents?primaryKey=id", [$document]));
    }

    public function delete(string $index, string $id): void
    {
        $task = $this->_json('DELETE', "indexes/$index/documents/" . rawurlencode($id), null, allow404: true);
        if ($task !== null) {
            $this->_wait($task);
        }
    }

    public function documentIds(string $index): array
    {
        $ids = [];
        $offset = 0;

        do {
            $page = $this->_json('GET', "indexes/$index/documents?fields=id&limit={$this->pageSize}&offset=$offset");
            foreach ($page['results'] ?? [] as $doc) {
                $ids[] = (string) $doc['id'];
            }
            $offset += $this->pageSize;
        } while ($offset < (int) ($page['total'] ?? 0));

        return $ids;
    }

    public function search(string $index, SearchRequest $request): array
    {
        $plan = MeilisearchQuery::plan($index, $request);

        try {
            $results = $this->_json('POST', 'multi-search', ['queries' => $plan['searches']])['results'] ?? [];
        } catch (RuntimeException $e) {
            return ['found' => 0, 'hits' => [], 'error' => $e->getMessage()];
        }

        return MeilisearchQuery::combine($plan, $results);
    }

    public function syncRules(string $index, array $rules): void
    {
        // No pinned results in Meilisearch: capabilities() says so, and the CP shows it
        $this->_wait($this->_json('PUT', "indexes/$index/settings/synonyms", (object) MeilisearchQuery::synonyms($rules['synonyms'] ?? [])));
    }

    private function _createEmpty(string $name): void
    {
        $this->_wait($this->_json('POST', 'indexes', ['uid' => $name, 'primaryKey' => 'id']));
    }

    /**
     * @param  array<string, mixed>  $task
     */
    private function _wait(array $task): void
    {
        $uid = $task['taskUid'] ?? null;
        if ($uid === null) {
            return;
        }

        $deadline = microtime(true) + $this->taskTimeoutMs / 1000;

        while (true) {
            $state = $this->_json('GET', "tasks/$uid");
            $status = $state['status'] ?? '';

            if ($status === 'succeeded') {
                return;
            }

            if ($status === 'failed' || $status === 'canceled') {
                throw new RuntimeException('Meilisearch task failed: ' . ($state['error']['message'] ?? $status));
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException("Meilisearch task $uid did not finish in time.");
            }

            usleep($this->pollMs * 1000);
        }
    }

    /**
     * @return array<string, mixed>|null  null for a 404 when allowed
     */
    private function _json(string $method, string $path, mixed $body = null, bool $allow404 = false): ?array
    {
        $options = $body === null ? [] : ['body' => json_encode($body, JSON_THROW_ON_ERROR)];

        try {
            $response = $this->http->request($method, $path, $options + ['http_errors' => true]);
        } catch (RequestException $e) {
            $response = $e->getResponse();
            if ($response !== null && $response->getStatusCode() === 404 && $allow404) {
                return null;
            }

            throw new RuntimeException('Meilisearch: ' . ($this->_message($response) ?? $e->getMessage()), 0, $e);
        }

        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function _message(?ResponseInterface $response): ?string
    {
        if ($response === null) {
            return null;
        }

        $body = json_decode((string) $response->getBody(), true);

        return is_array($body) && isset($body['message']) ? (string) $body['message'] : null;
    }
}
