<?php

namespace reusser\search\support;

/**
 * Synonyms and pins edited in the CP: validates rows and turns them into the same shape as config/site-search.php.
 */
final class RuleRows
{
    public const TYPES = ['synonym', 'pin', 'redirect'];

    /**
     * @return string[]
     */
    public static function words(string $input): array
    {
        $words = array_map(
            fn (string $w) => trim((string) preg_replace('/\s+/u', ' ', $w)),
            preg_split('/[,\n]/', $input) ?: [],
        );

        return array_values(array_filter($words, fn (string $w) => $w !== ''));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{synonyms: array<int|string, string[]>, pins: array<string, array{pin: int[], hide: int[]}>, redirects: array<string, string>}
     */
    public static function toConfig(array $rows): array
    {
        $synonyms = [];
        $pins = [];
        $redirects = [];

        foreach ($rows as $row) {
            $query = self::_query($row['query'] ?? null);

            if ($row['type'] === 'synonym') {
                if ($query === '') {
                    $synonyms[] = array_values($row['words']);
                } else {
                    $synonyms[$query] = array_values($row['words']);
                }
            } elseif ($row['type'] === 'pin') {
                $pins[$query] = [
                    'pin' => array_map('intval', array_values($row['pinIds'] ?? [])),
                    'hide' => array_map('intval', array_values($row['hideIds'] ?? [])),
                ];
            } elseif ($row['type'] === 'redirect' && isset($row['words'][0])) {
                $redirects[$query] = (string) $row['words'][0];
            }
        }

        return ['synonyms' => $synonyms, 'pins' => $pins, 'redirects' => $redirects];
    }

    /**
     * Searches editors suggest when there's too little search data, in list order, without case duplicates.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return string[]
     */
    public static function suggested(array $rows): array
    {
        $terms = [];
        foreach ($rows as $row) {
            $query = trim((string) preg_replace('/\s+/u', ' ', (string) ($row['query'] ?? '')));
            if (($row['type'] ?? null) === 'suggest' && $query !== '') {
                $terms[mb_strtolower($query)] ??= $query;
            }
        }

        return array_values($terms);
    }

    /**
     * Config rules plus CP rules. A CP pin or redirect replaces a config one for the same query.
     *
     * @param  array{synonyms?: array<int|string, string[]>, pins?: array<int|string, mixed>, redirects?: array<string, string>}  $config
     * @param  array{synonyms?: array<int|string, string[]>, pins?: array<int|string, mixed>, redirects?: array<string, string>}  $cp
     * @return array{synonyms: array<int|string, string[]>, pins: array<int|string, mixed>, redirects: array<string, string>}
     */
    public static function merge(array $config, array $cp): array
    {
        $synonyms = $config['synonyms'] ?? [];
        foreach ($cp['synonyms'] ?? [] as $root => $words) {
            if (is_int($root)) {
                $synonyms[] = $words;
            } else {
                $synonyms[$root] = $words;
            }
        }

        $pins = [];
        foreach ([$config['pins'] ?? [], $cp['pins'] ?? []] as $set) {
            foreach ($set as $query => $ids) {
                $pins[self::_query((string) $query)] = $ids;
            }
        }

        $redirects = [];
        foreach ([$config['redirects'] ?? [], $cp['redirects'] ?? []] as $set) {
            foreach ($set as $query => $url) {
                $redirects[self::_query((string) $query)] = (string) $url;
            }
        }

        return ['synonyms' => $synonyms, 'pins' => $pins, 'redirects' => $redirects];
    }

    /**
     * The URL to send an exact search to, if a redirect rule covers it.
     *
     * @param  array{redirects?: array<string, string>}  $rules  config-shaped
     */
    public static function redirectFor(array $rules, string $query): ?string
    {
        $query = self::_query($query);
        foreach ($rules['redirects'] ?? [] as $ruleQuery => $url) {
            if (self::_query((string) $ruleQuery) === $query && $query !== '') {
                return $url;
            }
        }

        return null;
    }

    /**
     * Site-relative paths and http(s) URLs only.
     */
    public static function isSafeUrl(string $url): bool
    {
        return (bool) preg_match('#^(/(?!/)|https?://)\S*$#i', $url);
    }

    /**
     * Which synonym groups and pin a query sets off, for the CP search tester. Mirrors Typesense: a multi-way
     * group fires when any of its words appears in the query, a one-way group only on its root, and a pin
     * only on the exact query.
     *
     * @param  array{synonyms?: array<int|string, string[]>, pins?: array<int|string, mixed>}  $rules  config-shaped
     * @return array{synonyms: array<int, string[]>, pin: array{pin: int[], hide: int[]}|null}
     */
    public static function matching(array $rules, string $query): array
    {
        $query = self::_query($query);
        $padded = ' ' . $query . ' ';
        $contains = fn (string $term) => str_contains($padded, ' ' . self::_query($term) . ' ');

        $synonyms = [];
        foreach ($rules['synonyms'] ?? [] as $root => $words) {
            if (is_string($root)) {
                if ($contains($root)) {
                    $synonyms[] = array_merge([$root], array_values($words));
                }
            } elseif (array_filter($words, $contains)) {
                $synonyms[] = array_values($words);
            }
        }

        $pin = null;
        foreach ($rules['pins'] ?? [] as $pinQuery => $ids) {
            if (self::_query((string) $pinQuery) === $query) {
                $pin = [
                    'pin' => array_map('intval', array_values(array_is_list($ids) ? $ids : ($ids['pin'] ?? []))),
                    'hide' => array_map('intval', array_values(array_is_list($ids) ? [] : ($ids['hide'] ?? []))),
                ];
            }
        }

        return ['synonyms' => $synonyms, 'pin' => $pin];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, string>  attribute => message
     */
    public static function validate(array $row): array
    {
        $type = $row['type'] ?? null;
        $query = self::_query($row['query'] ?? null);

        if ($type === 'synonym') {
            $min = $query === '' ? 2 : 1;

            return count($row['words'] ?? []) < $min
                ? ['words' => $query === '' ? 'Enter at least two words.' : 'Enter at least one word.']
                : [];
        }

        if ($type === 'pin') {
            $errors = [];
            if ($query === '') {
                $errors['query'] = 'Enter the search query.';
            }
            if (empty($row['pinIds']) && empty($row['hideIds'])) {
                $errors['pinIds'] = 'Choose entries to pin or hide.';
            }

            return $errors;
        }

        if ($type === 'redirect') {
            $errors = [];
            if ($query === '') {
                $errors['query'] = 'Enter the search query.';
            }
            $url = (string) ($row['words'][0] ?? '');
            if (!self::isSafeUrl($url)) {
                $errors['words'] = 'Enter a path starting with / or a full http(s) URL.';
            }

            return $errors;
        }

        if ($type === 'suggest') {
            return $query === '' ? ['query' => 'Enter the search to suggest.'] : [];
        }

        return ['type' => 'Unknown rule type.'];
    }

    private static function _query(mixed $query): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $query)));
    }
}
