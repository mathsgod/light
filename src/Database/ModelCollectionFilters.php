<?php

declare(strict_types=1);

namespace Light\Framework\Database;

use GraphQL\Error\UserError;

final class ModelCollectionFilters
{
    public static function compile(mixed $filters, array $columns, callable $canRead): array
    {
        if ($filters === null || $filters === []) {
            return ['', []];
        }
        if (!is_array($filters) || count($filters) > 32) {
            throw new UserError('Provide filters as an object with up to 32 fields.');
        }
        $conditions = [];
        $parameters = [];
        foreach ($filters as $name => $operators) {
            if (!isset($columns[$name]) || !$canRead($name)) {
                throw new UserError('Choose a readable, filterable field.');
            }
            if (!is_array($operators) || $operators === [] || count($operators) > 5) {
                throw new UserError('Choose a filter operator for each field.');
            }
            $column = $columns[$name];
            $expression = $column['expression'] ?? null;
            $sql = $expression === null ? Sql::identifier($name) : "($expression->sql)";
            $type = self::type($column);
            foreach ($operators as $operator => $value) {
                if ($operator === 'contains' && $type === 'string' && is_string($value)) {
                    $conditions[] = "LOCATE(?, $sql) > 0";
                    array_push($parameters, $value, ...($expression->parameters ?? []));
                    continue;
                }
                if (!in_array($operator, ['eq', 'in', 'gte', 'lte'], true)
                    || (in_array($operator, ['gte', 'lte'], true) && $type === 'boolean')) {
                    throw new UserError('This filter operator is unavailable for the field.');
                }
                array_push($parameters, ...($expression->parameters ?? []));
                if ($operator === 'eq' && $value === null) {
                    $conditions[] = "$sql IS NULL";
                } elseif ($operator === 'in') {
                    if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > 100) {
                        throw new UserError('Use a list of one to 100 values for in.');
                    }
                    $operands = array_map(fn ($item) => self::operand($item, $type), $value);
                    $conditions[] = "$sql IN (" . implode(', ', array_column($operands, 0)) . ')';
                    array_push($parameters, ...array_column($operands, 1));
                } else {
                    [$placeholder, $parameter] = self::operand($value, $type);
                    $comparison = ['eq' => '=', 'gte' => '>=', 'lte' => '<='][$operator];
                    $conditions[] = "$sql $comparison $placeholder";
                    $parameters[] = $parameter;
                }
            }
        }
        return [' WHERE ' . implode(' AND ', $conditions), $parameters];
    }

    private static function type(array $column): string
    {
        return $column['virtualType'] ?? match ($column['type']) {
            'tinyint' => $column['declaration'] === 'tinyint(1)' ? 'boolean' : 'integer',
            'smallint', 'mediumint', 'int', 'bigint' => 'integer',
            'decimal' => 'decimal',
            'float', 'double' => 'float',
            default => 'string',
        };
    }

    private static function operand(mixed $value, string $type): array
    {
        if ($type === 'boolean' && is_bool($value)) {
            return ['?', (int) $value];
        }
        if ($type === 'string' && is_string($value)) {
            return ['?', $value];
        }
        if ($type === 'float' && (is_float($value) || is_int($value)) && is_finite((float) $value)) {
            return ['(? + 0e0)', (string) $value];
        }
        if ($type === 'integer' && (is_int($value) || is_string($value))
            && preg_match('/\A[+-]?[0-9]{1,20}\z/', (string) $value)) {
            return ['CAST(? AS DECIMAL(20, 0))', (string) $value];
        }
        if ($type === 'decimal' && (is_int($value) || is_string($value) || (is_float($value) && is_finite($value)))) {
            try {
                $decimal = ScalarSqlExpression::decimal((string) $value);
                return [$decimal->sql, $decimal->parameters[0]];
            } catch (\InvalidArgumentException) {
                // Decimal strings also support values beyond GraphQL Int precision.
            }
        }
        throw new UserError('The filter value must match the field type.');
    }
}
