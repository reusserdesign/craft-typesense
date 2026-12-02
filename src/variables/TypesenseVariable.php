<?php

namespace reusser\typesense\variables;

use Craft;
use reusser\typesense\models\SearchResult;
use reusser\typesense\Plugin;
use reusser\typesense\support\PopularSearches;
use reusser\typesense\support\QueryLog;

/**
 * craft.typesense
 */
class TypesenseVariable
{
    /**
     * {% set results = craft.typesense.search('content', keywords, {perPage: 20, page: craft.app.request.pageNum}) %}
     *
     * @param  array<string, mixed>  $options
     */
    public function search(string $index, ?string $query, array $options = []): SearchResult
    {
        return Plugin::getInstance()->search->search($index, $query, $options);
    }

    /**
     * Search with facet counts that ignore each facet's own filter, for filter pills/checkboxes.
     *
     * {% set filters = craft.typesense.requestFilters('content', { section: 'section', lang: 'language' }) %}
     * {% set results = craft.typesense.facetedSearch('content', keywords, { facets: ['section', 'language'], filters: filters }) %}
     *
     * @param  array<string, mixed>  $options
     */
    public function facetedSearch(string $index, ?string $query, array $options = []): SearchResult
    {
        return Plugin::getInstance()->search->facetedSearch($index, $query, $options);
    }

    /**
     * Filters from the request's query params. Only the index's facet fields are accepted.
     *
     * @param  array<int|string, string>  $map  param => field, or a list of params named like their fields
     * @return array<string, string|string[]>
     */
    public function requestFilters(string $index, array $map): array
    {
        return Plugin::getInstance()->search->requestFilters($index, $map);
    }

    /**
     * Signed token for the typesense/track beacon.
     */
    public function trackToken(string $index, ?string $query, int $found): string
    {
        return QueryLog::sign($index, (string) $query, $found, Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /**
     * Signed token for a result link: `data-typesense-click="{{ craft.typesense.clickToken('content', keywords, entry.id, position) }}"`.
     * The typesense/track partial sends it when the link is clicked. Position starts at 1.
     */
    public function clickToken(string $index, ?string $query, int $elementId, int $position): string
    {
        return QueryLog::signClick($index, (string) $query, $elementId, $position, Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /**
     * Searches people often make on the current site that find something, for "Try searching for" links.
     * Tops up from $fallback while there's little data.
     *
     * @param  string[]  $fallback
     * @return string[]
     */
    public function popularSearches(string $index, int $limit = 4, array $fallback = [], int $days = 30): array
    {
        $plugin = Plugin::getInstance();
        $siteId = (int) Craft::$app->getSites()->getCurrentSite()->id;
        // Usually rendered on every page (a search modal), so cache the query for an hour
        $rows = $plugin->getSettings()->analytics
            ? Craft::$app->getCache()->getOrSet(
                "typesense.popular.$index.$siteId.$days",
                fn () => $plugin->analytics->top($days, 50, indexHandle: $index, siteId: $siteId),
                3600,
            )
            : [];

        return PopularSearches::pick($rows, $limit, $fallback);
    }
}
