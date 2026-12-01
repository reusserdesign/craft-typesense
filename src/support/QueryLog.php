<?php

namespace reusser\typesense\support;

final class QueryLog
{
    public const MAX_LENGTH = 100;

    /**
     * Lowercased, single-spaced and capped, so "Easter " and "easter" count together. Null when too short to matter.
     */
    public static function normalize(?string $query): ?string
    {
        $query = (string) preg_replace('/[\p{C}\s]+/u', ' ', (string) $query);
        $query = mb_substr(mb_strtolower(trim($query)), 0, self::MAX_LENGTH);

        return mb_strlen($query) >= 2 ? $query : null;
    }
}
