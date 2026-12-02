<?php

namespace reusser\typesense\services;

use Craft;
use craft\base\Component;
use reusser\typesense\engines\EngineInterface;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\models\SearchResult;
use reusser\typesense\Plugin;
use reusser\typesense\support\FacetedQuery;
use reusser\typesense\support\Paging;
use reusser\typesense\support\RequestFilters;
use reusser\typesense\support\SearchParams;
use reusser\typesense\support\Snippets;
use RuntimeException;
use Throwable;

class Search extends Component
{
    /**
     * @param  array{filters?: array<string, mixed>, facets?: string[], page?: int, perPage?: int, sort?: string, siteId?: int|false, with?: array<mixed>, params?: array<string, mixed>, snippets?: array{page?: int, perPage?: int}}  $options
     */
    public function search(string|IndexDefinition $index, ?string $query, array $options = []): SearchResult
    {
        $def = $this->_definition($index);
        [$options, $siteId] = $this->_scopeToSite($options);
        $params = SearchParams::build($def, $query, $options);
        [$main, $snippetSearch] = Snippets::split($params, $options['snippets'] ?? null);

        try {
            $chunks = Paging::split($main);
            if (count($chunks) === 1 && $snippetSearch === null) {
                $response = $this->_engine()->search($this->_collection($def), $main);
            } else {
                $responses = $this->_engine()->multiSearch($this->_collection($def), array_merge($chunks, $snippetSearch ? [$snippetSearch] : []));
                $response = Paging::merge(array_slice($responses, 0, count($chunks)));
                if ($snippetSearch !== null) {
                    $response = Snippets::apply($response, $responses[count($chunks)] ?? []);
                }
            }
            if (isset($response['error'])) {
                $response = $this->_failed(new RuntimeException((string) $response['error']));
            }
        } catch (Throwable $e) {
            $response = $this->_failed($e);
        }

        return new SearchResult($response, $params['page'], $params['per_page'], $this->_loader($def, $siteId, $options['with'] ?? []));
    }

    /**
     * Like search(), but each facet's counts ignore its own filter (and keep the others), so every option stays
     * visible once one is picked. One multi-search request.
     *
     * @param  array{filters?: array<string, mixed>, facets?: string[], page?: int, perPage?: int, sort?: string, siteId?: int|false, with?: array<mixed>, params?: array<string, mixed>, snippets?: array{page?: int, perPage?: int}}  $options
     */
    public function facetedSearch(string|IndexDefinition $index, ?string $query, array $options = []): SearchResult
    {
        $def = $this->_definition($index);
        [$options, $siteId] = $this->_scopeToSite($options);

        $searches = FacetedQuery::searches($def, $query, $options);

        try {
            // The main search may be several chunks; the facet count searches follow them
            [$mainSearch, $snippetSearch] = Snippets::split($searches[0], $options['snippets'] ?? null);
            $chunks = Paging::split($mainSearch);
            $facetSearches = array_slice($searches, 1);
            $responses = $this->_engine()->multiSearch(
                $this->_collection($def),
                array_merge($chunks, $facetSearches, $snippetSearch ? [$snippetSearch] : []),
            );
            $main = Paging::merge(array_slice($responses, 0, count($chunks)));
            if ($snippetSearch !== null) {
                $main = Snippets::apply($main, $responses[count($chunks) + count($facetSearches)] ?? []);
            }
            $response = FacetedQuery::merge(array_merge([$main], array_slice($responses, count($chunks), count($facetSearches))), $options);
            if (isset($response['error'])) {
                $response = $this->_failed(new RuntimeException((string) $response['error']));
            }
        } catch (Throwable $e) {
            $response = $this->_failed($e);
        }

        return new SearchResult($response, $searches[0]['page'], $searches[0]['per_page'], $this->_loader($def, $siteId, $options['with'] ?? []));
    }

    /**
     * Filters from the current request's query params, limited to the index's facet fields.
     *
     * @param  array<int|string, string>  $map  param => field, or a list of params named like their fields
     * @return array<string, string|string[]>
     */
    public function requestFilters(string|IndexDefinition $index, array $map): array
    {
        $params = Craft::$app->getRequest()->getIsConsoleRequest() ? [] : Craft::$app->getRequest()->getQueryParams();

        return RequestFilters::from($params, $map, $this->_definition($index)->facetFields());
    }

    private function _definition(string|IndexDefinition $index): IndexDefinition
    {
        return is_string($index) ? Plugin::getInstance()->indexes->get($index) : $index;
    }

    /**
     * Scopes to the current site unless told otherwise (siteId: false searches every site).
     *
     * @param  array<string, mixed>  $options
     * @return array{0: array<string, mixed>, 1: int|null}
     */
    private function _scopeToSite(array $options): array
    {
        $siteId = $options['siteId'] ?? Craft::$app->getSites()->getCurrentSite()->id;
        if ($siteId === false) {
            unset($options['siteId']);

            return [$options, null];
        }

        $options['siteId'] = $siteId;

        return [$options, (int) $siteId];
    }

    /**
     * @param  array<mixed>  $with
     */
    private function _loader(IndexDefinition $def, ?int $siteId, array $with): callable
    {
        return fn (array $ids): array => $def->query($siteId)->id($ids)->with($with)->indexBy('id')->all();
    }

    private function _engine(): EngineInterface
    {
        return Plugin::getInstance()->indexer->engine();
    }

    private function _collection(IndexDefinition $def): string
    {
        return Plugin::getInstance()->indexer->collectionName($def);
    }

    /**
     * @return array<string, mixed>
     */
    private function _failed(Throwable $e): array
    {
        Craft::error('Typesense search failed: ' . $e->getMessage(), 'typesense');

        return ['found' => 0, 'hits' => [], 'error' => $e->getMessage()];
    }
}
