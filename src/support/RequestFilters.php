<?php

namespace reusser\typesense\support;

/**
 * Reads filters from request params, accepting only facet fields and plain string values.
 */
final class RequestFilters
{
    /**
     * @param  array<string, mixed>  $params  request query params
     * @param  array<int|string, string>  $map  param => field, or a list of params named like their fields
     * @param  string[]  $facetFields
     * @return array<string, string|string[]>
     */
    public static function from(array $params, array $map, array $facetFields): array
    {
        if (array_is_list($map)) {
            $map = array_combine($map, $map);
        }

        $filters = [];
        foreach ($map as $param => $field) {
            if (!in_array($field, $facetFields, true)) {
                continue;
            }

            $value = $params[$param] ?? null;
            if (is_array($value)) {
                $value = array_values(array_filter($value, fn ($v) => is_string($v) && $v !== ''));
            } elseif (is_scalar($value)) {
                $value = (string) $value;
            } else {
                $value = null;
            }

            if ($value !== null && $value !== '' && $value !== []) {
                $filters[$field] = $value;
            }
        }

        return $filters;
    }
}
