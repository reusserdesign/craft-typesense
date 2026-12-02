<?php

namespace reusser\typesense\support;

/**
 * "Showing results for …" when Typesense's typo tolerance did the work. Reads the tokens the top hits matched
 * and swaps each typed word that matched nothing as typed for the closest matched token.
 */
final class Correction
{
    private const TOP_HITS = 5;

    /**
     * @param  array<int, array<string, mixed>>  $hits
     */
    public static function suggest(string $query, array $hits): ?string
    {
        $words = preg_split('/\s+/u', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || $hits === []) {
            return null;
        }

        $tokens = [];
        foreach (array_slice($hits, 0, self::TOP_HITS) as $hit) {
            foreach ($hit['highlight'] ?? [] as $field) {
                foreach (self::_matched($field) as $token) {
                    $token = mb_strtolower($token);
                    $tokens[$token] = ($tokens[$token] ?? 0) + 1;
                }
            }
        }
        if ($tokens === []) {
            return null;
        }

        $changed = false;
        foreach ($words as $i => $word) {
            if (self::_matchedAsTyped($word, $tokens)) {
                continue;
            }
            $best = self::_closest($word, $tokens);
            if ($best !== null) {
                $words[$i] = $best;
                $changed = true;
            }
        }

        return $changed ? implode(' ', $words) : null;
    }

    /**
     * @return string[]
     */
    private static function _matched(mixed $field): array
    {
        if (!is_array($field)) {
            return [];
        }
        if (isset($field['matched_tokens'])) {
            return array_filter(self::_flatten($field['matched_tokens']), 'is_string');
        }

        // Array fields highlight as a list of per-value maps
        return array_merge(...array_map(self::_matched(...), array_values($field)) ?: [[]]);
    }

    /**
     * @return mixed[]
     */
    private static function _flatten(mixed $value): array
    {
        return is_array($value) ? array_merge(...array_map(self::_flatten(...), array_values($value)) ?: [[]]) : [$value];
    }

    /**
     * @param  array<string, int>  $tokens
     */
    private static function _matchedAsTyped(string $word, array $tokens): bool
    {
        foreach (array_keys($tokens) as $token) {
            if ($token === $word || str_starts_with((string) $token, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, int>  $tokens  token => times seen
     */
    private static function _closest(string $word, array $tokens): ?string
    {
        $max = mb_strlen($word) <= 4 ? 1 : 2;
        $best = null;
        $bestScore = null;

        foreach ($tokens as $token => $count) {
            $token = (string) $token;
            $distance = levenshtein($word, $token);
            // Typesense counts a transposition as one typo
            if ($distance > $max && !self::_transposed($word, $token)) {
                continue;
            }
            $score = [min($distance, $max), -$count];
            if ($bestScore === null || $score < $bestScore) {
                [$best, $bestScore] = [$token, $score];
            }
        }

        return $best;
    }

    private static function _transposed(string $a, string $b): bool
    {
        if (strlen($a) !== strlen($b)) {
            return false;
        }
        $diff = [];
        for ($i = 0; $i < strlen($a); $i++) {
            if ($a[$i] !== $b[$i]) {
                $diff[] = $i;
            }
        }

        return count($diff) <= 4 && count_chars($a, 1) === count_chars($b, 1);
    }
}
