<?php

declare(strict_types=1);

namespace Light\Framework\Database;

use Closure;
use GraphQL\Error\UserError;

final class ModelRelation
{
    public static function normalize(mixed $relation, string $storage): array
    {
        $model = $relation['model'] ?? null;
        $label = $relation['label'] ?? null;
        if (!is_string($model) || !preg_match('/\A[A-Z][A-Za-z0-9]*\z/', $model)
            || !is_string($label) || !preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', $label)
            || self::target($model, $label, $storage) === null) {
            throw new UserError('Choose a published model with a readable, compatible primary key and label field.');
        }
        return ['model' => $model, 'label' => $label];
    }

    public static function options(array $relation, string $storage, Closure $isAllowed, bool $load): ?array
    {
        $target = self::target($relation['model'], $relation['label'], $storage, $isAllowed);
        if ($target === null) {
            return null;
        }
        if (!$load) {
            return [];
        }
        $table = Sql::identifier($target['table_name']);
        $key = Sql::identifier($target['primary_key_column']);
        $label = Sql::identifier($relation['label']);
        return array_map(
            static fn (array $row): array => [
                'value' => (string) $row['value'],
                'label' => $row['label'] === null || $row['label'] === '' ? (string) $row['value'] : (string) $row['label'],
            ],
            Sql::rows("SELECT $key AS value, $label AS label FROM $table ORDER BY $label, $key"),
        );
    }

    private static function target(string $model, string $label, string $storage, ?Closure $isAllowed = null): ?array
    {
        $target = Sql::rows(
            "SELECT m.model_definition_id, m.table_name, m.primary_key_column, m.list_permission
             FROM ModelDefinition m JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = DATABASE()
                AND BINARY t.TABLE_NAME = BINARY m.table_name AND t.TABLE_TYPE = 'BASE TABLE'
             WHERE BINARY m.name = ? AND m.status = 'published' AND m.list_enabled = 1",
            [$model],
        )[0] ?? null;
        if ($target === null || !($permission = trim($target['list_permission'] ?? ''))
            || ($isAllowed !== null && !$isAllowed($permission))) {
            return null;
        }

        $columns = array_column(Sql::columns($target['table_name']), null, 'name');
        $key = $target['primary_key_column'];
        if (array_keys(array_filter($columns, static fn (array $column): bool => (bool) $column['primary'])) !== [$key]
            || !isset($columns[$label]) || preg_match('/blob|binary|geometry|json/', $columns[$label]['type'])) {
            return null;
        }
        $type = $columns[$key]['type'];
        $compatible = match ($storage) {
            'integer' => in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true),
            'text' => in_array($type, ['char', 'varchar'], true),
            default => false,
        };
        if (!$compatible) {
            return null;
        }
        $fields = array_column(Sql::rows(
            'SELECT field_name, read_permission FROM ModelFieldDefinition WHERE model_definition_id = ? AND readable = 1',
            [$target['model_definition_id']],
        ), 'read_permission', 'field_name');
        foreach ([$key, $label] as $name) {
            if (!array_key_exists($name, $fields) || ($fields[$name] !== null
                && (trim($fields[$name]) === '' || ($isAllowed !== null && !$isAllowed(trim($fields[$name])))))) {
                return null;
            }
        }
        return $target;
    }
}
