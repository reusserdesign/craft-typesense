---
name: craft-typesense
description: Add Typesense site search to a Craft CMS 5 site with the reusser/craft-typesense plugin. Covers local Typesense through Butler, installing the plugin, writing config/site-search.php (index, transformer, schema, ranking), replacing the search page, search-modal suggestions and listing keyword search, content-type and language filter pills, falling back to Craft search, Blitz, and production setup with a scheduled sweep. Use whenever someone wants better, faster or typo-tolerant search on a Craft site, says "add typesense", "set up typesense", "replace craft search", "search is slow or bad", wants faceted or filterable search results, or is debugging ranking, missing results, odd snippets or stale results in an existing craft-typesense setup — even if they don't name the plugin.
---

# Typesense on a Craft site

`reusser/craft-typesense` indexes Craft elements into Typesense, keeps them in sync on save, and searches from Twig. The site owns what gets indexed, in `config/site-search.php`. The plugin handles sync, rebuilds and search. The plugin's `README.md` lists every option. This skill is the order to do things in, plus the problems we hit on the first site (umc1125).

Rendering stays server-side: Typesense returns ranked ids, then Craft loads the entries with `craft.entries.id(ids).fixedOrder()`. That keeps the site's existing cards, pagination, eager loading and Blitz caching, and the browser never sees an API key. Don't switch to client-side InstantSearch unless the project specifically asks for it.

## 1. Look before building

Check these on the site first, because they shape the config:

- **Sections with URLs**: `uriFormat` in `config/project/sections/*.yaml`. Only elements with detail pages belong in site search, since a result with no link is a dead end. Calendar events and other non-entry elements often have no URLs; check that before promising them.
- **Current search**: the search template, any AJAX suggestions endpoint, and listing keyword filters (`grep -rn "\.search(" templates`). Keep their URL params and HTML so the front-end JS stays unchanged.
- **Fragments**: sections that hold pieces of a page, like matrix-ish child entries or "sections" of a worship service. Fold their text into the parent document rather than indexing them separately (see `dependents`).
- **Language**: whether there's a language field (umc1125 used `primaryContentLanguage`), or content in non-Latin scripts.
- **Blitz**: `config/blitz.php`. Search pages vary by query string; `/ajax/` is usually excluded.

## 2. Local Typesense

```bash
butler install typesense         # Typesense 29, http://localhost:8108
ps aux | grep -o "api-key=[^ ]*" # the admin key Butler started it with
```

`.env` (and the same keys with no values in `.env.example`):

```dotenv
TYPESENSE_HOST="localhost"
TYPESENSE_PORT="8108"
TYPESENSE_PROTOCOL="http"
TYPESENSE_API_KEY="…"
TYPESENSE_INDEX_PREFIX="local_"   # different per environment if they share a cluster
```

## 3. Install

```bash
composer config repositories.craft-typesense vcs git@github.com:reusserdesign/craft-typesense.git
composer require reusser/craft-search
php craft plugin/install site-search
```

Prefix with `butler` if the shell hasn't picked up Butler's shims.

## 4. config/site-search.php

Start from `references/config-example.php`, a working copy of umc1125's config with comments. Adapt it rather than starting from scratch. It already contains the ranking fixes below.

What to change per site:

