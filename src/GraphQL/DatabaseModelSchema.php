<?php

declare(strict_types=1);

namespace Light\Framework\GraphQL;

use GraphQL\Error\UserError;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use Light\Framework\Auth\Service;
use Light\Framework\Database\Sql;
use Light\Framework\Database\ModelFieldForm;
use Light\Framework\Database\DatabaseModelRecords;
use PDOException;
use TheCodingMachine\GraphQLite\Mappers\TypeNotFoundException;

/** Publishes read-only collection queries from database model definitions. */
final class DatabaseModelSchema
{
    /** @param callable(): Service $authentication */
    public static function extend(Schema $schema, callable $authentication): Schema
    {
        $definitions = self::definitions();
        if ($definitions === []) {
            return $schema;
        }

        $root = $schema->getQueryType();
        $fields = $root->getFields();
        $types = [];
        $auth = null;
        $service = static function () use (&$auth, $authentication): Service {
            return $auth ??= $authentication();
        };
        foreach ($definitions as $definition) {
            $name = $definition['name'];
            $query = self::queryName($name);
            $pageName = $name . 'Page';
            $metaName = $name . 'PageMeta';
            if (!self::validName($name) || isset($fields[$query])
                || self::hasType($schema, $types, $name)
                || self::hasType($schema, $types, $pageName)
                || self::hasType($schema, $types, $metaName)) {
                continue;
            }
            $columns = self::readableColumns($definition);
            if ($columns === []) {
                continue;
            }

            [$record, $page, $meta] = self::types($definition, $columns, $service);
            $types += [$name => $record, $pageName => $page, $metaName => $meta];
            $fields[$query] = [
                'type' => $page,
                'resolve' => static function () use ($service, $definition): array {
                    if (!$service()->isAllowed($definition['list_permission'])) {
                        throw new UserError('Access denied.');
                    }
                    return [];
                },
            ];
        }

        if ($types === []) {
            return $schema;
        }
        $query = new ObjectType(['name' => $root->name, 'fields' => $fields]);
        $config = clone $schema->getConfig();
        $loader = $config->getTypeLoader();
        $config->setQuery($query);
        $config->setTypeLoader(static fn (string $name) => $name === $query->name
            ? $query
            : ($types[$name] ?? ($loader !== null ? $loader($name) : null)));
        return new Schema($config);
    }

    public static function canRegister(Schema $schema, string $name): bool
    {
        return self::validName($name)
            && !$schema->getQueryType()?->hasField(self::queryName($name))
            && !self::hasType($schema, [], $name)
            && !self::hasType($schema, [], $name . 'Page')
            && !self::hasType($schema, [], $name . 'PageMeta');
    }

