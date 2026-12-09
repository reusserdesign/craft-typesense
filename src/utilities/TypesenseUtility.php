<?php

namespace reusser\typesense\utilities;

use Craft;
use craft\base\Utility;
use reusser\typesense\Plugin;
use reusser\typesense\support\ClickStats;
use Throwable;

class TypesenseUtility extends Utility
{
    public static function displayName(): string
    {
        return 'Typesense';
    }

    public static function id(): string
    {
        return 'typesense';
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
        $withClicks = $plugin->analytics->withClicks();
        $topSearches = array_slice($withClicks, 0, 25);
        $unclicked = array_slice(ClickStats::unclicked($withClicks), 0, 25);
        $zeroSearches = $plugin->analytics->top(zeroOnly: true);

        try {
            $engine = $plugin->indexer->engine();
            $engineLabel = trim($engine->handle() . ' ' . ($engine->version() ?? ''));
            $counts = $engine->documentCounts();

            foreach ($plugin->indexes->all() as $def) {
                $alias = $plugin->indexer->collectionName($def);
                $collection = $engine->resolve($alias);
                $drift = $collection ? $plugin->sync->drift($def) : null;
                $rows[] = [
                    'handle' => $def->handle,
                    'alias' => $alias,
                    'collection' => $collection,
                    'docs' => $collection ? ($counts[$collection] ?? 0) : null,
                    'eligible' => $def->query()->count(),
                    'missing' => $drift ? count($drift->missing) : null,
                    'stale' => $drift ? count($drift->stale) : null,
                    'sample' => $drift?->sample() ?? [],
                ];
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        return Craft::$app->getView()->renderTemplate('typesense/_utility', [
            'rows' => $rows,
            'error' => $error,
            'engine' => $engineLabel,
            'topSearches' => $topSearches,
            'zeroSearches' => $zeroSearches,
            'unclicked' => $unclicked,
            'analytics' => $plugin->getSettings()->analytics,
            'canEditRules' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_RULES),
        ]);
    }
}
