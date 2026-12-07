<?php

declare(strict_types=1);

namespace Light\Framework\Database;

use Closure;
use GraphQL\Error\UserError;
use PDOException;

final class DatabaseModelRecords
{
    private static function definition(string $model, string $operation, Closure $isAllowed): ?array
    {
        if (!preg_match('/\A[A-Z][A-Za-z0-9]*\z/', $model)) {
            return null;
        }
        $prefix = match ($operation) {'create' => 'create', 'read' => 'read', 'update' => 'update', 'delete' => 'delete'};
        try {
            $definition = Sql::rows(
                "SELECT m.model_definition_id, m.table_name, m.primary_key_column, m.list_enabled, m.list_permission,
                        m.{$prefix}_permission AS permission FROM ModelDefinition m
                 JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = DATABASE()
                    AND BINARY t.TABLE_NAME = BINARY m.table_name AND t.TABLE_TYPE = 'BASE TABLE'
                 WHERE BINARY m.name = ? AND m.status = 'published' AND m.{$prefix}_enabled = 1",
                [$model]
            )[0] ?? null;
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                return null;
            }
            throw $error;
        }
        $permission = trim($definition['permission'] ?? '');
        if ($permission === '' || !$isAllowed($permission)) {
            return null;
        }
        $columns = array_column(Sql::columns($definition['table_name']), null, 'name');
        $keys = array_keys(array_filter($columns, static fn (array $column): bool => (bool) $column['primary']));
        if ($keys !== [$definition['primary_key_column']]) {
            return null;
        }
        return $definition + ['columns' => $columns];
    }

    public static function canView(string $model, Closure $isAllowed): bool
    {
        return self::viewDefinition($model, $isAllowed) !== null;
    }

    public static function view(string $model, string $id, Closure $isAllowed): ?array
    {
        $definition = self::viewDefinition($model, $isAllowed);
        if ($definition === null) {
            return null;
        }
        $select = implode(', ', array_map(Sql::identifier(...), array_keys($definition['fields'])));
        [$table, $where] = self::target($definition, $id);
        $row = Sql::rows("SELECT $select FROM $table WHERE $where", [$id])[0] ?? null;
        return $row === null ? null : ['fields' => $definition['fields'], 'record' => $row];
    }

    private static function viewDefinition(string $model, Closure $isAllowed): ?array
    {
        $definition = self::definition($model, 'read', $isAllowed);
        if ($definition === null) {
            return null;
        }
        $settings = Sql::rows(
            'SELECT field_name, label, read_permission, form_config FROM ModelFieldDefinition
             WHERE model_definition_id = ? AND readable = 1 ORDER BY model_field_definition_id',
            [$definition['model_definition_id']]
        );
        $fields = [];
        foreach ($settings as $setting) {
            $name = $setting['field_name'];
            $column = $definition['columns'][$name] ?? null;
            if ($column === null || !preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', $name)
                || preg_match('/blob|binary/', $column['type']) || !self::fieldAllowed($setting['read_permission'], $isAllowed)) {
                continue;
            }
            $fields[$name] = ['label' => $setting['label'] ?: ($name === 'id' ? 'ID' : ucfirst(str_replace('_', ' ', $name)))];
            $options = ModelFieldForm::decode($setting['form_config'])['options'] ?? [];
            if ($options !== []) {
                $fields[$name]['valueOptions'] = $options;
            }
        }
        return $fields === [] ? null : $definition + ['fields' => $fields];
    }

    public static function canDelete(string $model, Closure $isAllowed): bool
    {
        return self::definition($model, 'delete', $isAllowed) !== null;
    }

    public static function form(string $model, Closure $isAllowed, bool $updating = false, bool $loadOptions = true): ?array
    {
        $definition = self::definition($model, $updating ? 'update' : 'create', $isAllowed);
        if ($definition === null) {
            return null;
        }
        $settings = array_column(Sql::rows(
            'SELECT field_name, write_permission, readable, read_permission, form_config FROM ModelFieldDefinition WHERE model_definition_id = ? AND writable = 1',
            [$definition['model_definition_id']]
        ), null, 'field_name');
        $fields = [];
        $canPrefill = $updating && $definition['list_enabled'] && trim($definition['list_permission'] ?? '') !== ''
            && $isAllowed($definition['list_permission']);
        foreach ($definition['columns'] as $column) {
            $name = $column['name'];
            $required = !self::generated($column) && !$column['nullable'] && $column['default'] === null;
            $type = self::inputType($column);
            $setting = $settings[$name] ?? null;
            $config = ModelFieldForm::decode($setting['form_config'] ?? null);
            $required = $required || ($config['required'] ?? false);
            if ($updating && $name === $definition['primary_key_column']) {
                continue;
            }
            $writable = $type !== null && $setting !== null && self::fieldAllowed($setting['write_permission'], $isAllowed);
            $input = $config['input'] ?? 'auto';
            $options = $config['options'] ?? [];
            if ($writable && $input === 'relation') {
                $options = ModelRelation::options($config['relation'], $type, $isAllowed, $loadOptions);
                $writable = $options !== null;
            }
            if ($writable) {
                $fields[$name] = [
                    'name' => $name, 'label' => ucfirst(str_replace('_', ' ', $name)),
                    'type' => $type, 'required' => $required, 'nullable' => (bool) $column['nullable'],
                    'input' => $input === 'relation' ? 'select' : $input, 'options' => $options,
                    'restrictOptions' => in_array($input, ['select', 'relation'], true),
                    'length' => in_array($type, ['text', 'textarea'], true) ? (int) $column['length'] : 0,
                    'prefill' => $canPrefill && $setting['readable'] && self::fieldAllowed($setting['read_permission'], $isAllowed),
                ];
            } elseif (!$updating && $required) {
                return null;
            }
        }
        return $fields === [] ? null : $definition + ['fields' => $fields];
    }

    private static function fieldAllowed(?string $permission, Closure $isAllowed): bool
    {
        return $permission === null || (trim($permission) !== '' && $isAllowed(trim($permission)));
    }

    private static function generated(array $column): bool
    {
        return (bool) $column['auto_increment'] || preg_match('/(?:virtual|stored) generated/i', $column['extra']) === 1;
    }

    public static function inputType(array $column): ?string
    {
        if (self::generated($column) || !preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', $column['name'])) {
            return null;
        }
        return match ($column['type']) {
            'char', 'varchar' => 'text',
            'tinytext', 'text', 'mediumtext', 'longtext' => 'textarea',
            'tinyint' => $column['declaration'] === 'tinyint(1)' ? 'boolean' : 'integer',
            'smallint', 'mediumint', 'int', 'bigint' => 'integer',
            'decimal', 'float', 'double' => 'decimal',
            default => null,
        };
    }

    public static function insert(string $model, mixed $data, Closure $isAllowed): void
    {
        $form = self::form($model, $isAllowed) ?? throw new UserError('Creation is unavailable for this model.');
        $data = self::validate($form, $data, partial: false);
        try {
            Sql::insert($form['table_name'], $data);
        } catch (PDOException $error) {
            self::handleWriteError($error);
        }
    }
    public static function editForm(string $model, string $id, Closure $isAllowed): ?array
    {
        $form = self::form($model, $isAllowed, updating: true);
        if ($form === null) {
            return null;
        }
        $names = array_keys(array_filter($form['fields'], static fn (array $field): bool => $field['prefill']));
        $select = $names === [] ? '1' : implode(', ', array_map(Sql::identifier(...), $names));
        [$table, $where] = self::target($form, $id);
        $row = Sql::rows("SELECT $select FROM $table WHERE $where", [$id])[0] ?? null;
        return $row === null ? null : [
            'fields' => array_values($form['fields']),
            'values' => array_intersect_key($row, $form['fields']),
        ];
    }

    public static function update(string $model, string $id, mixed $data, Closure $isAllowed): bool
    {
        $form = self::form($model, $isAllowed, updating: true) ?? throw new UserError('Update is unavailable for this model.');
        $data = self::validate($form, $data, partial: true);
        [$table, $where] = self::target($form, $id);
        try {
            if ($data !== []) {
                $set = implode(', ', array_map(static fn (string $field): string => Sql::identifier($field) . ' = ?', array_keys($data)));
                if (Sql::execute("UPDATE $table SET $set WHERE $where", [...array_values($data), $id]) > 0) {
                    return true;
                }
            }
            return Sql::rows("SELECT 1 FROM $table WHERE $where", [$id]) !== [];
        } catch (PDOException $error) {
            self::handleWriteError($error);
        }
    }

    public static function delete(string $model, string $id, Closure $isAllowed): bool
    {
        $definition = self::definition($model, 'delete', $isAllowed) ?? throw new UserError('Deletion is unavailable for this model.');
        [$table, $where] = self::target($definition, $id);
        try {
            return Sql::execute("DELETE FROM $table WHERE $where", [$id]) > 0;
        } catch (PDOException $error) {
            self::handleWriteError($error);
        }
    }

    private static function target(array $definition, string $id): array
    {
        $column = $definition['columns'][$definition['primary_key_column']];
        $key = Sql::identifier($column['name']);
        if (in_array($column['type'], ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true)) {
            if (!preg_match('/\A-?(?:0|[1-9][0-9]{0,19})\z/', $id)) {
                throw new UserError('Invalid record ID.');
            }
            return [Sql::identifier($definition['table_name']), "{$key} = CAST(? AS DECIMAL(20, 0))"];
        }
        if (!in_array($column['type'], ['char', 'varchar'], true) || $id === '') {
            throw new UserError('Unsupported record ID.');
        }
        return [Sql::identifier($definition['table_name']), "{$key} = ?"];
    }

    private static function handleWriteError(PDOException $error): never
    {
        if (in_array(substr((string) $error->getCode(), 0, 2), ['22', '23'], true)) {
            throw new UserError('The record conflicts with the table’s data constraints.');
        }
        throw $error;
    }

    private static function validate(array $form, mixed $data, bool $partial): array
    {
        if (!is_array($data) || array_diff_key($data, $form['fields'])) {
            throw new UserError('Submit writable fields only.');
        }
        foreach ($form['fields'] as $name => $field) {
            if (!array_key_exists($name, $data)) {
                if (!$partial && $field['required']) {
                    throw new UserError("Enter a value for {$field['label']}.");
                }
                continue;
            }
            $value = $data[$name];
            $valid = $value === null ? $field['nullable'] && !$field['required'] : match ($field['type']) {
                'boolean' => is_bool($value),
                'integer' => (is_int($value) || is_string($value)) && preg_match('/\A[+-]?[0-9]+\z/', (string) $value),
                'decimal' => (is_int($value) || is_float($value) || is_string($value))
                    && preg_match('/\A[+-]?[0-9]+(?:\.[0-9]+)?\z/', (string) $value),
                default => is_string($value) && (!$field['length'] || mb_strlen($value) <= $field['length'])
                    && (!$field['required'] || trim($value) !== ''),
            };
            if ($valid && $value !== null && $field['restrictOptions']) {
                $valid = in_array((string) $value, array_column($field['options'], 'value'), true);
            }
            if (!$valid) {
                throw new UserError("Enter a valid value for {$field['label']}.");
            }
            if (is_bool($value)) {
                $data[$name] = (int) $value;
            }
        }
        return $data;
    }

}
