<?php

namespace reusser\typesense\support;

/**
 * Typesense 30 replaced per-collection synonyms and overrides with synonym and curation sets.
 */
final class ServerVersion
{
    /**
     * Unknown or non-numeric versions (nightly builds) are treated as new.
     */
    public static function usesSets(string $version): bool
    {
        if (!preg_match('/^v?(\d+)\./', $version, $m)) {
            return true;
        }

        return (int) $m[1] >= 30;
    }

    /**
     * @param  'synonyms'|'overrides'  $type
     */
    public static function setName(string $collection, string $type): string
    {
        return $collection . ($type === 'synonyms' ? '_synonyms' : '_curations');
    }

    /**
     * @param  'synonyms'|'overrides'  $type
     */
    public static function schemaKey(string $type): string
    {
        return $type === 'synonyms' ? 'synonym_sets' : 'curation_sets';
    }
}