    /** @param callable(string): bool $isAllowed */
    public static function screenRoute(string $path, callable $schema, callable $isAllowed): ?array
    {
        if (!preg_match('/\A\/([A-Z][A-Za-z0-9]*)\/?\z/', $path, $match)) {
            return null;
        }
        $name = $match[1];
        $definition = self::definitions()[$name] ?? null;
        if ($definition === null || !$isAllowed($definition['list_permission'])
            || !self::canRegister($schema(), $name)) {
            return null;
        }
        $fields = [];
        foreach (self::readableColumns($definition) as $field => $_) {
            if (self::canRead($definition, $field, $isAllowed)) {
                $fields[$field] = ['label' => $definition['labels'][$field] ?: ($field === 'id' ? 'ID' : ucfirst(str_replace('_', ' ', $field)))];
                $options = ModelFieldForm::decode($definition['formConfigs'][$field])['options'] ?? [];
                if ($options !== []) {
                    $fields[$field]['valueOptions'] = $options;
                }
            }
        }
        if ($fields === []) {
            return null;
        }
        $key = $definition['primary_key_column'];
        $idField = isset($fields[$key]) ? $key : '__light_row_key';
        $permissions = \Closure::fromCallable($isAllowed);
        $actions = [];
        if (isset($fields[$key])) {
            if (DatabaseModelRecords::canView($name, $permissions)) {
                $actions[] = 'view';
            }
            if (DatabaseModelRecords::form($name, $permissions, updating: true, loadOptions: false) !== null) {
                $actions[] = 'edit';
            }
            if (DatabaseModelRecords::canDelete($name, $permissions)) {
                $actions[] = 'delete';
            }
        }
        return [
            'title' => preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $name),
            'dataSource' => ['kind' => 'collection', 'path' => [self::queryName($name)], 'databaseModel' => $name],
            'createPath' => DatabaseModelRecords::form($name, $permissions, loadOptions: false) !== null ? '/' . $name . '/add' : null,
            'screen' => [
                'schemaVersion' => 1,
                'idField' => $idField,
                'fields' => $fields,
                'blocks' => [[
                    'type' => 'table',
                    'columns' => array_keys($fields),
                    'idField' => $idField,
                    'rowsPerPageOptions' => [5, 10, 20, 50, 100],
                    'actions' => $actions,
                ]],
            ],
        ];
    }

    private static function queryName(string $name): string
    {
        return lcfirst($name) . 's';
    }

    private static function canRead(array $definition, string $field, callable $isAllowed): bool
    {
        $permission = $definition['fields'][$field];
        return $permission === null || ($permission !== '' && $isAllowed($permission));
    }

    private static function definitions(): array
    {
        try {
            $rows = Sql::rows(
                "SELECT m.name, m.table_name, m.primary_key_column, m.list_permission, f.field_name, f.read_permission, f.label, f.form_config
                 FROM ModelDefinition m
                 JOIN ModelFieldDefinition f ON f.model_definition_id = m.model_definition_id
                 JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = DATABASE()
                    AND BINARY t.TABLE_NAME = BINARY m.table_name AND t.TABLE_TYPE = 'BASE TABLE'
                 WHERE m.status = 'published' AND m.list_enabled = 1 AND f.readable = 1
                    AND TRIM(m.list_permission) <> ''
                 ORDER BY m.model_definition_id, f.model_field_definition_id"
            );
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                return [];
            }
            throw $error;
        }

        $definitions = [];
        foreach ($rows as $row) {
            $name = $row['name'];
            $definitions[$name] ??= $row + ['fields' => []];
            $definitions[$name]['fields'][$row['field_name']] = $row['read_permission'];
            $definitions[$name]['labels'][$row['field_name']] = $row['label'];
            $definitions[$name]['formConfigs'][$row['field_name']] = $row['form_config'];
        }
        return $definitions;
    }

    private static function validName(string $name): bool
    {
        return preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', $name) === 1;
    }

    private static function hasType(Schema $schema, array $types, string $name): bool
    {
        try {
            return isset($types[$name]) || $schema->hasType($name);
        } catch (TypeNotFoundException) {
            return false;
        }
    }

    private static function readableColumns(array $definition): array
    {
        $columns = array_column(Sql::columns($definition['table_name']), null, 'name');
        $keys = array_keys(array_filter($columns, static fn (array $column): bool => (bool) $column['primary']));
        if ($keys !== [$definition['primary_key_column']]) {
            return [];
        }
        return array_filter(
            array_intersect_key($columns, $definition['fields']),
            static fn (array $column, string $name): bool =>
                self::validName($name) && !preg_match('/blob|binary/', $column['type']),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /** @param callable(): Service $service */
    private static function types(array $definition, array $columns, callable $service): array
    {
        $name = $definition['name'];
        $key = $definition['primary_key_column'];
        $table = Sql::identifier($definition['table_name']);
        $canRead = static fn (string $field): bool => self::canRead($definition, $field, $service()->isAllowed(...));
        $fields = [];
        foreach ($columns as $field => $column) {
            $type = self::fieldType($column, $field === $key);
            $fields[$field] = [
                'type' => $type,
                'resolve' => static function (array $row) use ($field, $canRead): mixed {
                    if (!$canRead($field)) {
                        throw new UserError('Access denied.');
                    }
                    return $row[$field] ?? null;
                },
            ];
        }
        $record = new ObjectType(['name' => $name, 'fields' => $fields]);
        $meta = new ObjectType([
            'name' => $name . 'PageMeta',
            'fields' => ['total' => Type::nonNull(Type::int())],
        ]);
        $page = new ObjectType([
            'name' => $name . 'Page',
            'fields' => [
                'data' => [
                    'type' => Type::nonNull(Type::listOf(Type::nonNull($record))),
                    'args' => ['limit' => Type::int(), 'offset' => Type::int()],
                    'resolve' => static function (array $_, array $args) use ($columns, $canRead, $table, $key): array {
                        $limit = $args['limit'] ?? 50;
                        $offset = $args['offset'] ?? 0;
                        if ($limit < 0 || $limit > 100 || $offset < 0) {
                            throw new UserError('Limit must be between 0 and 100 and offset cannot be negative.');
                        }
                        $names = array_values(array_filter(array_keys($columns), $canRead));
                        $select = $names === [] ? '1' : implode(', ', array_map(Sql::identifier(...), $names));
                        $order = Sql::identifier($key);
                        return Sql::rows("SELECT $select FROM $table ORDER BY $order LIMIT $limit OFFSET $offset");
                    },
                ],
                'meta' => [
                    'type' => Type::nonNull($meta),
                    'resolve' => static fn (): array => ['total' => (int) Sql::rows("SELECT COUNT(*) AS total FROM $table")[0]['total']],
                ],
            ],
        ]);
        return [$record, $page, $meta];
    }

    private static function fieldType(array $column, bool $key): ScalarType
    {
        if ($key) {
            return Type::id();
        }
        return match ($column['type']) {
            'tinyint' => $column['declaration'] === 'tinyint(1)' ? Type::boolean() : Type::int(),
            'smallint', 'mediumint' => Type::int(),
            'int' => $column['unsigned'] ? Type::string() : Type::int(),
            'float', 'double' => Type::float(),
            default => Type::string(),
        };
    }
}
