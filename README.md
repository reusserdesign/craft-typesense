# Typesense for Craft CMS

Index Craft elements into [Typesense](https://typesense.org), keep them in sync on save, and search them from Twig.
Config-driven: each site declares its indexes in `config/typesense.php`.

- Zero-downtime rebuilds (new collection → alias swap → old collection dropped)
- Sync on save / delete / restore / URI change; bulk ops (resave, Feed Me, bulk actions) collapse into one job
- Drafts, revisions and propagating saves are ignored; elements that stop matching the criteria (disabled, expired, moved section) are removed
- `craft.typesense.search()` returns hydrated elements in relevance order, ids, highlights, facets and paging
- Search failures are logged and return an empty result with `error` set, so templates can fall back to Craft search
- CP utility (Utilities → Typesense) with document counts and rebuild buttons

## Install

```bash
# Local Typesense via Butler
butler install typesense

composer require reusser/craft-typesense
php craft plugin/install typesense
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

`config/typesense.php`:

```php
use craft\elements\Entry;
use craft\helpers\App;
use reusser\typesense\support\ElementText;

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
            'searchParams' => ['query_by_weights' => '3,1'], // defaults for every search
            'sites' => '*',                          // or [1, 2]
        ],
    ],
];
```

After changing a schema or transformer, rebuild.

## Console

```bash
php craft typesense/index/list
php craft typesense/index/rebuild [--index=content] [--queue]
php craft typesense/index/import  [--index=content]   # upsert into the live collection, no swap
php craft typesense/index/flush   [--index=content]
```

Status changes that happen without a save (future post dates, expiry dates) aren't caught by events. Schedule a nightly `rebuild` in production.

## Twig

```twig
{% set results = craft.typesense.search('content', keywords, {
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
{% set ts = craft.typesense.search('content', keywords, { perPage: 250, filters: { section: 'news' } }) %}
{% set query = craft.entries.id(ts.ids ?: [0]).fixedOrder() %}
{% if ts.error %}{% set query = craft.entries.section('news').search(keywords) %}{% endif %}
```

## Tests

```bash
vendor/bin/pest --no-progress --compact
# integration suite against a real node
TYPESENSE_TEST_API_KEY=xyz vendor/bin/pest --no-progress --compact --testsuite=Integration
```

The unit tests use `tests/Support/InMemoryEngine`, so they need no Craft app and no network.
