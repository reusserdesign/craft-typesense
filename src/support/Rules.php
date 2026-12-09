<?php

namespace reusser\typesense\support;

use InvalidArgumentException;

/**
 * Turns `synonyms` and `pins` from config/typesense.php into Typesense synonym and override payloads.
 * Ids start with `cfg-` so a sync only replaces rules that came from config.
 */
final class Rules
{
    public const PREFIX = 'cfg-';

    /**
     * @param  array<int|string, mixed>  $config  from config, so checked here: a list of words that all mean the same, or root => words it also matches
     * @return array<string, array<string, mixed>>
     */
    public static function synonyms(array $config): array
    {
        $rules = [];

        foreach ($config as $root => $words) {
            if (!is_array($words)) {
                throw new InvalidArgumentException('Typesense synonyms must be lists of words.');
            }

            $words = array_values(array_filter(array_map(self::_term(...), $words)));
            $rule = is_string($root) ? ['root' => self::_term($root), 'synonyms' => $words] : ['synonyms' => $words];

            if (count($words) < (is_string($root) ? 1 : 2)) {
                throw new InvalidArgumentException('Typesense synonym group "' . implode(', ', $words) . '" needs more words.');
            }

            $rules[self::PREFIX . 'syn-' . substr(md5((string) json_encode($rule)), 0, 12)] = $rule;
        }

        return $rules;
    }

    /**
     * @param  array<string, int[]|array{pin?: int[], hide?: int[]}>  $config  query => element ids to put first, in order
     * @param  int[]  $siteIds
     * @return array<string, array<string, mixed>>
     */
    public static function overrides(array $config, array $siteIds): array
    {
        $rules = [];

        foreach ($config as $query => $ids) {
            $query = self::_term((string) $query);
            $pin = array_is_list($ids) ? $ids : ($ids['pin'] ?? []);
            $hide = array_is_list($ids) ? [] : ($ids['hide'] ?? []);

            // The same element on each site shares a position; the search's siteId filter keeps one
            $rule = ['rule' => ['query' => $query, 'match' => 'exact']];
            foreach (array_values($pin) as $i => $elementId) {
                foreach ($siteIds as $siteId) {
                    $rule['includes'][] = ['id' => DocumentBuilder::id((int) $elementId, $siteId), 'position' => $i + 1];
                }
            }
            foreach ($hide as $elementId) {
                foreach ($siteIds as $siteId) {
                    $rule['excludes'][] = ['id' => DocumentBuilder::id((int) $elementId, $siteId)];
                }
            }

            $slug = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', $query), '-');
            $id = self::PREFIX . 'pin-' . $slug;
            if (isset($rules[$id]) || $slug !== $query) {
                $id .= '-' . substr(md5($query), 0, 6);
            }

            $rules[$id] = $rule;
        }

        return $rules;
    }

    /**
     * Ids of config rules the engine has that config no longer wants. Rules without the prefix were added by
     * hand and stay.
     *
     * @param  string[]  $existing
     * @param  array<string, mixed>  $wanted  id => rule
     * @return string[]
     */
    public static function stale(array $existing, array $wanted): array
    {
        return array_values(array_filter(
            $existing,
            fn (string $id) => str_starts_with($id, self::PREFIX) && !isset($wanted[$id]),
        ));
    }

    private static function _term(string $term): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $term)));
    }
}