- **`criteria`**: which sections to include. Exclude the search page itself and any fragment sections. `->uri(':notempty:')` limits it to entries with detail pages.
- **`transformer`**: returns the document, or `false` to skip the element. Use `ElementText::keywords($entry, ['summary'])` for body text: it walks matrix and CKEditor fields and skips relation fields and SEOmatic fields. Those were the source of junk snippets like "Media (Root)". Cap long text (`mb_substr(…, 0, 60000)`).
- **`schema`**: every field the transformer returns. Mark fields you filter on `facet`, fields you sort on `sort`, and display-only fields `index: false`. The plugin adds `elementId` and `siteId` itself.
- **`$sectionPriority`**: a tie-breaker between equally relevant matches (pages and articles ahead of people). Ask the client or content strategist if it isn't obvious.
- **Folded-in text**: when a parent's document includes child entries' text (umc1125's worship sections), that loop lives in the transformer. `ElementText` skips relation fields, so it won't pick the text up on its own.
- **`dependents`**: when saving element A changes document B (a fragment's text lives in its parent), return B so it gets re-synced. When folding in children, only include live ones from the same site. Otherwise disabled content leaks into the parent's text.
- **`synonyms` / `pins`**: start small and base them on real queries (see Analytics). Since v1.4 editors can add them in the CP (Search rules, permission "Manage search synonyms and pins"); keep config for the ones developers own. Check a group's effect before keeping it: compare `found` with `enable_synonyms=false`. On umc1125, adding "give" and "offering" took "donate" from 63 to 1,697 results, so that group became one-way.
- **`redirects`**: exact query => URL for searches with one obvious answer ("jobs" => /careers). Templates call `craft.siteSearch.redirectFor(index, q)` before searching. Editors can add them in the CP. Don't redirect ambiguous words.
- **Typo notice**: `craft.siteSearch.correction(results, q)` gives the query spelled as the top hits matched it, for a "Showing results for …" line. Null when nothing was corrected.
- **`queue`**: set to `false` locally so edits show up right away, and `true` elsewhere.

Then rebuild and sanity-check:

```bash
php craft site-search/index/rebuild
php craft site-search/index/list    # the document count should be close to the number of entries with URLs
```

### Ranking settings that matter

Since v1.1 the plugin applies the first three by default. Set the `ranking` key on the index for `priority`, `recency` and `preferLanguage`, and don't hand-write `sort_by`. They came from real bad results on umc1125:

| Setting | Why |
|---|---|
| `text_match_type: sum_score` + `query_by_weights` such as `4,2,1` (title, summary, content) | Otherwise any field that matches counts the same, and a body-only match ties a title match. |
| `_text_match:desc` as the first sort key | Sorting relevance into buckets first let recency push strong title matches down. |
| `typo_tokens_threshold: 100000` | The default only adds typo matches when there are under 100 results. A filtered search then found more than the unfiltered one, and the filter counts didn't add up. It also catches real typos in the content. |
| Make `searchParams` a function of the query and put `_eval(language:=en):desc` first only when `Language::isLatin($query)` | It keeps Korean or Japanese articles with English titles out of English results, without burying them when someone searches in Korean. Typesense allows at most 3 sort fields. |

For a language field: use the editor's value first, then `Language::detectScript($title . ' ' . $content)`, then `'en'`. Script detection can't tell Latin-script languages apart; Spanish only gets tagged from the editor's field.

## 5. Templates

`references/templates.md` has the code for each piece:

- **Search page**: fetch up to 1,000 ranked ids with facets (`perPage` over 250 is split into chunks in one request), then `craft.entries.id(ids ?: [0]).fixedOrder()` and paginate as before. Pass `[0]` for an empty list, because an empty `id()` returns everything.
- **Fallback**: if `typesense.error` isn't null, use the old Craft `.search()` query. Search keeps working while Typesense is down.
- **Snippets**: use `typesense.safeHighlight(id, field)`, never `highlight()|raw`. It escapes everything and lets through only bare `<mark>` tags. `striptags('<mark>')|raw` is an XSS hole.
- **Filter pills** (content type, language): use `craft.siteSearch.facetedSearch()` with `craft.siteSearch.requestFilters()`. Each row's counts ignore that row's own filter, so every option stays visible, in one request. Use the `site-search/filters` partial, or the site's own markup. Give each row a visible label, and make the rows look different, or people can't tell which one they're clicking.
- **Suggestions endpoint**: `craft.siteSearch.search('content', q, { perPage: 5 })`, keeping its existing HTML.
- **Analytics**: include `site-search/track` on every results page (pass `page`), and put `data-search-click` with `craft.siteSearch.clickToken()` on result links. Its position counts from 1 (`pageInfo.first + loop.index0`); position 0 is dropped, so `loop.index0` alone loses every top-result click. After a few weeks, check Utilities → Site Search → No results; each row links to a new synonym or pin.
- **Listings**: only use Typesense when there are keywords: `.search(ids is null ? keywords : null).id(ids).fixedOrder(ids is not null)`. With no keywords, the plain Craft query is cheaper and keeps its own sort order.

## 6. Tests and checks

- Run the plugin's own tests from its repo: `vendor/bin/pest --no-progress --compact`. The integration suite runs when `TYPESENSE_TEST_API_KEY` is set.
- In the browser (Playwright works well), try:
  - an exact title
  - a misspelling
  - a term that only appears in the body
  - a non-English query, if the site has non-English content
  - each filter pill: its count should match the number of results it returns
  - the suggestions modal
  - a listing with keywords, a year and a category set together
- In the CP: save, disable and delete an entry, and check that the change shows up in search.

## 7. Production

- Point `TYPESENSE_*` at the production cluster, with a different `TYPESENSE_INDEX_PREFIX` for each environment.
- After deploying: `php craft plugin/install site-search` (or apply project config), then `php craft site-search/index/rebuild`.
- Make sure a queue runner is running.
- Schedule `php craft site-search/index/sweep` every 15 minutes. No save event fires when an entry goes live or expires on its date; the sweep re-syncs just those entries. Add a weekly `php craft site-search/index/rebuild --queue` as a safety net.
- Schedule `php craft site-search/index/check --repair` daily with failure alerts. It re-syncs anything missing or stale and exits 1 if stale documents remain.
- Utilities → Site Search in the CP shows document, missing and stale counts, with repair and rebuild buttons.

## Troubleshooting

| Symptom | Likely cause |
|---|---|
| A filter's count doesn't match its results | `typo_tokens_threshold` is still the default |
| Recent but weak matches rank above exact titles | Relevance isn't the first sort key, or `sum_score` isn't set |
| Snippets start with tag or asset titles, or words run together ("creation.Light") | A custom transformer that doesn't use `ElementText` |
| Results from another language rank high | Language isn't indexed, or the `_eval` sort isn't conditional on the query's script |
| An edit doesn't show up | The queue isn't running, `sync` is false, or the element no longer matches `criteria` (it was removed from the index, which is expected) |
| Rebuild error "collection already exists" | Back-to-back rebuilds; fixed in the plugin with a random suffix, so update the plugin |
