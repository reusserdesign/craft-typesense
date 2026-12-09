<?php

namespace reusser\search\support;

use InvalidArgumentException;

/**
 * Reads the engine-neutral `filters` option (see FilterBuilder) into [field, operator, value] parts, so each
 * engine only has to write them in its own syntax. Operator is one of = != > >= < <= or `in` (value is a list).
 * `raw` isn't a part; engines append it verbatim.
 */
final class FilterParts
{
    private const OPERATORS = ['=', '!=', '>', '>=', '<', '<='];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array{0: string, 1: string, 2: mixed}>
     */
    public static function parse(array $filters): array
    {
        $parts = [];

        foreach ($filters as $field => $value) {
            if ($field === 'raw' || $value === null || $value === '' || $value === []) {
                continue;
            }

            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', (string) $field)) {
                throw new InvalidArgumentException("Invalid filter field \"$field\".");
            }

            if (is_array($value) && array_is_list($value)) {
                $parts[] = [(string) $field, 'in', $value];

                continue;
            }

            if (is_array($value)) {
                foreach ($value as $operator => $operand) {
                    if (!in_array($operator, self::OPERATORS, true)) {
                        throw new InvalidArgumentException("Invalid filter operator \"$operator\".");
                    }
                    $parts[] = [(string) $field, (string) $operator, $operand];
                }

                continue;
            }

            $parts[] = [(string) $field, '=', $value];
        }

        return $parts;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public static function raw(array $filters): ?string
    {
        $raw = $filters['raw'] ?? null;

        return $raw === null || $raw === '' ? null : (string) $raw;
    }
}
