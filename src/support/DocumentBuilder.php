<?php

namespace reusser\typesense\support;

final class DocumentBuilder
{
    /**
     * @param  array<string, mixed>|false|null  $transformed
     * @return array<string, mixed>|null
     */
    public static function build(array|false|null $transformed, int $elementId, int $siteId): ?array
    {
        if (!is_array($transformed)) {
            return null;
        }

        return $transformed + [
            'id' => self::id($elementId, $siteId),
            'elementId' => $elementId,
            'siteId' => $siteId,
        ];
    }

    public static function id(int $elementId, int $siteId): string
    {
        return "$elementId-$siteId";
    }
}
