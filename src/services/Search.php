<?php

namespace reusser\typesense\services;

use Craft;
use craft\base\Component;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\models\SearchResult;
use reusser\typesense\Plugin;
use reusser\typesense\support\SearchParams;
use Throwable;

class Search extends Component
{
    /**
     * @param  array{filters?: array<string, mixed>, facets?: string[], page?: int, perPage?: int, sort?: string, siteId?: int|false, with?: array<mixed>, params?: array<string, mixed>}  $options
     */
    public function search(string|IndexDefinition $index, ?string $query, array $options = []): SearchResult
    {
        $plugin = Plugin::getInstance();
        $def = is_string($index) ? $plugin->indexes->get($index) : $index;

        // Scope to the current site unless told otherwise (siteId: false searches every site).
        $siteId = $options['siteId'] ?? Craft::$app->getSites()->getCurrentSite()->id;
        if ($siteId === false) {
            unset($options['siteId']);
            $siteId = null;
        } else {
            $options['siteId'] = $siteId;
        }

        $params = SearchParams::build($def, $query, $options);
        $with = $options['with'] ?? [];

        $loader = function (array $ids) use ($def, $siteId, $with): array {
            return $def->query($siteId)->id($ids)->with($with)->indexBy('id')->all();
        };

        try {
            $response = $plugin->indexer->engine()->search($plugin->indexer->collectionName($def), $params);
        } catch (Throwable $e) {
            Craft::error('Typesense search failed: ' . $e->getMessage(), 'typesense');
            $response = ['found' => 0, 'hits' => [], 'error' => $e->getMessage()];
        }

        return new SearchResult($response, $params['page'], $params['per_page'], $loader);
    }
}
