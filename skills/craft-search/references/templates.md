# Template patterns

Template code from umc1125. Rename the index (`content`), sections and translation keys to fit the site.

## Search page (`templates/search/_entry.twig`)

```twig
{% set keywords = craft.app.request.getParam('keywords') %}
{% set sectionFilter = craft.app.request.getParam('section') %}
{% set languageFilter = craft.app.request.getParam('lang') %}

{% if keywords %}
    {# Typesense ranks the top 1,000 matches; Craft paginates and renders them. Full snippets only for the 20 shown.
       Each facet's counts ignore its own filter. Don't put a {# #} comment inside the options hash: Twig won't parse it. #}
    {% set typesense = craft.siteSearch.facetedSearch('content', keywords, {
        perPage : 1000,
        snippets : { page : craft.app.request.pageNum, perPage : 20 },
        facets : ['section', 'language'],
        filters : craft.siteSearch.requestFilters('content', { section : 'section', lang : 'language' }),
    }) %}
    {% set sectionCounts = typesense.facet('section') %}
    {% set languageCounts = typesense.facet('language') %}

    {% if typesense.error is null %}
        {% set results = craft.entries.id(typesense.ids ?: [0]).fixedOrder().limit(20) %}
    {% else %}
        {# Typesense down: fall back to Craft search #}
        {% set results = craft.entries.section(sectionFilter ?: ['not', 'search']).uri(':notempty:').search(keywords).orderBy('score').limit(20) %}
    {% endif %}

    {% paginate results as pageInfo, pageEntries %}
    {{ include('site-search/track', { index: 'content', query: keywords, result: typesense, page: pageInfo.currentPage }) }}
    {% for result in pageEntries %}
        {% set snippet = typesense.safeHighlight(result.id, 'summary') ?? typesense.safeHighlight(result.id, 'content') %}
        <h3><a href="{{ result.url }}"{% if typesense.error is null %} data-search-click="{{ craft.siteSearch.clickToken('content', keywords, result.id, pageInfo.first + loop.index0) }}"{% endif %}>{{ result.title }}</a></h3>
        {% if snippet %}<p>{{ snippet }}</p>{% endif %}
    {% endfor %}
{% endif %}
```

`filters` skips null values, so an unset filter adds no condition.

## Filter pills

The quick version is `{{ include('site-search/filters', { result: typesense, field: 'section', label: 'Type' }) }}`; see the plugin README. Below is umc1125's own markup:

```twig
{% if sectionCounts|length > 1 %}
    {% set allCount = sectionCounts|reduce((sum, count) => sum + count, 0) %}
    <nav class="searchFilters" aria-labelledby="searchFiltersType">
        <span class="searchFilters__label" id="searchFiltersType">{{ 'filterType'|translate }}</span>
        <ul role="list">
            <li><a href="{{ url('search', { keywords : keywords, lang : languageFilter }|filter(v => v)) }}"{% if not sectionFilter %} aria-current="true"{% endif %}>
                {{ 'allResults'|translate }} <span class="count">{{ allCount|number_format }}</span></a></li>
            {% for handle, count in sectionCounts %}
                {% set section = craft.app.entries.getSectionByHandle(handle) %}
                {% if section %}
                    <li><a href="{{ url('search', { keywords : keywords, section : handle, lang : languageFilter }|filter(v => v)) }}"{% if sectionFilter == handle %} aria-current="true"{% endif %}>
                        {{ section.name|t('site') }} <span class="count">{{ count|number_format }}</span></a></li>
                {% endif %}
            {% endfor %}
        </ul>
    </nav>
{% endif %}
```

Language pills follow the same pattern. Show each language's name in that language, and add `lang` and `hreflang` so screen readers pronounce it correctly:

```twig
<a href="…" lang="{{ code }}" hreflang="{{ code }}">
    {{ craft.app.i18n.getLocaleById(code).getDisplayName(code)|capitalize }}
</a>
```

The site's global `li::before` list markers will usually show up on the pills; turn them off on `.searchFilters li::before { content: none; }`.

## Suggestions endpoint (`templates/ajax/searchSuggestions.twig`)

```twig
{% set keywords = (craft.app.request.getQueryParam('keywords') ?? '')|trim %}
{% if keywords|length >= 2 %}
    {% set search = craft.siteSearch.search('content', keywords, { perPage : 5 }) %}
    <div class="panel" data-total="{{ search.total }}" data-shown="{{ search.elements|length }}">
        {% for result in search.elements %}
            <a href="{{ result.url }}">{{ result.title }}</a>
        {% endfor %}
    </div>
{% endif %}
```

Keep whatever HTML the existing JS expects.

## Listing keyword search

```twig
{% set keywordIds = null %}
{% if searchKeywords %}
    {% set typesense = craft.siteSearch.search('content', searchKeywords, { perPage : 1000, filters : { section : 'blogPostings', year : searchYearNumber } }) %}
    {% set keywordIds = typesense.error is null ? (typesense.ids ?: [0]) : null %}
{% endif %}

{% set query = craft.entries
    .section('blogPostings')
    .search(keywordIds is null ? searchKeywords : null)
    .id(keywordIds)
    .fixedOrder(keywordIds is not null)
    .postDate(searchYear) %}
```

Pass year and category to Typesense as filters too, not only as Craft criteria; otherwise they only narrow the top 1,000 matches. Keep the Craft criteria as well, for the fallback.
