<?php

namespace reusser\typesense\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\DateTimeHelper;
use DateTime;
use craft\helpers\Console;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\Plugin;
use reusser\typesense\support\SweepWindow;
use Throwable;
use yii\console\ExitCode;

/**
 * Manage Typesense indexes.
 */
class IndexController extends Controller
{
    private const SWEEP_KEY = 'typesense.sweep.lastRun';

    /** @var string|null Limit to one index handle. */
    public ?string $index = null;

    /** @var bool Push to the queue instead of running now. */
    public bool $queue = false;

    /** @var bool Re-sync drifted elements after checking. */
    public bool $repair = false;

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        $options[] = 'index';
        if ($actionID === 'rebuild') {
            $options[] = 'queue';
        }

        if ($actionID === 'check') {
            $options[] = 'repair';
        }

        return $options;
    }

    /**
     * Rebuilds indexes into fresh collections and swaps the alias (zero downtime).
     */
    public function actionRebuild(): int
    {
        if ($this->queue) {
            Plugin::getInstance()->sync->queueRebuild($this->index);
            $this->stdout("Queued.\n", Console::FG_GREEN);

            return ExitCode::OK;
        }

        return $this->_each(function (IndexDefinition $def) {
            $count = Plugin::getInstance()->sync->rebuild($def);
            $this->stdout("  $def->handle: $count documents\n", Console::FG_GREEN);
        });
    }

    /**
     * Compares each index with Craft and lists missing and stale documents. Exits 1 on drift, so a cron
     * or uptime check can alert. --repair re-syncs the drifted elements.
     */
    public function actionCheck(): int
    {
        $drifted = false;

        $code = $this->_each(function (IndexDefinition $def) use (&$drifted) {
            $sync = Plugin::getInstance()->sync;
            $drift = $sync->drift($def);

            if ($drift->inSync()) {
                $this->stdout("  $def->handle: in sync\n", Console::FG_GREEN);

                return;
            }

            $this->stdout(sprintf("  %s: %d missing, %d stale (%s)\n", $def->handle, count($drift->missing), count($drift->stale), implode(', ', $drift->sample(5))), Console::FG_YELLOW);

            if ($this->repair) {
                $this->stdout(sprintf("    re-synced %d elements\n", $sync->repair($def)), Console::FG_GREEN);
                $drift = $sync->drift($def);
            }

            // Stale documents are wrong results; missing ones may be the transformer leaving elements out
            $drifted = $drifted || $drift->stale !== [] || (!$this->repair && $drift->missing !== []);
        });

        return $code === ExitCode::OK && $drifted ? ExitCode::UNSPECIFIED_ERROR : $code;
    }

    /**
     * Re-syncs entries that went live or expired since the last run. Schedule it every 15 minutes.
     */
    public function actionSweep(): int
    {
        $cache = Craft::$app->getCache();
        $now = time();
        $start = SweepWindow::start(($last = $cache->get(self::SWEEP_KEY)) === false ? null : (int) $last, $now);

        try {
            $count = Plugin::getInstance()->sync->sweep(
                DateTimeHelper::toDateTime($start) ?: new DateTime('@' . $start),
                DateTimeHelper::toDateTime($now) ?: new DateTime('@' . $now),
            );
        } catch (Throwable $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $cache->set(self::SWEEP_KEY, $now, 0);
        $this->stdout("  $count entries re-synced\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Upserts every eligible element into the existing collection (no alias swap, keeps stale docs).
     */
    public function actionImport(): int
    {
        return $this->_each(function (IndexDefinition $def) {
            $plugin = Plugin::getInstance();
            $count = $plugin->indexer->import($def, $plugin->sync->documents($def));
            $this->stdout("  $def->handle: $count documents\n", Console::FG_GREEN);
        });
    }

    /**
     * Pushes synonyms and pins from config/typesense.php to the live collection. Rebuilds do this too.
     */
    public function actionRules(): int
    {
        return $this->_each(function (IndexDefinition $def) {
            Plugin::getInstance()->sync->syncRules($def);
            $this->stdout(sprintf("  %s: %d synonyms, %d pins\n", $def->handle, count($def->synonyms), count($def->pins)), Console::FG_GREEN);
        });
    }

    /**
     * Deletes the collection and alias.
     */
    public function actionFlush(): int
    {
        if (!$this->interactive || $this->confirm('Delete the Typesense collection(s)?')) {
            return $this->_each(function (IndexDefinition $def) {
                Plugin::getInstance()->indexer->flush($def);
                $this->stdout("  $def->handle: flushed\n", Console::FG_YELLOW);
            });
        }

        return ExitCode::OK;
    }

    /**
     * Lists configured indexes with their live collection and document count.
     */
    public function actionList(): int
    {
        $plugin = Plugin::getInstance();
        $collections = array_column($plugin->indexer->engine()->listCollections(), 'num_documents', 'name');
        $rows = [];

        foreach ($plugin->indexes->all() as $def) {
            $alias = $plugin->indexer->collectionName($def);
            $collection = $plugin->indexer->engine()->getAlias($alias);
            $rows[] = [$def->handle, $alias, $collection ?? '—', $collection ? ($collections[$collection] ?? 0) : '—'];
        }

        $this->table(['Index', 'Alias', 'Collection', 'Docs'], $rows);

        return ExitCode::OK;
    }

    private function _each(callable $fn): int
    {
        $indexes = Plugin::getInstance()->indexes;
        $defs = $this->index ? [$indexes->get($this->index)] : $indexes->all();

        if ($defs === []) {
            $this->stderr("No indexes configured in config/typesense.php\n", Console::FG_RED);

            return ExitCode::CONFIG;
        }

        try {
            foreach ($defs as $def) {
                $fn($def);
            }
        } catch (Throwable $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }
}
