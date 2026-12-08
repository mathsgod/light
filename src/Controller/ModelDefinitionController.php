<?php

declare(strict_types=1);

namespace Light\Framework\Controller;

use GraphQL\Error\UserError;
use Light\Db\Database;
use Light\Framework\App;
use Light\Framework\Database\Sql;
use Light\Framework\Database\ModelFieldForm;
use Light\Framework\Database\ModelVirtualFields;
use Light\Framework\GraphQL\DatabaseModelSchema;
use Light\Framework\Input\ModelDefinitionField;
use PDOException;
use TheCodingMachine\GraphQLite\Annotations\{Autowire, Logged, Mutation, Query, Right};

final class ModelDefinitionController
{
    #[Query]
    #[Logged]
    #[Right('model_definition.manage')]
    /** @return mixed */
    public function modelDefinitions(): array
    {
        try {
            $models = Sql::rows(
                'SELECT model_definition_id, name, table_name, primary_key_column, status, list_enabled, list_permission, read_enabled, read_permission, create_enabled, create_permission, update_enabled, update_permission, delete_enabled, delete_permission
                 FROM ModelDefinition ORDER BY name'
            );
            $fields = Sql::rows(
                'SELECT model_definition_id, field_name, readable, read_permission, writable, write_permission, form_config FROM ModelFieldDefinition'
            );
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                throw new UserError('Install the ModelDefinition tables before managing models.');
            }
            throw $error;
        }
        $byModel = [];
        foreach ($fields as $field) {
            $field['readable'] = (bool) $field['readable'];
            $field['writable'] = (bool) $field['writable'];
            $field['form_config'] = ModelFieldForm::decode($field['form_config']);
            $field['sortable'] = ($field['form_config']['sortable'] ?? false) === true;
            $field['filterable'] = ($field['form_config']['filterable'] ?? false) === true;
            $byModel[$field['model_definition_id']][] = $field;
        }
        foreach ($models as &$model) {
            $model['list_enabled'] = (bool) $model['list_enabled'];
            foreach (['read', 'create', 'update', 'delete'] as $operation) {
                $model[$operation . '_enabled'] = (bool) $model[$operation . '_enabled'];
            }
            $model['fields'] = $byModel[$model['model_definition_id']] ?? [];
        }
        return $models;
    }

    /** @return string[] */
    #[Query]
    #[Logged]
    #[Right('model_definition.manage')]
    public function modelDefinitionTables(): array
    {
        return array_column(Sql::rows(
            'SELECT t.TABLE_NAME FROM information_schema.TABLES t
             JOIN information_schema.KEY_COLUMN_USAGE k
               ON k.TABLE_SCHEMA = t.TABLE_SCHEMA AND BINARY k.TABLE_NAME = BINARY t.TABLE_NAME
             WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = ? AND k.CONSTRAINT_NAME = ?
             GROUP BY t.TABLE_NAME HAVING COUNT(*) = 1 ORDER BY t.TABLE_NAME',
            ['BASE TABLE', 'PRIMARY']
        ), 'TABLE_NAME');
    }

    #[Query]
    #[Logged]
    #[Right('model_definition.manage')]
    /** @return mixed */
    public function modelDefinitionColumns(string $table): array
    {
        if (!in_array($table, $this->modelDefinitionTables(), true)) {
            throw new UserError('Choose a table with a single primary key.');
        }
        return array_map(static fn (array $column): array => [
            'name' => $column['name'],
            'type' => $column['declaration'],
            'primary' => (bool) $column['primary'],
            'input_type' => \Light\Framework\Database\DatabaseModelRecords::inputType($column),
            'insertable' => \Light\Framework\Database\DatabaseModelRecords::inputType($column) !== null,
        ], array_values(array_filter(Sql::columns($table), static fn (array $column): bool =>
            preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', $column['name']) === 1 && !preg_match('/blob|binary/', $column['type'])
        )));
    }

    #[Mutation]
    #[Logged]
    #[Right('model_definition.manage')]
    public function deleteModelDefinition(int $id): bool
    {
        return Database::getDefault()->transaction(static function () use ($id): bool {
            $model = Sql::rows('SELECT model_definition_id FROM ModelDefinition WHERE model_definition_id = ? FOR UPDATE', [$id]);
            if ($model === []) {
                return false;
            }
            Sql::execute('DELETE FROM ModelFieldDefinition WHERE model_definition_id = ?', [$id]);
            Sql::execute('DELETE FROM ModelDefinition WHERE model_definition_id = ?', [$id]);
            return true;
        });
    }

    /** @param ModelDefinitionField[] $fields */
    #[Mutation]
    #[Logged]
    #[Right('model_definition.manage')]
    public function saveModelDefinition(
        string $name,
        string $table,
        string $status,
        bool $listEnabled,
        string $listPermission,
        array $fields,
        #[Autowire] App $app,
        ?int $id = null,
        ?bool $createEnabled = null,
        ?string $createPermission = null,
        ?bool $updateEnabled = null,
        ?string $updatePermission = null,
        ?bool $deleteEnabled = null,
        ?string $deletePermission = null,
        ?bool $readEnabled = null,
        ?string $readPermission = null,
    ): int {
        $name = trim($name);
        $operations = [
            'read' => [$readEnabled, trim($readPermission ?? '')],
            'create' => [$createEnabled, trim($createPermission ?? '')],
            'update' => [$updateEnabled, trim($updatePermission ?? '')],
            'delete' => [$deleteEnabled, trim($deletePermission ?? '')],
        ];
        foreach ($operations as $operation => [$enabled, $permission]) {
            if (strlen($permission) > 128 || ($enabled && $permission === '')) {
                throw new UserError("Supply a permission for enabled {$operation} operations.");
            }
        }
        $listPermission = trim($listPermission);
        if (!preg_match('/\A[A-Z][A-Za-z0-9]{0,63}\z/', $name)
            || !in_array($status, ['draft', 'published'], true)
            || strlen($listPermission) > 128 || ($listEnabled && $listPermission === '')) {
            throw new UserError('Use a PascalCase model name and supply a permission for an enabled list.');
        }
        $columns = $this->modelDefinitionColumns($table);
        $columnsByName = array_column($columns, null, 'name');
        $primary = array_values(array_filter($columns, static fn (array $column): bool => $column['primary']));
        if (count($primary) !== 1) {
            throw new UserError('The table must have a supported primary key.');
        }
        $configured = [];
        $hasReadable = false;
        $formConfigs = [];
        $physicalColumns = array_column(Sql::columns($table), null, 'name');
        $sourceColumns = [];
        foreach ($fields as $field) {
            if ($field->readable && isset($columnsByName[$field->field_name])
                && !preg_match('/blob|binary/', $physicalColumns[$field->field_name]['type'])) {
                $sourceColumns[] = $field->field_name;
            }
        }
        $reservedNames = array_map('strtolower', array_keys($physicalColumns));
        $configuredNames = [];
        foreach ($fields as $field) {
            $fieldName = $field->field_name;
            if (($field->sortable || $field->filterable) && !$field->readable) {
                throw new UserError('Only readable fields can be sortable or filterable.');
            }
            if (isset($configuredNames[strtolower($fieldName)]) || strlen($field->read_permission ?? '') > 128) {
                throw new UserError('Choose each supported field at most once and use a valid permission.');
            }
            $configuredNames[strtolower($fieldName)] = true;
            try {
                $config = ModelFieldForm::decode($field->form_config);
            } catch (\JsonException | \TypeError) {
                throw new UserError('Enter valid field settings.');
            }
            if (($config['input'] ?? null) === 'virtual') {
                if ($field->writable || !preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,63}\z/', $fieldName)
                    || in_array(strtolower($fieldName), $reservedNames, true)) {
                    throw new UserError('Use a unique field name for a read-only Virtual Field.');
                }
                ModelVirtualFields::compile($config, $sourceColumns);
                $formConfigs[$fieldName] = json_encode(array_intersect_key($config, array_flip(['input', 'expression', 'output_type'])), JSON_THROW_ON_ERROR);
                $field->writable = false;
                $configured[$fieldName] = $field;
                $hasReadable = $hasReadable || $field->readable;
                continue;
            }
            if (!isset($columnsByName[$fieldName])) {
                throw new UserError('Choose each supported field at most once and use a valid permission.');
            }
            if (($field->writable && !$columnsByName[$fieldName]['insertable']) || strlen($field->write_permission ?? '') > 128) {
                throw new UserError('Choose a supported writable field and permission.');
            }
            if ($field->form_config !== null) {
                $formConfigs[$fieldName] = json_encode(ModelFieldForm::normalize($field->form_config, $physicalColumns[$fieldName]), JSON_THROW_ON_ERROR);
            }
            $configured[$fieldName] = $field;
            $hasReadable = $hasReadable || $field->readable;
        }
        if ($status === 'published' && $listEnabled) {
            if (!$hasReadable) {
                throw new UserError('Select at least one readable field before publishing the list.');
            }
            if (!DatabaseModelSchema::canRegister($app->getSchemaFactory()->createSchema(), $name)) {
                throw new UserError('This model name conflicts with an existing GraphQL query or type.');
            }
        }

        $database = Database::getDefault();
        try {
            return $database->transaction(static function () use (
                $database, $name, $table, $status, $listEnabled, $listPermission, $configured, $id, $primary, $operations, $formConfigs
            ): int {
                $values = [$status, (int) $listEnabled, $listPermission === '' ? null : $listPermission];
                if ($id === null) {
                    Sql::execute('INSERT INTO ModelDefinition (name, table_name, primary_key_column, status, list_enabled, list_permission)
                                  VALUES (?, ?, ?, ?, ?, ?)', [$name, $table, $primary[0]['name'], ...$values]);
                    $id = (int) $database->connection()->lastInsertId();
                } else {
                    $current = Sql::rows('SELECT name, table_name FROM ModelDefinition WHERE model_definition_id = ? FOR UPDATE', [$id])[0] ?? null;
                    if ($current === null || $current['name'] !== $name || $current['table_name'] !== $table) {
                        throw new UserError('The model name and table are fixed after registration.');
                    }
                    Sql::execute('UPDATE ModelDefinition SET status = ?, list_enabled = ?, list_permission = ?, primary_key_column = ?
                                  WHERE model_definition_id = ?', [...$values, $primary[0]['name'], $id]);
                }
                foreach ($operations as $operation => [$enabled, $permission]) {
                    if ($enabled !== null) {
                        Sql::execute("UPDATE ModelDefinition SET {$operation}_enabled = ?, {$operation}_permission = ? WHERE model_definition_id = ?",
                            [(int) $enabled, $permission === '' ? null : $permission, $id]);
                    }
                }
                foreach ($configured as $field) {
                    $permission = trim($field->read_permission ?? '');
                    $permission = $permission === '' ? null : $permission;
                    Sql::execute('INSERT INTO ModelFieldDefinition (model_definition_id, field_name, readable, read_permission)
                                  VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE readable = ?, read_permission = ?',
                        [$id, $field->field_name, (int) $field->readable, $permission, (int) $field->readable, $permission]);
                    if (isset($formConfigs[$field->field_name]) || $field->sortable !== null || $field->filterable !== null) {
                        $existing = Sql::rows(
                            'SELECT form_config FROM ModelFieldDefinition WHERE model_definition_id = ? AND field_name = ?',
                            [$id, $field->field_name],
                        )[0]['form_config'] ?? null;
                        $previous = ModelFieldForm::decode($existing);
                        $config = isset($formConfigs[$field->field_name])
                            ? ModelFieldForm::decode($formConfigs[$field->field_name]) : $previous;
                        foreach (['sortable', 'filterable'] as $setting) {
                            if ($field->$setting ?? ($previous[$setting] ?? false)) {
                                $config[$setting] = true;
                            } else {
                                unset($config[$setting]);
                            }
                        }
                        Sql::execute('UPDATE ModelFieldDefinition SET form_config = ? WHERE model_definition_id = ? AND field_name = ?',
                            [$config === [] ? null : json_encode($config, JSON_THROW_ON_ERROR), $id, $field->field_name]);
                    }
                    if ($field->writable !== null) {
                        $writePermission = trim($field->write_permission ?? '');
                        Sql::execute('UPDATE ModelFieldDefinition SET writable = ?, write_permission = ?
                                      WHERE model_definition_id = ? AND field_name = ?',
                            [(int) $field->writable, $writePermission === '' ? null : $writePermission, $id, $field->field_name]);
                    }
                }
                return $id;
            });
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) === 1062) {
                throw new UserError('A model with this name already exists.');
            }
            throw $error;
        }
    }
}
