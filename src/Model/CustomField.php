<?php

namespace Light\Framework\Model;

use GraphQL\Error\UserError;
use Light\Db\Database;
use Light\Framework\Database\Sql;
use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\MagicField;
use TheCodingMachine\GraphQLite\Annotations\Type;

#[Type]
#[MagicField(name: "custom_field_id", outputType: "Int!")]
#[MagicField(name: "name", outputType: "String")]
#[MagicField(name: "label", outputType: "String")]
#[MagicField(name: "model", outputType: "String")]
#[MagicField(name: "type", outputType: "String")]
#[MagicField(name: "placeholder", outputType: "String")]
#[MagicField(name: "options", outputType: "[String]")]
#[MagicField(name: "validation", outputType: "String")]
#[MagicField(name: "order", outputType: "Int")]
#[MagicField(name: "help", outputType: "String")]
class CustomField extends \Light\Framework\Model
{
    #[Field(name: 'default_value')]
    public function getDefaultValue(): ?string
    {
        $value = $this->default_value;
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }
        return is_scalar($value) ? (string) $value : null;
    }

    public const INPUTS = ['text' => 'text', 'textarea' => 'textarea', 'select' => 'select', 'date' => 'date', 'time' => 'time'];
    private static ?\WeakMap $inputs = null;

    public static function models(): array
    {
        return array_column(Sql::rows(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
        ), 'TABLE_NAME');
    }

    public static function screenFields(string $model, bool $direct = false): array
    {
        $fields = [];
        foreach (self::physicalFields($model) as $definition) {
            $name = $definition->name;
            $fields[$direct ? $name : 'custom:' . $name] = [
                ...($direct ? [] : ['customField' => $name]),
                'label' => $definition->label ?? $name,
                'input' => self::INPUTS[$definition->type],
                ...array_filter([
                    'hint' => $definition->help,
                    'placeholder' => $definition->placeholder,
                    'validation' => $definition->validation,
                ], static fn ($value) => $value !== null),
                'default' => $definition->getDefaultValue(),
                'options' => array_map(static fn ($option) => ['label' => $option, 'value' => $option], $definition->options ?? []),
            ];
        }
        return $fields;
    }

    public static function values(string $model, \Light\Db\Model $record): array
    {
        $values = [];
        foreach (self::physicalFields($model) as $definition) {
            $name = $definition->name;
            $values[$name] = $record->{$name} ?? null;
        }
        return $values;
    }

    public static function bindValues(string $model, \Light\Db\Model $record, mixed $values): void
    {
        if ($values === null || $values === []) {
            return;
        }
        if (!is_array($values) || array_is_list($values)) {
            throw new UserError('Custom fields must be an object.');
        }
        $definitions = [];
        foreach (self::physicalFields($model) as $definition) {
            $definitions[$definition->name] = $definition;
        }
        foreach ($values as $name => $value) {
            $definition = $definitions[$name] ?? null;
            if ($definition === null || ($value !== null && (!is_string($value) || strlen($value) > 65535))) {
                throw new UserError('Invalid custom field or value.');
            }
            if ($value !== null && $definition->type === 'select' && !in_array($value, $definition->options ?? [], true)) {
                throw new UserError('Invalid option for custom field ' . $name . '.');
            }
        }
        $record->bind($values);
    }

    public static function rememberInput(object $input, string $model, string $modelClass, array $values): void
    {
        if ($values !== []) {
            self::$inputs ??= new \WeakMap();
            self::$inputs[$input] = [$model, $modelClass, $values];
        }
    }

    public static function bindInput(\Light\Db\Model $record, object $input): void
    {
        $registered = self::$inputs[$input] ?? null;
        if ($registered !== null) {
            [$model, $modelClass, $values] = $registered;
            if (!$record instanceof $modelClass) {
                throw new UserError('This custom field input belongs to a different model.');
            }
            self::bindValues($model, $record, $values);
        }
    }

    /** @return list<self> */
    public static function physicalFields(string $model): array
    {
        $definitions = self::Query(['model' => $model])->sort('order:asc,custom_field_id:asc')->toArray();
        if ($definitions === []) {
            return [];
        }
        $columns = array_flip(array_column(Sql::columns($model), 'name'));
        return array_values(array_filter($definitions, static fn (self $field): bool =>
            isset($columns[$field->name], self::INPUTS[$field->type])));
    }

    public static function physicalFieldNames(string $model): array
    {
        return array_map(static fn (self $field) => $field->name, self::physicalFields($model));
    }

    public function addColumn(?string $modelClass = null): void
    {
        $name = $this->name;
        $table = $this->model;
        if (!in_array($table, self::models(), true)) {
            throw new UserError('Choose an existing table.');
        }
        if (!is_string($name) || !preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name)
            || in_array($name, ['constructor', 'prototype'], true)
            || !isset(self::INPUTS[$this->type ?? ''])) {
            throw new UserError('Use a lowercase field name starting with a letter and a supported field type.');
        }

        $database = Database::getDefault();
        if ($modelClass !== null && $database->metadata($modelClass)->table !== $table) {
            throw new UserError('The registered model must map to the selected table.');
        }
        $modelClass ??= __NAMESPACE__ . '\\' . $table;
        if (class_exists($modelClass)) {
            for ($reflection = new \ReflectionClass($modelClass); $reflection; $reflection = $reflection->getParentClass()) {
                if ($reflection->hasProperty($name)) {
                    throw new UserError('This field name is reserved by the model.');
                }
            }
        }

        $lock = 'light:custom-fields:' . substr(hash('sha256', $database->connection()->query('SELECT DATABASE()')->fetchColumn() . ':' . $table), 0, 32);
        if ((int) (Sql::rows('SELECT GET_LOCK(?, 10) AS acquired', [$lock])[0]['acquired'] ?? 0) !== 1) {
            throw new UserError('Could not lock the table for a schema change.');
        }

        try {
            $columns = array_map('strtolower', array_column(Sql::columns($table), 'name'));
            if (in_array($name, $columns, true) || self::Get(['model' => $table, 'name' => $name])) {
                throw new UserError('A field with this name already exists.');
            }

            $column = Sql::identifier($name);
            $tableIdentifier = Sql::identifier($table);
            Sql::execute("ALTER TABLE {$tableIdentifier} ADD COLUMN {$column} TEXT NULL");
            $database->clearMetadata();
            try {
                $this->save();
            } catch (\Throwable $error) {
                if (!self::Get(['model' => $table, 'name' => $name])) {
                    Sql::execute("ALTER TABLE {$tableIdentifier} DROP COLUMN {$column}");
                    $database->clearMetadata();
                }
                throw $error;
            }
        } finally {
            Sql::rows('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    public function getFormKitSchema()
    {
        $schema = [];
        if ($this->type == "text") {
            $schema['$formkit'] = 'l-input';
        }

        if ($this->type == "textarea") {
            $schema['$formkit'] = 'l-input';
            $schema["inputType"] = "textarea";
        }

        if ($this->type == "select") {
            $schema['$formkit'] = 'l-select';
            $schema["options"] = $this->options;
        }

        if ($this->type == "date") {
            $schema['$formkit'] = 'l-date-picker';
        }

        if ($this->type == "time") {
            $schema['$formkit'] = 'l-time-picker';
        }

        if (($default = $this->getDefaultValue()) !== null) {
            $schema["value"] = $default;
        }


        $schema = [
            ...$schema,
            'name' => $this->name,
            'label' => $this->label,
            'help' => $this->help,
            'placeholder' => $this->placeholder,
            'validation' => $this->validation,
        ];

        return $schema;
    }
}
