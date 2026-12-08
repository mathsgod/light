<?php

declare(strict_types=1);

namespace Light\Framework\Database;

use GraphQL\Error\UserError;
use Light\Entity\Sql\RawSqlValueExpression;

final class ModelVirtualFields
{
    public const TYPES = ['string', 'decimal', 'integer', 'float', 'boolean'];

    public static function compile(array $config, array $sourceColumns): RawSqlValueExpression
    {
        $expression = $config['expression'] ?? null;
        $type = $config['output_type'] ?? null;
        if (!is_string($expression) || !in_array($type, self::TYPES, true)) {
            throw new UserError('Enter a SQL expression and choose its output type.');
        }
        $parser = class_exists(\Light\Db\ScalarSqlExpression::class)
            ? \Light\Db\ScalarSqlExpression::class : ScalarSqlExpression::class;
        try {
            $compiled = $parser::compile($expression, $sourceColumns);
        } catch (\InvalidArgumentException $error) {
            throw new UserError($error->getMessage());
        }
        return $type === 'boolean'
            ? new RawSqlValueExpression('(' . $compiled->sql . ') <> 0', $compiled->parameters)
            : $compiled;
    }

    public static function columns(array $physical, array $configs, callable $canRead): array
    {
        $columns = [];
        $reserved = array_fill_keys(array_map('strtolower', array_keys($physical)), true);
        $sources = array_keys(array_filter($physical, static fn (array $column, string $name): bool =>
            array_key_exists($name, $configs) && $canRead($name) && !preg_match('/blob|binary/', $column['type']),
            ARRAY_FILTER_USE_BOTH,
        ));
        foreach ($configs as $name => $config) {
            $config = ModelFieldForm::decode($config);
            if (($config['input'] ?? null) !== 'virtual' || !$canRead($name)
                || !preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', $name)
                || isset($reserved[strtolower($name)])) {
                continue;
            }
            try {
                $columns[$name] = ['virtualType' => $config['output_type'] ?? null, 'expression' => self::compile($config, $sources)];
            } catch (UserError) {
                // A source column may have been removed or its read permission revoked.
            }
        }
        return $columns;
    }

    public static function projection(array $names, array $virtual): array
    {
        $select = [];
        $parameters = [];
        foreach ($names as $name) {
            $identifier = Sql::identifier($name);
            $expression = $virtual[$name]['expression'] ?? null;
            if ($expression === null) {
                $select[] = $identifier;
                continue;
            }
            $select[] = "($expression->sql) AS $identifier";
            array_push($parameters, ...$expression->parameters);
        }
        return [$select === [] ? '1' : implode(', ', $select), $parameters];
    }
}
