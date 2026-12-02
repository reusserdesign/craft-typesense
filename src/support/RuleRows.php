<?php

namespace reusser\typesense\support;

/**
 * Synonyms and pins edited in the CP: validates rows and turns them into the same shape as config/typesense.php.
 */
final class RuleRows
{
    public const TYPES = ['synonym', 'pin'];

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
     * @return array{synonyms: array<int|string, string[]>, pins: array<string, array{pin: int[], hide: int[]}>}
     */
    public static function toConfig(array $rows): array
    {
        $synonyms = [];
        $pins = [];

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
            }
        }

        return ['synonyms' => $synonyms, 'pins' => $pins];
    }

    /**
     * Config rules plus CP rules. A CP pin replaces a config pin for the same query.
     *
     * @param  array{synonyms?: array<int|string, string[]>, pins?: array<int|string, mixed>}  $config
     * @param  array{synonyms?: array<int|string, string[]>, pins?: array<int|string, mixed>}  $cp
     * @return array{synonyms: array<int|string, string[]>, pins: array<int|string, mixed>}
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

        return ['synonyms' => $synonyms, 'pins' => $pins];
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

        return ['type' => 'Unknown rule type.'];
    }

    private static function _query(mixed $query): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $query)));
    }
}
