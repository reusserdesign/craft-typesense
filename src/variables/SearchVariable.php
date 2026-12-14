<?php

namespace reusser\search\variables;

use Craft;
use reusser\search\models\SearchResult;
use reusser\search\Plugin;
use reusser\search\support\Correction;
use reusser\search\support\PopularSearches;
use reusser\search\support\QueryLog;
use reusser\search\support\RuleRows;

/**
 * craft.siteSearch
 */
class SearchVariable
{
    /**
     * {% set results = craft.siteSearch.search('content', keywords, {perPage: 20, page: craft.app.request.pageNum}) %}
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
     * {% set filters = craft.siteSearch.requestFilters('content', { section: 'section', lang: 'language' }) %}
     * {% set results = craft.siteSearch.facetedSearch('content', keywords, { facets: ['section', 'language'], filters: filters }) %}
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
     * Where to send an exact search instead of showing results, from redirect rules in config and the CP.
     *
     * {% set redirect = craft.siteSearch.redirectFor('content', keywords) %}
     * {% if redirect %}{% redirect redirect %}{% endif %}
     */
    public function redirectFor(string $index, ?string $query): ?string
    {
        $plugin = Plugin::getInstance();
        $def = $plugin->indexes->get($index);
        $url = RuleRows::redirectFor(
            RuleRows::merge(['redirects' => $def->redirects], $plugin->ruleStore->config($index)),
            (string) $query,
        );

        return $url !== null && RuleRows::isSafeUrl($url) ? $url : null;
    }

    /**
     * The query with typos fixed, when the results only matched through typo tolerance. For a
     * "Showing results for …" notice. Null when the query matched as typed.
     */
    public function correction(SearchResult $result, ?string $query): ?string
    {
        return Correction::suggest((string) $query, $result->hits);
    }

    /**
     * Signed token for the site-search/track beacon.
     */
    public function trackToken(string $index, ?string $query, int $found): string
    {
        return QueryLog::sign($index, (string) $query, $found, Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /**
     * Signed token for a result link: `data-search-click="{{ craft.siteSearch.clickToken('content', keywords, entry.id, position) }}"`.
     * The site-search/track partial sends it when the link is clicked. Position starts at 1.
     */
    public function clickToken(string $index, ?string $query, int $elementId, int $position): string
    {
        return QueryLog::signClick($index, (string) $query, $elementId, $position, Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /**
     * Searches people often make on the current site, for "Try searching for" links. They show on every page, so
     * only vetted ones (see PopularSearches) whose every word appears in an indexed title. Tops up from $fallback.
     *
     * @param  string[]  $fallback
     * @return string[]
     */
    public function popularSearches(string $index, int $limit = 4, array $fallback = [], int $days = 30): array
    {
        $plugin = Plugin::getInstance();
        // Editors' suggested searches come before the template's own fallback
        $fallback = array_merge(RuleRows::suggested($plugin->ruleStore->all($index, 'suggest')), $fallback);
        if (!$plugin->getSettings()->analytics) {
            return PopularSearches::pick([], $limit, $fallback);
        }

        $siteId = (int) Craft::$app->getSites()->getCurrentSite()->id;

        // Usually rendered on every page (a search modal), so cache for an hour
        $queries = Craft::$app->getCache()->getOrSet(
            "siteSearch.popular.$index.$siteId.$days.$limit",
            fn () => $this->_vetted($index, $siteId, PopularSearches::candidates(
                $plugin->analytics->top($days, 50, indexHandle: $index, siteId: $siteId),
            ), $limit),
            3600,
        );

        return PopularSearches::pick($queries, $limit, $fallback);
    }

    /**
     * Keeps queries whose every word is in some title on this site: no typos, no dropped words, no prefixes.
     *
     * @param  string[]  $queries
     * @return string[]
     */
    private function _vetted(string $index, int $siteId, array $queries, int $limit): array
    {
        $search = Plugin::getInstance()->search;
        $titleField = Plugin::getInstance()->indexes->get($index)->queryBy[0] ?? 'title';
        $vetted = [];

        foreach ($queries as $query) {
            $result = $search->search($index, $query, ['perPage' => 1, 'siteId' => $siteId, 'params' => [
                'query_by' => $titleField,
                'query_by_weights' => '1',
                'highlight_fields' => $titleField,
                'num_typos' => 0,
                'typo_tokens_threshold' => 0,
                'drop_tokens_threshold' => 0,
                'prefix' => false,
            ]]);

            if ($result->error === null && $result->total > 0) {
                $vetted[] = $query;
                if (count($vetted) >= $limit) {
                    break;
                }
            }
        }

        return $vetted;
    }
}
