<?php

/**
 * Typesense indexes for this site. Example from umc1125; adapt section handles, fields and priorities per site.
 *
 * After changing a schema or transformer: `php craft typesense/index/rebuild`
 */

use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\helpers\App;
use reusser\typesense\support\ElementText;
use reusser\typesense\support\Language;

// worshipSections are fragments of a worship service; their text is folded into the parent `worship` doc instead.
$noIndexSections = ['search', 'worshipSections'];

/** Tie-breaker after text relevance: higher wins between equally good matches. */
$sectionPriority = [
    'pages' => 5,
    'articles' => 4,
    'blogPostings' => 4,
    'newsArticles' => 3,
    'webinars' => 3,
    'worshipSeries' => 3,
    'worship' => 2,
    'jobPostings' => 2,
    'persons' => 1,
];

/** Category relation field per section, indexed as `categories` (slugs). */
$categoryFields = [
    'blogPostings' => 'blogPostingsCategories',
    'newsArticles' => 'newsArticlesCategories',
    'articles' => 'articlesCategories',
    'jobPostings' => 'jobPostingsCategories',
];

return [
    'host' => App::env('TYPESENSE_HOST') ?: 'localhost',
    'port' => App::env('TYPESENSE_PORT') ?: '8108',
    'protocol' => App::env('TYPESENSE_PROTOCOL') ?: 'http',
    'apiKey' => App::env('TYPESENSE_API_KEY') ?: '',
    'indexPrefix' => App::env('TYPESENSE_INDEX_PREFIX') ?: '',
    // Sync inline locally so edits show up immediately; queue everywhere else.
    'queue' => App::env('CRAFT_ENVIRONMENT') !== 'local',

    'indexes' => [
        // Every entry with a public URL. Powers site search, the search modal and listing keyword search.
        'content' => [
            'elementType' => Entry::class,
            'criteria' => fn (EntryQuery $query) => $query
                ->section(array_merge(['not'], $noIndexSections))
                ->uri(':notempty:'),
            'transformer' => function (Entry $entry) use ($categoryFields, $sectionPriority) {
                if (!$entry->getUrl()) {
                    return false;
                }

                $section = $entry->getSection();
                $categoryField = $categoryFields[$section?->handle] ?? null;
                $categories = $categoryField && $entry->getFieldLayout()?->getFieldByHandle($categoryField)
                    ? $entry->getFieldValue($categoryField)->collect()->pluck('slug')->all()
                    : [];

                $content = ElementText::keywords($entry, ['summary']);

                // Editor-set language wins. Many older Korean/Japanese entries have none set, so fall back to the
                // script the title and summary are written in, then English.
                $language = $entry->getFieldLayout()?->getFieldByHandle('primaryContentLanguage')
                    ? (string) ($entry->getFieldValue('primaryContentLanguage')?->value ?? '')
                    : '';
                $language = $language ?: (Language::detectScript($entry->title . ' ' . $content) ?? 'en');

                return [
                    'title' => (string) $entry->title,
                    'summary' => strip_tags((string) ($entry->getFieldLayout()?->getFieldByHandle('summary') ? $entry->getFieldValue('summary') : '')),
                    'content' => mb_substr(trim($content), 0, 60000),
                    'priority' => $sectionPriority[$section?->handle] ?? 0,
                    'section' => (string) $section?->handle,
                    'sectionName' => (string) $section?->name,
                    'type' => $entry->getType()->handle,
                    'url' => $entry->getUrl(),
                    'postDate' => $entry->postDate?->getTimestamp() ?? 0,
                    'year' => (int) ($entry->postDate?->format('Y') ?? 0),
                    'categories' => $categories,
                    'language' => $language,
                ];
            },
            'schema' => [
                'fields' => [
                    ['name' => 'title', 'type' => 'string'],
                    ['name' => 'summary', 'type' => 'string', 'optional' => true],
                    ['name' => 'content', 'type' => 'string', 'optional' => true],
                    ['name' => 'section', 'type' => 'string', 'facet' => true],
                    ['name' => 'sectionName', 'type' => 'string', 'index' => false, 'optional' => true],
                    ['name' => 'type', 'type' => 'string', 'facet' => true],
                    ['name' => 'url', 'type' => 'string', 'index' => false, 'optional' => true],
                    ['name' => 'postDate', 'type' => 'int64', 'sort' => true],
                    ['name' => 'priority', 'type' => 'int32', 'sort' => true],
                    ['name' => 'year', 'type' => 'int32', 'facet' => true],
                    ['name' => 'language', 'type' => 'string', 'facet' => true],
                    ['name' => 'categories', 'type' => 'string[]', 'facet' => true, 'optional' => true],
                ],
            ],
            // Order matters: earlier fields weigh more.
            'queryBy' => ['title', 'summary', 'content'],
            // Editing a worship section changes its parent worship doc.
            'dependents' => fn ($element) => $element instanceof Entry && $element->getSection()?->handle === 'worshipSections'
                ? Entry::find()->section('worship')->relatedTo(['targetElement' => $element, 'field' => 'worshipSections'])->status(null)->all()
                : [],
            'searchParams' => fn (string $query) => [
                // Latin-script query on an English site: English first. Korean/Japanese articles often include
                // English titles ("부활절 설교 Easter Sunday Sermon") and would otherwise rank among English results.
                // Other scripts (부활절, イースター): plain relevance, so English entries that happen to contain
                // the term don't bury the native-language ones.
                // Relevance before recency/priority: bucketing relevance let recency beat clear title matches.
                // Typesense allows 3 sort fields.
                'sort_by' => Language::isLatin($query)
                    ? '_eval(language:=en):desc,_text_match:desc,priority:desc'
                    : '_text_match:desc,priority:desc,postDate:desc',
                // Add up scores across fields so a title match beats a body-only match.
                'text_match_type' => 'sum_score',
                'query_by_weights' => '4,2,1',
                // Always include typo matches (they still rank below exact ones). The default only adds them under
                // 100 results, so the same query found more once a filter narrowed it and filter counts didn't add up.
                // Also catches content with real-world typos ("prayr").
                'typo_tokens_threshold' => 100000,
                'highlight_affix_num_tokens' => 12,
            ],
        ],
    ],
];
