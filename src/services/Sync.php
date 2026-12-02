<?php

namespace reusser\typesense\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Queue;
use DateTime;
use Generator;
use reusser\typesense\jobs\RebuildIndex;
use reusser\typesense\jobs\RepairIndex;
use reusser\typesense\jobs\SyncBulkOp;
use reusser\typesense\jobs\SyncElement;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\Plugin;
use reusser\typesense\support\DocumentBuilder;
use reusser\typesense\support\Drift;
use Throwable;

/**
 * Bridges Craft elements and the Indexer.
 */
class Sync extends Component
{
    /**
     * Called from element save/delete/restore events.
     */
    public function onElementChanged(ElementInterface $element): void
    {
        $settings = Plugin::getInstance()->getSettings();

        if (!$settings->sync || $this->_shouldIgnore($element)) {
            return;
        }

        // Bulk ops (resave, Feed Me, bulk actions) get one job at the end instead of one per element.
        if (Craft::$app->getElements()->getBulkOpKeys() !== []) {
            return;
        }

        $id = $element->getCanonicalId();
        if ($id === null) {
            return;
        }

        $this->_dispatch(new SyncElement(['elementType' => $element::class, 'elementId' => $id]), $settings->queue);

        foreach ($this->_dependentsOf($element) as $dependent) {
            $this->_dispatch(new SyncElement(['elementType' => $dependent::class, 'elementId' => (int) $dependent->id]), $settings->queue);
        }
    }

    public function onBulkOpFinished(string $key): void
    {
        $settings = Plugin::getInstance()->getSettings();

        if ($settings->sync && Plugin::getInstance()->indexes->all() !== []) {
            $this->_dispatch(new SyncBulkOp(['key' => $key]), $settings->queue);
        }
    }

    /**
     * Re-evaluates one element in every index and site: upsert if it matches the index criteria, delete if not.
     */
    public function syncElement(string $elementType, int $elementId): void
    {
        $plugin = Plugin::getInstance();

        foreach ($plugin->indexes->forElementType($elementType) as $def) {
            foreach ($this->_siteIds($def) as $siteId) {
                $element = $def->query($siteId)->id($elementId)->one();
                $document = $element
                    ? DocumentBuilder::build($def->transform($element), $elementId, $siteId)
                    : null;

                $plugin->indexer->sync($def, DocumentBuilder::id($elementId, $siteId), $document);
            }
        }
    }

    public function syncDependents(string $elementType, int $elementId): void
    {
        $element = $elementType::find()->id($elementId)->siteId('*')->status(null)->one();
        if ($element === null) {
            return;
        }

        foreach ($this->_dependentsOf($element) as $dependent) {
            $this->syncElement($dependent::class, (int) $dependent->id);
        }
    }

    public function queueRebuild(?string $handle = null): void
    {
        $handles = $handle ? [$handle] : array_keys(Plugin::getInstance()->indexes->all());

        foreach ($handles as $h) {
            // Craft's default time-to-reserve is 5 minutes, which a rebuild with embeddings can pass
            Queue::push(new RebuildIndex(['handle' => $h]), ttr: 3600);
        }
    }

    public function rebuild(IndexDefinition $def): int
    {
        // Embedding models make a rebuild take minutes; a time-limit fatal can't be caught or cleaned up
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        // Saves during the import go to the old collection; replay them on the new one once it's live
        $startedAt = DateTimeHelper::now()->modify('-1 second');

        return Plugin::getInstance()->indexer->rebuild(
            $def,
            $this->documents($def),
            fn () => $this->_resyncChangedSince($def, $startedAt),
            $this->rulesFor($def),
        );
    }

    /**
     * Compares the documents Craft says belong in the index with the ones Typesense has.
     * Elements the transformer leaves out (returns false) show as missing.
     */
    public function drift(IndexDefinition $def): Drift
    {
        $expected = [];
        foreach ($this->_siteIds($def) as $siteId) {
            foreach ($def->query($siteId)->ids() as $id) {
                $expected[] = DocumentBuilder::id((int) $id, $siteId);
            }
        }

        return Drift::compare($expected, Plugin::getInstance()->indexer->documentIds($def));
    }

    /**
     * Re-syncs every element behind a missing or stale document.
     *
     * @return int  elements re-synced
     */
    public function repair(IndexDefinition $def): int
    {
        $drift = $this->drift($def);
        $siteIds = array_flip($this->_siteIds($def));

        foreach ($drift->elementIds() as $id) {
            $this->syncElement($def->elementType, $id);
        }

        // Documents for a site the index no longer covers; syncElement never visits those
        foreach ($drift->stale as $docId) {
            if (preg_match('/^\d+-(\d+)$/', $docId, $m) && !isset($siteIds[(int) $m[1]])) {
                Plugin::getInstance()->indexer->sync($def, $docId, null);
            }
        }

        return count($drift->elementIds());
    }

