<?php

namespace reusser\search\utilities;

use Craft;
use craft\base\Utility;
use reusser\search\Plugin;
use reusser\search\support\IndexStatus;
use Throwable;

class SearchUtility extends Utility
{
    public static function displayName(): string
    {
        return 'Site Search';
    }

    public static function id(): string
    {
        return 'site-search';
    }

    public static function icon(): ?string
    {
        return 'magnifying-glass';
    }

    public static function contentHtml(): string
    {
        $plugin = Plugin::getInstance();
        $rows = [];
        $error = null;
        $engineLabel = $plugin->getSettings()->engineHandle();

        try {
            $engine = $plugin->indexer->engine();
            $engineLabel = trim($engine->handle() . ' ' . ($engine->version() ?? ''));
            $counts = $engine->documentCounts();

            foreach ($plugin->indexes->all() as $def) {
                $alias = $plugin->indexer->collectionName($def);
                $collection = $engine->resolve($alias);
                // No drift check here: that lists every document id. The Indexes page has it.
                $rows[] = IndexStatus::row($def->handle, $alias, $collection, $collection ? ($counts[$collection] ?? 0) : null, 0, null);
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        return Craft::$app->getView()->renderTemplate('site-search/_utility', [
            'rows' => $rows,
            'error' => $error,
            'engine' => $engineLabel,
        ]);
    }
}
