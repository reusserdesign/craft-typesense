<?php

namespace reusser\search\engines\opensearch;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use InvalidArgumentException;
use reusser\search\engines\Capabilities;
use reusser\search\engines\EngineInterface;
use reusser\search\engines\SearchRequest;
use reusser\search\models\IndexDefinition;
use RuntimeException;

/**
 * OpenSearch, or Elasticsearch 7+, over the REST API. Uses real aliases. Writes refresh before returning, like
 * the other engines, so a search right after sees them. Synonyms and pins live in the mapping's `_meta` and are
 * applied at query time (see OpenSearchQuery).
 */
class OpenSearchEngine implements EngineInterface
{
    private const META_KEY = 'siteSearchRules';

    private const PAGE = 1000;

    /** @var array<string, array<string, mixed>> index => stored rules, per request */
    private array $_rules = [];

    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $handle = self::OPENSEARCH,
    ) {}

    /**
     * @param  array{url: string, username?: string, password?: string, apiKey?: string, caCert?: string, timeout?: int, writeTimeout?: int}  $config
     */
    public static function create(array $config, string $handle = self::OPENSEARCH): self
    {
        return new self(new Client(self::clientOptions($config)), $handle);
    }

    /**
     * Guzzle options for a cluster. `caCert` is a CA bundle path for clusters on a self-signed certificate,
     * like a self-hosted Elasticsearch 8 out of the box.
     *
     * @param  array{url: string, username?: string, password?: string, apiKey?: string, caCert?: string, timeout?: int, writeTimeout?: int}  $config
     * @return array<string, mixed>
     */
    public static function clientOptions(array $config): array
    {
        $options = [
            'base_uri' => rtrim($config['url'], '/') . '/',
            'headers' => ['Content-Type' => 'application/json'],
            'timeout' => $config['writeTimeout'] ?? 300,
        ];
        if (!empty($config['apiKey'])) {
            $options['headers']['Authorization'] = 'ApiKey ' . $config['apiKey'];
        } elseif (!empty($config['username'])) {
            $options['auth'] = [$config['username'], (string) ($config['password'] ?? '')];
        }
        if (!empty($config['caCert'])) {
            $options['verify'] = $config['caCert'];
        }

        return $options;
    }

    public function handle(): string
    {
        return $this->handle;
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(pins: true, semantic: false, fieldWeights: true, sort: true);
    }

    public function version(): ?string
    {
        $info = $this->_json('GET', '');
        $number = $info['version']['number'] ?? null;

        return $number === null ? null : trim(($info['version']['distribution'] ?? 'elasticsearch') . ' ' . $number);
    }

    public function createIndex(string $name, IndexDefinition $index): void
    {
        $this->_json('PUT', $name, [
            'settings' => ['index' => ['number_of_shards' => 1, 'max_result_window' => 10000]],
            'mappings' => OpenSearchQuery::mappings($index),
        ]);
    }

    public function dropIndex(string $name): void
    {
        $this->_json('DELETE', $name, null, allow404: true);
    }

    public function indexExists(string $name): bool
    {
        return $this->_status('HEAD', $name) === 200;
    }

    public function documentCounts(): array
    {
        $counts = [];
        foreach ($this->_json('GET', '_cat/indices?format=json&h=index,docs.count') ?? [] as $row) {
            $counts[(string) $row['index']] = (int) ($row['docs.count'] ?? 0);
        }

        return $counts;
    }

    public function swap(string $alias, string $index): void
    {
        $previous = $this->resolve($alias);

        // A real index named like the alias would block it
        if ($previous === null && $this->indexExists($alias)) {
            $this->dropIndex($alias);
        }

        $actions = [];
        if ($previous !== null) {
            $actions[] = ['remove' => ['index' => $previous, 'alias' => $alias]];
        }
        $actions[] = ['add' => ['index' => $index, 'alias' => $alias]];
        $this->_json('POST', '_aliases', ['actions' => $actions]);

        if ($previous !== null && $previous !== $index) {
            $this->dropIndex($previous);
        }
    }

    public function resolve(string $alias): ?string
    {
        $result = $this->_json('GET', "_alias/$alias", null, allow404: true);

        return $result ? (string) array_key_first($result) : null;
    }

    public function flush(string $alias): void
    {
        $index = $this->resolve($alias);
        $this->dropIndex($index ?? $alias);
    }

    public function import(string $index, array $documents): void
    {
        if ($documents === []) {
            return;
        }

        $lines = '';
        foreach ($documents as $doc) {
            $lines .= json_encode(['index' => ['_index' => $index, '_id' => (string) $doc['id']]]) . "\n" . json_encode($doc) . "\n";
        }

        $result = $this->_json('POST', '_bulk?refresh=wait_for', $lines);
        if (!empty($result['errors'])) {
            $failed = array_values(array_filter(
                array_map(fn (array $item) => reset($item), $result['items'] ?? []),
                fn ($item) => is_array($item) && isset($item['error']),
            ));
            throw new RuntimeException(sprintf(
                'OpenSearch rejected %d of %d documents. First error: %s',
                count($failed),
                count($documents),
                $failed[0]['error']['reason'] ?? 'unknown',
            ));
        }
    }

    public function upsert(string $index, array $document): void
    {
        $this->_json('PUT', "$index/_doc/" . rawurlencode((string) $document['id']) . '?refresh=wait_for', $document);
    }

    public function delete(string $index, string $id): void
    {
        $this->_json('DELETE', "$index/_doc/" . rawurlencode($id) . '?refresh=wait_for', null, allow404: true);
    }

    public function documentIds(string $index): array
    {
        $ids = [];
        $page = $this->_json('POST', "$index/_search?scroll=1m", ['size' => self::PAGE, '_source' => false, 'sort' => ['_doc']]) ?? [];

        while (($hits = $page['hits']['hits'] ?? []) !== []) {
            foreach ($hits as $hit) {
                $ids[] = (string) $hit['_id'];
            }
            $page = $this->_json('POST', '_search/scroll', ['scroll' => '1m', 'scroll_id' => $page['_scroll_id']]) ?? [];
        }

        if (isset($page['_scroll_id'])) {
            $this->_json('DELETE', '_search/scroll', ['scroll_id' => $page['_scroll_id']], allow404: true);
        }

        return $ids;
    }

    public function search(string $index, SearchRequest $request): array
    {
        try {
            $plan = OpenSearchQuery::plan($request, $this->_storedRules($index), $this->handle);

            $lines = '';
            foreach ($plan['searches'] as $body) {
                $lines .= json_encode(['index' => $index]) . "\n" . json_encode($body) . "\n";
            }

            $responses = $this->_json('POST', '_msearch', $lines)['responses'] ?? [];
        } catch (RuntimeException|InvalidArgumentException $e) {
            return ['found' => 0, 'hits' => [], 'error' => $e->getMessage()];
        }

        return OpenSearchQuery::combine($plan, $responses);
    }

    public function syncRules(string $index, array $rules): void
    {
        $rules = ['synonyms' => $rules['synonyms'] ?? [], 'overrides' => $rules['overrides'] ?? []];
        $this->_json('PUT', "$index/_mapping", ['_meta' => [self::META_KEY => $rules]]);
        unset($this->_rules[$index]);
    }

    /**
     * @return array<string, mixed>
     */
    private function _storedRules(string $index): array
    {
        if (!isset($this->_rules[$index])) {
            $mapping = $this->_json('GET', "$index/_mapping") ?? [];
            $first = reset($mapping);
            $this->_rules[$index] = is_array($first) ? ($first['mappings']['_meta'][self::META_KEY] ?? []) : [];
        }

        return $this->_rules[$index];
    }

    private function _status(string $method, string $path): int
    {
        try {
            return $this->http->request($method, $path)->getStatusCode();
        } catch (RequestException $e) {
            return $e->getResponse()?->getStatusCode() ?? 0;
        }
    }

    /**
     * @param  array<string, mixed>|string|null  $body  arrays go as JSON, strings as NDJSON
     * @return array<mixed>|null  null for a 404 when allowed
     */
    private function _json(string $method, string $path, array|string|null $body = null, bool $allow404 = false): ?array
    {
        $options = match (true) {
            is_string($body) => ['body' => $body, 'headers' => ['Content-Type' => 'application/x-ndjson']],
            is_array($body) => ['body' => json_encode($body, JSON_THROW_ON_ERROR)],
            default => [],
        };

        try {
            $response = $this->http->request($method, $path, $options);
        } catch (RequestException $e) {
            $response = $e->getResponse();
            if ($response !== null && $response->getStatusCode() === 404 && $allow404) {
                return null;
            }
            $decoded = $response ? json_decode((string) $response->getBody(), true) : null;
            $reason = is_array($decoded) ? ($decoded['error']['root_cause'][0]['reason'] ?? $decoded['error']['reason'] ?? null) : null;

            throw new RuntimeException(($this->handle === self::ELASTICSEARCH ? 'Elasticsearch: ' : 'OpenSearch: ') . ($reason ?? $e->getMessage()), 0, $e);
        }

        $decoded = json_decode((string) $response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
