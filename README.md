# Site Search for Craft CMS

Index Craft elements into [Typesense](https://typesense.org), [Meilisearch](https://www.meilisearch.com), [OpenSearch](https://opensearch.org) or [Elasticsearch](https://www.elastic.co/elasticsearch), keep them in sync on save, and search them from Twig.
Config-driven: each site declares its indexes in `config/site-search.php`.

- Zero-downtime rebuilds (new collection → alias swap → old collection dropped)
- Sync on save / delete / restore / URI change; bulk ops (resave, Feed Me, bulk actions) collapse into one job
- Drafts, revisions and propagating saves are ignored; elements that stop matching the criteria (disabled, expired, moved section) are removed
- `craft.siteSearch.search()` returns hydrated elements in relevance order, ids, highlights, facets and paging
- Search failures are logged and return an empty result with `error` set, so templates can fall back to Craft search
- **Site Search** CP section in plain language for editors: Overview, Search terms (7/30/90 days), Promoted results (pins), Similar words (synonyms), Redirects, Suggested searches, Test a search, Indexes and read-only Settings

## Upgrading from craft-typesense

```bash
composer remove reusser/craft-typesense && composer require reusser/craft-search
php craft plugin/install site-search
```

Installing takes over the old install: logged searches, clicks and CP rules carry over (tables are renamed),
and the old `typesense` plugin record is removed. Then, at your own pace:

- Rename `config/typesense.php` to `config/site-search.php`
- `craft.typesense` → `craft.siteSearch`, `include('typesense/…')` → `include('site-search/…')`
- `data-typesense-click` → `data-search-click`
- `php craft typesense/index/…` → `php craft site-search/index/…` (update deploy scripts and cron)

The old names keep working until 3.0 and log deprecation warnings where Craft can. `TYPESENSE_*` env vars are
unchanged: they configure the Typesense engine.

## Screenshots

Taken from a demo Craft 5 site (fictional outdoor-gear journal, 33 entries) on Typesense 29.

| | |
|---|---|
| ![Search with typo correction, section and year facets, and highlights](docs/screenshots/search-typo-correction.png) | ![Faceted search filtered to one section](docs/screenshots/search-facets.png) |
| Front end: misspelled search with the "Showing results for" notice, `site-search/filters` facets and `safeHighlight()` | Facet counts ignore their own filter, so other sections stay visible |
| ![Site Search overview](docs/screenshots/cp-overview.png) | ![Search terms](docs/screenshots/cp-terms.png) |
| Overview: health check, last 30 days, and searches that need attention | Search terms: what visitors searched for, filterable to found nothing / nobody clicked |
| ![Test a search](docs/screenshots/cp-test.png) | ![Promoted results](docs/screenshots/cp-promoted.png) |
| Test a search: live results with the similar words and promoted pages that kicked in | Promoted results (pins) |
| ![Similar words](docs/screenshots/cp-similar-words.png) | ![Redirects](docs/screenshots/cp-redirects.png) |
| Similar words (synonyms), two-way and one-way | Redirects |
| ![Indexes](docs/screenshots/cp-indexes.png) | ![Settings](docs/screenshots/cp-settings.png) |
| Indexes: status, drift counts and rebuild | Settings: read-only view of engine and index config |

## Install

```bash
# Local Typesense via Butler
butler install typesense

composer require reusser/craft-search
php craft plugin/install site-search
```

`.env`:

```dotenv
TYPESENSE_HOST="localhost"
TYPESENSE_PORT="8108"
TYPESENSE_PROTOCOL="http"
TYPESENSE_API_KEY=""        # Butler: the --api-key in `ps aux | grep typesense`
TYPESENSE_INDEX_PREFIX="local_"  # different per environment if they share a cluster
```

## Configure

`config/site-search.php`:

```php
use craft\elements\Entry;
use craft\helpers\App;
use reusser\search\support\ElementText;

return [
    'apiKey' => App::env('TYPESENSE_API_KEY'),
    // host, port, protocol, indexPrefix read the same way
    'queue' => true,   // false = sync inline during the request
    'sync' => true,    // false = no automatic sync (big imports); rebuild after

    'indexes' => [
        'content' => [
            'elementType' => Entry::class,
            // Which elements belong in the index. Default status filtering applies (live only).
            'criteria' => fn($query) => $query->section(['news', 'pages'])->uri(':notempty:'),
            // Element → document. Return false to leave it out. id/elementId/siteId are added for you.
            'transformer' => fn(Entry $entry) => [
                'title' => $entry->title,
                'content' => ElementText::keywords($entry), // every "searchable" field, nested Matrix included
                'section' => $entry->section->handle,
                'postDate' => $entry->postDate?->getTimestamp() ?? 0,
            ],
            // Typesense collection schema minus `name`
            'schema' => ['fields' => [
                ['name' => 'title', 'type' => 'string'],
                ['name' => 'content', 'type' => 'string', 'optional' => true],
                ['name' => 'section', 'type' => 'string', 'facet' => true],
                ['name' => 'postDate', 'type' => 'int64', 'sort' => true],
            ]],
            'queryBy' => ['title', 'content'],       // default: all string fields
            'ranking' => ['priority' => 'priority', 'recency' => 'postDate'], // see Ranking below
            'searchParams' => ['highlight_affix_num_tokens' => 12], // raw Typesense params for every search
            'sites' => '*',                          // or [1, 2]
        ],
    ],
];
```

After changing a schema or transformer, rebuild.

## Engines

Typesense is the default. Pick another with `SEARCH_ENGINE` and rebuild (`php craft site-search/index/rebuild`):

| `SEARCH_ENGINE` | Env vars |
| --- | --- |
| `typesense` | `TYPESENSE_HOST`, `TYPESENSE_PORT`, `TYPESENSE_PROTOCOL`, `TYPESENSE_API_KEY` |
| `meilisearch` | `MEILISEARCH_URL`, `MEILISEARCH_API_KEY` |
| `opensearch` | `OPENSEARCH_URL`, and `OPENSEARCH_USERNAME` + `OPENSEARCH_PASSWORD` or `OPENSEARCH_API_KEY`; optional `OPENSEARCH_CA_CERT` |
| `elasticsearch` (7+) | `ELASTICSEARCH_URL`, and `ELASTICSEARCH_USERNAME` + `ELASTICSEARCH_PASSWORD` or `ELASTICSEARCH_API_KEY`; optional `ELASTICSEARCH_CA_CERT` |

Index config, filters, facets, highlights, the typo notice and the Twig API are the same on all of them. What differs:

| | Typesense | Meilisearch | OpenSearch / Elasticsearch |
| --- | --- | --- | --- |
| Pins | ✓ | — | ✓ |
| Field weights (`ranking.weights`) | ✓ | queryBy order | ✓ |
| `semantic`, `ranking.preferLanguage` | ✓ | — | — |
| Hand-made synonyms survive a sync | ✓ | — | — |

Unsupported features are skipped, not errors. The rules page says when pins have no effect.

Notes:
- **Meilisearch** has no aliases: the alias is a real index, and a rebuild swaps the new index into it.
- **OpenSearch/Elasticsearch** keep synonyms and pins in the index mapping's `_meta` and apply them at query time, so editing them never needs a reindex. `filters.raw` is a query DSL clause as JSON.
- **Self-signed certificates:** self-hosted Elasticsearch 8 serves HTTPS with its own CA by default, which fails with `cURL error 60`. Point `ELASTICSEARCH_CA_CERT` (or `OPENSEARCH_CA_CERT`) at the CA file, e.g. `config/certs/http_ca.crt` copied out of the cluster. Not needed for Elastic Cloud or a publicly trusted certificate.
- Pages over 100 results skip highlights on Meilisearch and OpenSearch unless you pass `snippets`.

`params` and `filters.raw` go straight to the engine. Flat `params` are Typesense params; key them by engine
for others: `params: {num_typos: 0, meilisearch: {matchingStrategy: 'all'}}`.

### Adding an engine

Implement `reusser\search\engines\EngineInterface` and register it:

```php
use reusser\search\events\RegisterEnginesEvent;
use reusser\search\Plugin;
use yii\base\Event;

Event::on(Plugin::class, Plugin::EVENT_REGISTER_ENGINES, function (RegisterEnginesEvent $event) {
    $event->engines['vespa'] = fn ($settings) => new VespaEngine(/* ... */);
});
```

`tests/Integration/EngineContractTest.php` is the behavior every engine must match; add yours to its dataset.

## Ranking

Each index gets sensible ranking by default, with no config:

- `text_match_type: sum_score`, so a term matching in several fields beats one matching in only one
- field weights from the `queryBy` order (4,2,1…), so a title match beats a body match
- typo matches always included. The Typesense default only adds them when there are under 100 results, which made a filtered search find more than an unfiltered one.
- no typos on numbers. Otherwise "2026" matches every year from 2020 to 2029, and old pages rank with new ones.

Optional `ranking` keys:

| Key | Does |
|---|---|
| `weights` | explicit weights, e.g. `[10, 3, 1]` |
| `priority` | a sortable field that breaks ties first, e.g. a section priority |
| `recency` | a sortable date field that breaks ties next. With `priority` too, both go into one indexed `rankScore` field (priority × 10¹⁰ + timestamp), because Typesense allows only three sort fields and recency used to get dropped when `preferLanguage` was on. Needs a rebuild. |
| `preferLanguage` | a language code ranked first when the query is in Latin script (`'en'`) |
| `languageField` | the field `preferLanguage` checks (default `language`) |

The `sort_by` it builds never has more than 3 fields, the most Typesense allows. Blank queries sort by priority and recency only. Precedence, highest last: ranking, `searchParams`, the `sort` search option, `params`. Set `'ranking' => false` for plain Typesense defaults.

## Synonyms and pins

```php
'synonyms' => [
    ['umc', 'united methodist', 'methodist'],   // every word matches the others
    'donate' => ['donation', 'giving'],          // one-way: "donate" also finds these, not the reverse
],
'pins' => [
    'give' => [123, 456],                         // entry ids shown first for this exact query, in order
    'jobs' => ['pin' => [789], 'hide' => [12]],
],
```

Rebuilds push both, and `typesense/index/rules` pushes changes right away. Only rules with ids starting `cfg-` are managed, so rules added in the Typesense dashboard stay. Pinned hits still respect filters and the site scope (`filter_curated_hits`). Keep synonym groups narrow: a common word ("give", "offering") pulls in large parts of the site.

### Redirects

Some searches have one obvious answer. Send them straight there instead of to a results page:

```php
'redirects' => [
    'jobs' => '/careers',          // exact query (not case-sensitive) => site path or http(s) URL
],
```

Editors can add them in the CP too (a CP redirect replaces a config one for the same query). They don't touch Typesense; the template asks for them before searching:

```twig
{% set redirect = craft.siteSearch.redirectFor('content', keywords) %}
{% if redirect %}{% redirect redirect %}{% endif %}
```

Only redirect queries that can't mean anything else. "Give" probably means the giving page; "worship" doesn't.

### "Showing results for …"

Typesense fixes typos on its own, so a misspelled search usually still finds things. `craft.siteSearch.correction(results, keywords)` returns the query spelled the way the top hits matched it ("lectonary" → "lectionary"), or null when every word matched as typed. Show it so people know what happened:

```twig
{% set corrected = craft.siteSearch.correction(results, keywords) %}
{% if corrected %}<p>Showing results for <strong>{{ corrected }}</strong>.</p>{% endif %}
```

It reads the hits' highlights, so it needs the query fields highlighted (the default).

### Editing in the control panel

Editors can manage synonyms and pins under **Site Search → Promoted results / Similar words / Redirects / Suggested searches** in the CP nav, without a deploy. Give their user group the "Manage search synonyms and pins" permission; the other Site Search pages need the Site Search utility permission. Each save pushes the rules to the search engine right away. CP rules are stored in the database (content, so they work on production with `allowAdminChanges` off) and are added to the config rules; a CP pin replaces a config pin for the same query. The "Found nothing" view under Site Search → Search terms links straight to a new synonym or pin for each query. **Test a search** shows the live top 20 for any query on the selected site, with the synonyms and pin it sets off.

Works with Typesense 29 and 30. On 29 rules are per-collection synonyms and overrides. On 30, where those were replaced, each collection gets its own synonym set and curation set (`<collection>_synonyms`, `<collection>_curations`), created and dropped with it. After upgrading a server to 30, run `typesense/index/rules` (or a rebuild) to recreate the plugin's rules in sets; collections built earlier get their sets linked automatically.

## Semantic search (optional)

Hybrid keyword + meaning search with Typesense's built-in embedding models, for natural-language queries:

```php
'semantic' => [
    'fields' => ['title', 'summary', 'content'],          // embedded by Typesense on import
    'model' => 'ts/paraphrase-multilingual-mpnet-base-v2', // default ts/all-MiniLM-L12-v2 (English only)
    'alpha' => 0.3,                                        // weight of the meaning score, 0–1
    'minWords' => 3,                                       // shorter queries stay keyword-only
],
```

Needs a rebuild. Costs measured on umc1125 (4,068 entries, local Mac): resident memory ~2 GB instead of ~150 MB, rebuild 8 minutes instead of 1.5, about +20 ms per query. Long rebuilds are handled: `rebuild` lifts PHP's time limit, the queue job gets an hour, and collection creates and imports use `writeTimeout` (default 300 s; the first create downloads the model). What it bought there: Korean queries found many more matches (1 → 101) and a few better third-place hits ("prayers for someone who is grieving" → "Planning a Meaningful Service in Times of Grief"); the top two results barely changed, because keyword matches still lead at `alpha: 0.3`.

## Search analytics

Include the beacon on every results page, and give result links a click token:

```twig
{{ include('site-search/track', { index: 'content', query: keywords, result: typesense, page: pageInfo.currentPage }) }}

{% for result in pageEntries %}
    <a href="{{ result.url }}" data-search-click="{{ craft.siteSearch.clickToken('content', keywords, result.id, pageInfo.first + loop.index0) }}">…</a>
{% endfor %}
```

The position counts from 1 across pages: `pageInfo.first + loop.index0` with `{% paginate %}`, otherwise `loop.index` plus the offset. Clicks at position 0 are dropped, so `loop.index0` alone loses every click on the top result.

The search is logged on page 1 only; clicks on any page. It posts the query and result count from the browser, so pages Blitz serves from cache still count. Site Search → Search terms lists, over 7, 30 or 90 days: the most searched queries with their click-through rate and average clicked position; searches with no results; and searches that found results nobody clicked, which usually means the results are wrong. Each row links to the search tester and to a new synonym or pin. Only the lowercased query text is stored, nothing about the visitor. Settings: `analytics` (default `true`) and `analyticsRetentionDays` (default 90, pruned by garbage collection). The beacon sends a token signed with Craft's security key, so it can only log the query and count the server actually rendered. Click tokens are signed per link, so a click can only be logged for an entry that search really returned, at its position. Someone can still replay a token to inflate a real query's numbers, so treat them as a guide.

For "Try searching for" links, `craft.siteSearch.popularSearches('content', 4, ['Fallback', 'Terms'])` returns the current site's most searched queries over 30 days, topped up first from editors' **Suggested searches** (CP, stored in the database, not cached) and then from the fallback list. They show to every visitor, so only vetted ones: searched on at least 3 different days (a burst of replayed beacons doesn't count), found something, 3–40 characters, nothing that looks like an email, link, domain or phone number, and every word appears in an indexed title. Cached for an hour.

## Console

```bash
php craft site-search/index/list
php craft site-search/index/rebuild [--index=content] [--queue]
php craft site-search/index/import  [--index=content]   # upsert into the live collection, no swap
php craft site-search/index/flush   [--index=content]
php craft site-search/index/rules   [--index=content]   # push synonyms and pins without a rebuild
php craft site-search/index/sweep                       # re-sync entries that went live or expired since the last run
php craft site-search/index/check   [--index=content] [--repair]  # compare each index with Craft; exits 1 on drift
```

No save event fires when an entry goes live on a future post date or reaches its expiry date. Schedule `sweep` every 15 minutes in production to catch those; it only touches entries whose dates passed since its last run (an hour back on the first run). A weekly `rebuild --queue` is still a good safety net.

`check` compares the document ids Craft says belong in each index with the ones Typesense has. **Missing** documents should be there but aren't; **stale** ones are still searchable but no longer belong (deleted, disabled, moved). Missing also counts elements your transformer leaves out by returning `false`. `--repair` re-syncs just the drifted elements and exits 1 only if stale documents remain, so `check --repair` works as a daily cron that alerts on failure. Site Search → Indexes shows the same counts with a Repair button.

## Twig

```twig
{% set results = craft.siteSearch.search('content', keywords, {
    page: craft.app.request.pageNum,
    perPage: 20,
    filters: { section: 'news', year: 2024, categories: ['youth', 'faith'], postDate: { '>=': 1700000000 } },
    facets: ['section', 'year'],
    sort: 'postDate:desc',
    with: ['listingImage'],     // eager loading for hydrated elements
    siteId: false,              // default is current site
    params: { num_typos: 1 },   // raw Typesense params, applied last
}) %}

{% for entry in results.elements %}
    <h3>{{ results.safeHighlight(entry.id, 'title') ?? entry.title }}</h3>
{% endfor %}
{# Never output highlight() with |raw: indexed text can contain "<" and Typesense doesn't escape it. #}

{{ results.total }} · page {{ results.page }} of {{ results.totalPages }}
{% for year, count in results.facet('year') %}…{% endfor %}
```

### Keep existing Craft queries, rank with Typesense

To keep `{% paginate %}`, eager loading and existing cards, pass Typesense's ranked ids into a Craft query:

```twig
{% set ts = craft.siteSearch.search('content', keywords, { perPage: 1000, filters: { section: 'news', year: year } }) %}
{% set query = craft.entries.id(ts.ids ?: [0]).fixedOrder() %}
{% if ts.error %}{% set query = craft.entries.section('news').search(keywords) %}{% endif %}
```

If the page shows snippets, add `snippets: { page: craft.app.request.pageNum, perPage: 20 }` (matching the Craft page size). Building snippets from body text for all 1,000 hits was most of the search time; with this option the big search only highlights the first query field and one small extra search, in the same request, fetches full snippets for the page shown. On umc1125 it took a 6-word search from 1.2–2 s to 0.7–0.8 s.

## Filtering

`facetedSearch()` takes the same options as `search()`. Each facet's counts ignore that facet's own filter but keep the others, so every option stays visible after one is picked. It runs as one multi-search request.

```twig
{% set filters = craft.siteSearch.requestFilters('content', { section: 'section', lang: 'language' }) %}
{% set results = craft.siteSearch.facetedSearch('content', keywords, {
    facets: ['section', 'language'],
    filters: filters,
}) %}

{{ include('site-search/filters', {
    result: results, field: 'section', label: 'Type', allLabel: 'All types',
    labels: { pages: 'Page' }, anchor: 'search-results',
}) }}
{{ include('site-search/filters', { result: results, field: 'language', param: 'lang', label: 'Language' }) }}
```

- `requestFilters(index, map)` reads query params as `param => field`, or takes a list of params named like their fields. It only accepts the index's `facet` fields, and only plain strings or lists of strings.
- `site-search/filters` renders one labeled row of links. Each link keeps the other query params and resets paging. A row only shows when there are at least two values. To change the markup, copy the partial to `templates/site-search/filters.twig`. Its classes are `typesenseFilters`, `typesenseFilters__label` and `.count`, and the current link has `aria-current="true"`. The plugin ships no CSS.

## Tests

```bash
vendor/bin/pest --no-progress --compact
# integration suites against real servers (each skips when its env var is unset)
# MEILISEARCH_TEST_URL / MEILISEARCH_TEST_KEY, OPENSEARCH_TEST_URL
# also run the shared contract (tests/Integration/EngineContractTest.php) on those engines
TYPESENSE_TEST_API_KEY=xyz vendor/bin/pest --no-progress --compact --testsuite=Integration
```

The unit tests use `tests/Support/InMemoryEngine`, so they need no Craft app and no network.
