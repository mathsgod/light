<?php

declare(strict_types=1);

namespace Light\Framework\GraphQL;

use GraphQL\Error\UserError;
use Light\Db\Database;
use Light\Db\Query;
use Light\Db\ScalarSqlExpression;
use Light\Entity\Sql\RawSqlValueExpression;
use Light\Framework\Database\Sql;
use Light\Framework\Model;
use Light\Framework\Model\CustomField;

final class CustomFieldRegistry
{
    private array $models = [];
    private array $outputs = [];
    private array $inputs = [];
    private array $tables = [];
    private array $expressionColumns = [];
    private array $compiled = [];
    private array $available = [];
    private array $definitions = [];
    private array $columns = [];

    /** Approve only raw column values visible to every caller of this model's queries. */
    public function allowExpressionColumns(string $model, string ...$columns): void
    {
        if (!method_exists(Query::class, 'withVirtualField') || !class_exists(ScalarSqlExpression::class)) {
            throw new \LogicException('Virtual CustomFields require light-db 2.4 or the corresponding development checkout.');
        }
        if (!isset($this->models[$model])) {
            throw new \InvalidArgumentException('Register the custom field model first.');
        }
        $this->tables[$this->models[$model]['class']] = $model;
        $this->expressionColumns[$model] = array_values(array_unique($columns));
        $this->clear();
    }

    public function clear(): void
    {
        $this->compiled = [];
        $this->available = [];
        $this->definitions = [];
        $this->columns = [];
    }

    /** @return list<CustomField> */
    public function definitions(string $model): array
    {
        return $this->definitions[$model] ??= CustomField::definitions($model);
    }

    /** @return list<string> */
    public function columns(string $model): array
    {
        return $this->columns[$model] ??= array_column(Sql::columns($model), 'name');
    }

    public function availableColumns(string $model): array
    {
        $approved = $this->expressionColumns[$model] ?? [];
        if ($approved === []) {
            return [];
        }
        if (!isset($this->available[$model])) {
            $metadata = Database::getDefault()->metadata($this->models[$model]['class']);
            $this->available[$model] = $metadata->table === $model
                ? array_values(array_intersect($approved, $metadata->properties, $this->columns($model)))
                : [];
        }
        return $this->available[$model];
    }

    public function compile(CustomField $definition): RawSqlValueExpression
    {
        if (!isset($this->expressionColumns[$definition->model])
            || !is_string($definition->expression)
            || !in_array($definition->output_type, CustomField::OUTPUT_TYPES, true)) {
            throw new UserError('Choose an enabled model, output type and SQL expression.');
        }
        try {
            $expression = ScalarSqlExpression::compile($definition->expression, $this->availableColumns($definition->model));
            return $definition->output_type === 'boolean'
                ? new RawSqlValueExpression('(' . $expression->sql . ') <> 0', $expression->parameters)
                : $expression;
        } catch (\InvalidArgumentException $error) {
            throw new UserError($error->getMessage());
        }
    }

    /** @return array<string, array{CustomField, RawSqlValueExpression}> */
    public function virtualFields(string $model): array
    {
        if (!isset($this->expressionColumns[$model])) {
            return [];
        }
        if (isset($this->compiled[$model])) {
            return $this->compiled[$model];
        }
        $definitions = CustomField::virtualFields($model);
        if ($definitions === []) {
            return $this->compiled[$model] = [];
        }
        $metadata = Database::getDefault()->metadata($this->models[$model]['class']);
        $reserved = array_map('strtolower', [...$metadata->properties, ...$this->columns($model)]);
        $fields = [];
        foreach ($definitions as $definition) {
            if (!CustomField::validName($definition->name)
                || in_array($definition->name, $reserved, true)) {
                continue;
            }
            try {
                $fields[$definition->name] = [$definition, $this->compile($definition)];
            } catch (UserError) {
                // An old definition can lose an approved source column during a migration.
            }
        }
        return $this->compiled[$model] = $fields;
    }

    /**
     * @template T of Model
     * @param Query<T> $query
     * @return Query<T>
     */
    public function project(Query $query): Query
    {
        $model = $this->tables[$query->getClassName()] ?? null;
        if ($model !== null) {
            foreach ($this->virtualFields($model) as $name => [$definition, $expression]) {
                $query = $query->withVirtualField(
                    $name,
                    $expression,
                    (bool) $definition->filterable,
                    (bool) $definition->sortable,
                    self::filterOperand($definition->output_type),
                );
            }
        }
        return $query;
    }

