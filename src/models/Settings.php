<?php

namespace reusser\search\models;

use craft\base\Model;
use craft\helpers\App;

/**
 * Configured through config/site-search.php. Index definitions hold closures, so there is no CP settings form.
 */
class Settings extends Model
{
    /** Search engine handle: `typesense` (default), `meilisearch`, or one added by Plugin::EVENT_REGISTER_ENGINES. */
    public string $engine = '$SEARCH_ENGINE';

    public string $meilisearchUrl = '$MEILISEARCH_URL';

    public string $meilisearchApiKey = '$MEILISEARCH_API_KEY';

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

    public function prefix(): string
    {
        $prefix = App::parseEnv($this->indexPrefix);

        return is_string($prefix) && !str_starts_with($prefix, '$') ? $prefix : '';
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
