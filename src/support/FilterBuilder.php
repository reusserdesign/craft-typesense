<?php

namespace reusser\typesense\support;

use InvalidArgumentException;

/**
 * Turns ['field' => value] into a Typesense filter_by string.
 *
 * - scalar     => field:=`value`
 * - int/float  => field:=value
 * - list       => field:=[`a`,`b`]
 * - ['>=' => n] => field:>=n
 * - 'raw' key  => appended verbatim
 */
final class FilterBuilder
{
    private const OPERATORS = ['=', '!=', '>', '>=', '<', '<='];

    /**
     * @param  array<string, mixed>  $filters
     */
    public static function build(array $filters): string
    {
        $parts = [];

        foreach ($filters as $field => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if ($field === 'raw') {
                $parts[] = (string) $value;

                continue;
            }

            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $field)) {
                throw new InvalidArgumentException("Invalid filter field \"$field\".");
            }

            if (is_array($value) && array_is_list($value)) {
                $parts[] = sprintf('%s:=[%s]', $field, implode(',', array_map(self::_value(...), $value)));

                continue;
            }

            if (is_array($value)) {
                foreach ($value as $operator => $operand) {
                    if (!in_array($operator, self::OPERATORS, true)) {
                        throw new InvalidArgumentException("Invalid filter operator \"$operator\".");
                    }
                    $parts[] = sprintf('%s:%s%s', $field, $operator, self::_value($operand));
                }

                continue;
            }

            $parts[] = sprintf('%s:=%s', $field, self::_value($value));
        }

        return implode(' && ', $parts);
    }

    private static function _value(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            default => '`' . str_replace('`', '', (string) $value) . '`',
        };
    }
}