    private static function filterOperand(string $outputType): ?callable
    {
        return match ($outputType) {
            'decimal' => static function (mixed $value): RawSqlValueExpression {
                if (!is_int($value) && !is_float($value) && !is_string($value)) {
                    throw new UserError('Expected a decimal filter value.');
                }
                try {
                    return ScalarSqlExpression::decimal((string) $value);
                } catch (\InvalidArgumentException) {
                    throw new UserError('Expected a decimal filter value.');
                }
            },
            'boolean' => static fn (mixed $value): bool => match ($value) {
                true, 1, '1' => true,
                false, 0, '0' => false,
                default => throw new UserError('Expected a boolean filter value.'),
            },
            default => null,
        };
    }

    /** @param class-string<Model> $modelClass */
    public function register(string $model, string $modelClass, string $outputType, string ...$inputTypes): void
    {
        if ($model === '' || $outputType === '' || isset($this->models[$model])
            || !is_subclass_of($modelClass, Model::class)
            || array_intersect([$outputType, ...$inputTypes], [...array_keys($this->inputs), ...array_keys($this->outputs)])
            || count(array_unique([$outputType, ...$inputTypes])) !== count($inputTypes) + 1) {
            throw new \InvalidArgumentException('Invalid or duplicate custom field model registration.');
        }

        $this->models[$model] = ['class' => $modelClass, 'types' => [$outputType, ...$inputTypes]];
        $this->outputs[$outputType] = $model;
        foreach ($inputTypes as $type) {
            $this->inputs[$type] = $model;
        }
    }

    public function modelForOutput(string $type): ?string
    {
        return $this->outputs[$type] ?? null;
    }

    public function modelForInput(string $type): ?string
    {
        return $this->inputs[$type] ?? null;
    }

    public function modelClass(string $model): ?string
    {
        return $this->models[$model]['class'] ?? null;
    }

    public function types(string $model): array
    {
        return $this->models[$model]['types'] ?? [];
    }

    public function expandScreen(string $model, array $screen): array
    {
        $fields = [];
        $screen['blocks'] = $this->expandBlocks($model, $screen['blocks'], $fields);
        if ($fields !== []) {
            $screen['fields'] = ($screen['fields'] ?? []) + $fields;
        }
        return $screen;
    }

    private function expandBlocks(string $model, array $blocks, array &$fields): array
    {
        foreach ($blocks as &$block) {
            if (!empty($block['customFields']) && in_array($block['type'], ['form', 'view', 'table'], true)) {
                $additions = $block['type'] === 'table' ? [] : CustomField::screenFields($model, direct: true);
                if ($block['type'] !== 'form') {
                    foreach ($this->virtualFields($model) as $name => [$field]) {
                        $additions[$name] = [
                            'label' => $field->label ?? $name,
                            'readonly' => true,
                            'sortable' => (bool) $field->sortable,
                            'searchable' => (bool) $field->filterable,
                            'searchType' => match ($field->output_type) {
                                'integer', 'float' => 'number',
                                'boolean' => 'boolean',
                                default => 'text',
                            },
                            'searchMethod' => $field->output_type === 'string' ? 'contains' : 'equals',
                            ...($field->output_type === 'boolean' ? ['display' => 'yes-no'] : []),
                        ];
                    }
                }
                $fields += $additions;
                if ($block['type'] === 'table') {
                    $block['columns'] = array_values(array_unique([...$block['columns'], ...array_keys($additions)]));
                    $block['fields'] = ($block['fields'] ?? []) + $additions;
                    unset($block['customFields']);
                    continue;
                }
                $names = array_values(array_diff(array_keys($additions), $block['fields']));
                $block['fields'] = [...$block['fields'], ...$names];
                if ($names !== [] && isset($block['groups'])) {
                    $block['groups'][] = ['fields' => $names, 'fullWidth' => true];
                }
                unset($block['customFields']);
            }
            if (isset($block['blocks'])) {
                $block['blocks'] = $this->expandBlocks($model, $block['blocks'], $fields);
            }
            foreach ($block['items'] ?? [] as $key => $item) {
                $block['items'][$key]['blocks'] = $this->expandBlocks($model, $item['blocks'], $fields);
            }
        }
        return $blocks;
    }
}