    public function queueRepair(string $handle): void
    {
        Queue::push(new RepairIndex(['handle' => $handle]), ttr: 3600);
    }

    /**
     * Pushes synonyms and pins (config and CP) to the live collection without a rebuild.
     */
    public function syncRules(IndexDefinition $def): void
    {
        Plugin::getInstance()->indexer->syncRules($def, $this->rulesFor($def));
    }

    /**
     * @return array{synonyms: array<string, array<string, mixed>>, overrides: array<string, array<string, mixed>>}
     */
    public function rulesFor(IndexDefinition $def): array
    {
        return $def->rules($this->_siteIds($def), Plugin::getInstance()->ruleStore->config($def->handle));
    }

    /**
     * @return Generator<array<string, mixed>>
     */
    public function documents(IndexDefinition $def): Generator
    {
        foreach ($def->query()->each(100) as $element) {
            /** @var ElementInterface $element */
            $document = DocumentBuilder::build($def->transform($element), (int) $element->id, (int) $element->siteId);
            if ($document !== null) {
                yield $document;
            }
        }
    }

    /**
     * Re-syncs entries that went live or expired between $since and $now. No save event fires for those,
     * so without this they'd stay stale until the next rebuild.
     *
     * @return int  elements re-synced
     */
    public function sweep(DateTime $since, DateTime $now): int
    {
        $from = Db::prepareDateForDb($since);
        $to = Db::prepareDateForDb($now);
        $done = [];

        foreach (Plugin::getInstance()->indexes->all() as $def) {
            if (!is_a($def->elementType, Entry::class, true)) {
                continue;
            }

            $ids = Entry::find()
                ->siteId('*')
                ->status(null)
                ->unique()
                ->andWhere(['or',
                    ['and', ['>', 'entries.postDate', $from], ['<=', 'entries.postDate', $to]],
                    ['and', ['>', 'entries.expiryDate', $from], ['<=', 'entries.expiryDate', $to]],
                ])
                ->ids();

            foreach ($ids as $id) {
                if (!isset($done[$id])) {
                    $this->syncElement($def->elementType, (int) $id);
                    $this->syncDependents($def->elementType, (int) $id);
                    $done[$id] = true;
                }
            }
        }

        return count($done);
    }

    /**
     * Upserts or removes every element of the index's type saved, disabled or trashed since $since.
     */
    private function _resyncChangedSince(IndexDefinition $def, DateTime $since): void
    {
        $date = Db::prepareDateForDb($since);
        $ids = $def->elementType::find()
            ->siteId('*')
            ->status(null)
            ->trashed(null)
            ->unique()
            ->andWhere(['or', ['>=', 'elements.dateUpdated', $date], ['>=', 'elements.dateDeleted', $date]])
            ->ids();

        foreach ($ids as $id) {
            $this->syncElement($def->elementType, (int) $id);
        }
    }

    /**
     * @return ElementInterface[]
     */
    private function _dependentsOf(ElementInterface $element): array
    {
        $found = [];
        foreach (Plugin::getInstance()->indexes->forElement($element) as $def) {
            foreach ($def->dependents($element) as $dependent) {
                if ($dependent instanceof ElementInterface && $dependent->id) {
                    $found[$dependent::class . ':' . $dependent->id] = $dependent;
                }
            }
        }

        return array_values($found);
    }

    private function _shouldIgnore(ElementInterface $element): bool
    {
        return ElementHelper::isDraftOrRevision($element)
            || $element->propagating
            || Plugin::getInstance()->indexes->forElement($element) === [];
    }

    /**
     * @return int[]
     */
    private function _siteIds(IndexDefinition $def): array
    {
        return array_values(array_filter(
            Craft::$app->getSites()->getAllSiteIds(),
            fn (int $id) => $def->includesSite($id),
        ));
    }

    private function _dispatch(SyncElement|SyncBulkOp $job, bool $queue): void
    {
        if ($queue) {
            Queue::push($job);

            return;
        }

        try {
            $job->execute(Craft::$app->getQueue());
        } catch (Throwable $e) {
            // Never break a CP save because search is down.
            Craft::error('Typesense sync failed: ' . $e->getMessage(), 'typesense');
        }
    }
}
