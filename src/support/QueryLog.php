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

    /**
     * Signs what the server found, so the beacon can't report a different query or count.
     * The token is fixed per page, so it still works when Blitz serves the HTML from cache.
     */
    public static function sign(string $index, string $query, int $found, string $key): string
    {
        // Same shape as 1.2, so tokens already in cached pages stay valid
        return self::_seal([$index, $query, $found], $key);
    }

    /**
     * @return array{index: string, q: string, found: int}|null
     */
    public static function verify(string $token, string $key): ?array
    {
        $data = self::_open($token, $key);
        if ($data === null || count($data) !== 3 || !is_string($data[0]) || !is_string($data[1]) || !is_int($data[2])) {
            return null;
        }

        return ['index' => $data[0], 'q' => $data[1], 'found' => $data[2]];
    }

    /**
     * Signs one result link, so a click can only be logged for an entry the search really returned, at its position.
     */
    public static function signClick(string $index, string $query, int $elementId, int $position, string $key): string
    {
        return self::_seal(['c', $index, $query, $elementId, $position], $key);
    }

    /**
     * @return array{index: string, q: string, elementId: int, position: int}|null
     */
    public static function verifyClick(string $token, string $key): ?array
    {
        $data = self::_open($token, $key);
        if ($data === null || count($data) !== 5 || $data[0] !== 'c' || !is_string($data[1]) || !is_string($data[2]) || !is_int($data[3]) || !is_int($data[4])) {
            return null;
        }

        return ['index' => $data[1], 'q' => $data[2], 'elementId' => $data[3], 'position' => $data[4]];
    }

    /**
     * @param  array<int, mixed>  $data
     */
    private static function _seal(array $data, string $key): string
    {
        $body = self::_encode((string) json_encode($data));

        return $body . '.' . self::_encode(hash_hmac('sha256', $body, $key, true));
    }

    /**
     * @return array<int, mixed>|null
     */
    private static function _open(string $token, string $key): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || !hash_equals(self::_encode(hash_hmac('sha256', $parts[0], $key, true)), $parts[1])) {
            return null;
        }

        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);

        return is_array($data) && array_is_list($data) ? $data : null;
    }

    private static function _encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
