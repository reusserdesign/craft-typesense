<?php

namespace reusser\search\models;

use craft\base\Model;
use craft\helpers\App;

/**
 * Configured through config/site-search.php. Index definitions hold closures, so there is no CP settings form.
 */
class Settings extends Model
{
    /** Search engine handle: `typesense` (default), `meilisearch`, `opensearch`, `elasticsearch`, or one added by Plugin::EVENT_REGISTER_ENGINES. */
    public string $engine = '$SEARCH_ENGINE';

    public string $meilisearchUrl = '$MEILISEARCH_URL';

    public string $meilisearchApiKey = '$MEILISEARCH_API_KEY';

    public string $opensearchUrl = '$OPENSEARCH_URL';

    public string $opensearchUsername = '$OPENSEARCH_USERNAME';

    public string $opensearchPassword = '$OPENSEARCH_PASSWORD';

    public string $opensearchApiKey = '$OPENSEARCH_API_KEY';

    /** CA bundle path, for a cluster on a self-signed certificate. */
    public string $opensearchCaCert = '$OPENSEARCH_CA_CERT';

    public string $elasticsearchUrl = '$ELASTICSEARCH_URL';

    public string $elasticsearchUsername = '$ELASTICSEARCH_USERNAME';

    public string $elasticsearchPassword = '$ELASTICSEARCH_PASSWORD';

    public string $elasticsearchApiKey = '$ELASTICSEARCH_API_KEY';

    /** CA bundle path, for a cluster on a self-signed certificate. */
    public string $elasticsearchCaCert = '$ELASTICSEARCH_CA_CERT';

    public string $host = '$TYPESENSE_HOST';

    public string $port = '$TYPESENSE_PORT';

    public string $protocol = '$TYPESENSE_PROTOCOL';

    public string $apiKey = '$TYPESENSE_API_KEY';

    public string $indexPrefix = '$TYPESENSE_INDEX_PREFIX';

    public int $timeout = 5;

    /** Seconds for creating collections and bulk imports. Embedding models make both slow (see `semantic`). */
    public int $writeTimeout = 300;

    public int $batchSize = 500;

    /** Sync through the queue (true) or inline during the request (false). */
    public bool $queue = true;

    /** Turn off automatic sync on element save/delete, e.g. during big imports. */
    public bool $sync = true;

    /** Log searches sent by the site-search/track partial. */
    public bool $analytics = true;

    /** Days to keep logged searches; garbage collection deletes older ones. */
    public int $analyticsRetentionDays = 90;

    /** @var array<string, array<string, mixed>> handle => index config */
    public array $indexes = [];

    /**
     * @return array{host: string, port: string, protocol: string, apiKey: string, timeout: int, writeTimeout: int}
     */
    public function connection(): array
    {
        return [
            'host' => (string) App::parseEnv($this->host) ?: 'localhost',
            'port' => (string) App::parseEnv($this->port) ?: '8108',
            'protocol' => (string) App::parseEnv($this->protocol) ?: 'http',
            'apiKey' => (string) App::parseEnv($this->apiKey),
            'timeout' => $this->timeout,
            'writeTimeout' => $this->writeTimeout,
        ];
    }

    public function engineHandle(): string
    {
        $engine = App::parseEnv($this->engine);

        return is_string($engine) && $engine !== '' && !str_starts_with($engine, '$') ? strtolower($engine) : 'typesense';
    }

    /**
     * @return array{url: string, apiKey: string, timeout: int, writeTimeout: int}
     */
    public function meilisearchConnection(): array
    {
        $key = (string) App::parseEnv($this->meilisearchApiKey);

        return [
            'url' => (string) App::parseEnv($this->meilisearchUrl) ?: 'http://localhost:7700',
            'apiKey' => str_starts_with($key, '$') ? '' : $key,
            'timeout' => $this->timeout,
            'writeTimeout' => $this->writeTimeout,
        ];
    }


    /**
     * @param  'opensearch'|'elasticsearch'  $engine
     * @return array{url: string, username: string, password: string, apiKey: string, caCert: string, timeout: int, writeTimeout: int}
     */
    public function clusterConnection(string $engine): array
    {
        return [
            'url' => $this->_env($this->{$engine . 'Url'}) ?: 'http://localhost:9200',
            'username' => $this->_env($this->{$engine . 'Username'}),
            'password' => $this->_env($this->{$engine . 'Password'}),
            'apiKey' => $this->_env($this->{$engine . 'ApiKey'}),
            'caCert' => $this->_env($this->{$engine . 'CaCert'}),
            'timeout' => $this->timeout,
            'writeTimeout' => $this->writeTimeout,
        ];
    }

    /**
     * Which env vars the current engine reads and whether each is set. Never returns values.
     *
     * @return array<string, array{env: string|null, set: bool}>
     */
    public function envStatus(): array
    {
        $engine = $this->engineHandle();
        $props = match ($engine) {
            'meilisearch' => ['meilisearchUrl', 'meilisearchApiKey'],
            'opensearch', 'elasticsearch' => array_map(fn (string $p) => $engine . $p, ['Url', 'Username', 'Password', 'ApiKey']),
            default => ['host', 'port', 'protocol', 'apiKey'],
        };

        $status = [];
        foreach ($props as $prop) {
            $raw = (string) $this->{$prop};
            $env = str_starts_with($raw, '$') ? substr($raw, 1) : null;
            $status[$prop] = ['env' => $env, 'set' => $this->_env($raw) !== ''];
        }

        return $status;
    }

    public function prefix(): string
    {
        $prefix = App::parseEnv($this->indexPrefix);

        return is_string($prefix) && !str_starts_with($prefix, '$') ? $prefix : '';
    }

    /**
     * An env var's value, or '' when it isn't set.
     */
    private function _env(string $value): string
    {
        $parsed = (string) App::parseEnv($value);

        return str_starts_with($parsed, '$') ? '' : $parsed;
    }

    /**
     * @return array<int, mixed>
     */
    protected function defineRules(): array
    {
        return [
            [['host', 'port', 'protocol', 'apiKey'], 'required'],
            [['batchSize', 'timeout', 'writeTimeout', 'analyticsRetentionDays'], 'integer', 'min' => 1],
        ];
    }
}
