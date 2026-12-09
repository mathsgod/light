<?php

declare(strict_types=1);

namespace Light\Framework\Screen;

use Closure;
use GraphQL\Error\UserError;
use Light\Framework\GraphQL\DatabaseModelSchema;
use Light\Framework\Database\DatabaseModelRecords;
use Light\Framework\Database\Sql;
use PDOException;

final class PageView
{
    public static function all(): array
    {
        $rows = Sql::rows('SELECT * FROM PageView ORDER BY route_pattern');
        foreach ($rows as &$row) {
            $row['definition'] = json_decode($row['definition'], true, flags: JSON_THROW_ON_ERROR);
        }
        return $rows;
    }

    public static function save(?int $id, string $title, string $pattern, string $permission, string $status, string $definition): bool
    {
        $title = trim($title);
        $permission = trim($permission);
        [$model, $mode] = self::route($pattern);
        if (strlen($pattern) > 191 || $title === '' || mb_strlen($title) > 160
            || $permission === '' || strlen($permission) > 128 || $permission === '*'
            || !in_array($status, ['draft', 'published'], true)) {
            throw new UserError('Enter a title, permission and publication status.');
        }
        self::validatedBlocks($definition, $model, $mode, $status === 'draft');
        $values = [$title, $pattern, $permission, $status, $definition];
        try {
            if ($id === null) {
                Sql::execute('INSERT INTO PageView (title, route_pattern, permission, status, definition) VALUES (?, ?, ?, ?, ?)', $values);
            } else {
                Sql::execute('UPDATE PageView SET title = ?, route_pattern = ?, permission = ?, status = ?, definition = ? WHERE page_view_id = ?', [...$values, $id]);
            }
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) === 1062) {
                throw new UserError('This route already has a page definition.');
            }
            throw $error;
        }
        return true;
    }

    public static function resolve(string $path, Closure $isAllowed): array
    {
        if (preg_match('~\A/([A-Z][A-Za-z0-9]*)/add/?\z~', $path, $route)) {
            $model = $route[1];
            $id = '';
            $pattern = "/$model/add";
            $mode = 'add';
        } elseif (preg_match('~\A/([A-Z][A-Za-z0-9]*)/([^/]+)/([a-z][a-z0-9_-]*)/?\z~', $path, $route)) {
            [, $model, $encodedId, $action] = $route;
            $id = rawurldecode($encodedId);
            $pattern = "/$model/:id/$action";
            $mode = $action === 'edit' ? 'edit' : null;
        } else {
            return ['found' => false];
        }
        try {
            $row = Sql::rows("SELECT title, permission, definition FROM PageView WHERE BINARY route_pattern = ? AND status = 'published'",
                [$pattern])[0] ?? null;
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                return ['found' => false];
            }
            throw $error;
        }
        if ($row === null) {
            return ['found' => false];
        }
        if (!$isAllowed($row['permission'])) {
            return ['found' => true, 'page' => null];
        }

        try {
            $blocks = self::readProject($row['definition']);
        } catch (UserError) {
            return ['found' => true, 'page' => null];
        }
        return ['found' => true] + (self::build($row['title'], $blocks, $model, $id, $mode, $isAllowed) ?? ['page' => null]);
    }

    public static function preview(string $title, string $pattern, string $id, string $definition, Closure $isAllowed): ?array
    {
        [$model, $mode] = self::route($pattern);
        $blocks = self::validatedBlocks($definition, $model, $mode);
        return self::build($title, $blocks, $model, $mode === 'add' ? '' : $id, $mode, $isAllowed);
    }

    private static function build(string $title, array $blocks, string $model, string $id, ?string $mode, Closure $allowed): ?array
    {
        $form = match ($mode) {
            'add' => DatabaseModelRecords::form($model, $allowed),
            'edit' => DatabaseModelRecords::editForm($model, $id, $allowed),
            default => null,
        };
        if ($mode !== null && $form === null) {
            return null;
        }
        $record = $mode === 'add' ? null : DatabaseModelRecords::view($model, $id, $allowed);
        if ($mode === null && $record === null) {
            return null;
        }
        return self::render($title, $blocks, $model, $id, $record ?? ['fields' => [], 'record' => []], $allowed, $form);
    }


    public static function tableOptions(Closure $isAllowed): array
    {
        $options = [];
        foreach (Sql::rows("SELECT name FROM ModelDefinition WHERE status = 'published' AND list_enabled = 1 ORDER BY name") as $row) {
            $fields = DatabaseModelRecords::listFields($row['name'], $isAllowed);
            if ($fields !== []) {
                $options[] = ['model' => $row['name'], 'fields' => $fields];
            }
        }
        return $options;
    }

    public static function recordFields(string $pattern, Closure $isAllowed): array
    {
        return DatabaseModelRecords::viewFields(self::route($pattern)[0], $isAllowed);
    }

    public static function relationOptions(string $pattern, Closure $isAllowed): array
    {
        $model = self::route($pattern)[0];
        $options = [];
        $rows = Sql::rows("SELECT m.name, f.field_name, f.form_config FROM ModelDefinition m
            JOIN ModelFieldDefinition f USING (model_definition_id)
            WHERE m.status = 'published' AND m.list_enabled = 1 AND f.readable = 1 AND f.form_config IS NOT NULL
            ORDER BY m.name, f.field_name");
        foreach ($rows as $row) {
            $config = json_decode($row['form_config'], true);
            if (($config['input'] ?? null) !== 'relation' || ($config['relation']['model'] ?? null) !== $model) {
                continue;
            }
            $fields = DatabaseModelRecords::relatedFields($row['name'], $row['field_name'], $model, $isAllowed);
            if ($fields !== null) {
                $options[] = ['model' => $row['name'], 'field' => $row['field_name'], 'fields' => $fields,
                    'filterFields' => array_values(array_filter(DatabaseModelRecords::filterOptions($row['name'], $isAllowed),
                        static fn (array $field): bool => $field['name'] !== $row['field_name']))];
            }
        }
        return $options;
    }

    public static function formFields(string $pattern, Closure $allowed): array
    {
        [$model, $mode] = self::route($pattern);
        return $mode === null ? [] : array_values(DatabaseModelRecords::form(
            $model, $allowed, updating: $mode === 'edit', loadOptions: false,
        )['fields'] ?? []);
    }

    private static function route(string $pattern): array
    {
        if (preg_match('~\A/([A-Z][A-Za-z0-9]*)/add\z~', $pattern, $route)) {
            return [$route[1], 'add'];
        }
        if (!preg_match('~\A/([A-Z][A-Za-z0-9]*)/:id/([a-z][a-z0-9_-]*)\z~', $pattern, $route)) {
            throw new UserError('Enter a route like /Product/add, /Product/:id/edit or /Category/:id/products.');
        }
        return [$route[1], $route[2] === 'edit' ? 'edit' : null];
    }

    private static function projectBlocks(array $components, int $depth = 0): array
    {
        if ($depth > 8 || !array_is_list($components)) {
            throw new UserError('Invalid GrapesJS block structure.');
        }
        $blocks = [];
        foreach ($components as $component) {
            $children = $component['components'] ?? [];
            if (!is_array($children)) {
                throw new UserError('Invalid GrapesJS block content.');
            }
            $fields = static fn ($value): array => is_string($value)
                ? preg_split('/\s*,\s*/', trim($value), -1, PREG_SPLIT_NO_EMPTY)
                : throw new UserError('Invalid GrapesJS field selection.');
            $blocks[] = match ($component['type'] ?? null) {
                'light-form' => ['type' => 'form', 'mode' => $component['mode'] ?? '', 'fields' => $fields($component['fields'] ?? ''),
                    'redirect' => $component['redirect'] ?? '', 'validation' => $component['validation'] ?? []],
                'light-record-details' => ['type' => 'recordDetails', 'title' => $component['title'] ?? '',
                    'fields' => $fields($component['fields'] ?? '')],
                'light-table' => ['type' => 'table', 'model' => $component['model'] ?? '',
                    'columns' => $fields($component['columns'] ?? ''), 'actions' => $fields($component['actions'] ?? '')],
                'light-related-table' => ['type' => 'relatedTable', 'model' => $component['model'] ?? '', 'field' => $component['field'] ?? '',
                    'columns' => $fields($component['columns'] ?? ''), 'fixedFilters' => $component['fixedFilters'] ?? []],
                'light-card' => ['type' => 'card', 'title' => $component['title'] ?? '', 'minimizable' => $component['minimizable'] ?? false,
                    'blocks' => self::projectBlocks($children, $depth + 1)],
                'light-row' => ['type' => 'row', 'columns' => self::projectBlocks($children, $depth + 1)],
                'light-column' => ['type' => 'column', 'md' => $component['md'] ?? null,
                    'blocks' => self::projectBlocks($children, $depth + 1)],
                'light-tabs' => ['type' => 'tabs', 'routeQuery' => $component['routeQuery'] ?? '', 'items' => self::projectBlocks($children, $depth + 1)],
                'light-tab' => ['label' => $component['label'] ?? '', 'routeKey' => $component['routeKey'] ?? '', 'blocks' => self::projectBlocks($children, $depth + 1)],
                default => throw new UserError('Use Light blocks in the GrapesJS layout.'),
            };
        }
        return $blocks;
    }

    private static function readProject(string $definition): array
    {
        $project = json_decode($definition, true);
        $pages = $project['pages'] ?? null;
        $frames = $pages[0]['frames'] ?? null;
        $wrapper = $frames[0]['component'] ?? null;
        if (!is_array($pages) || !array_is_list($pages) || count($pages) !== 1
            || !is_array($frames) || !array_is_list($frames) || count($frames) !== 1
            || ($wrapper['type'] ?? null) !== 'wrapper'
            || !is_array($wrapper['components'] ?? [])) {
            throw new UserError('A PageView needs one GrapesJS page and frame.');
        }
        return self::projectBlocks($wrapper['components'] ?? []);
    }

    private static function validatedBlocks(string $definition, string $model, ?string $mode, bool $allowEmpty = false): array
    {
        $blocks = self::readProject($definition);
        if (!$allowEmpty && $blocks === []) {
            throw new UserError('Add a block to the page.');
        }
        $forms = 0;
        self::validateForms($blocks, $model, $mode, $forms);
        if (!$allowEmpty && $mode !== null && $forms !== 1) {
            throw new UserError('Add one Form block to this page.');
        }
        $hasTabs = false;
        foreach ($blocks as $block) {
            $type = $block['type'] ?? null;
            if ($type === 'form') {
                continue;
            }
            if ($type === 'recordDetails') {
                self::validateDetails($block);
                continue;
            }
            if ($type === 'table') {
                self::validateTable($block);
                continue;
            }
            if ($type === 'card') {
                self::validateCard($block);
                continue;
            }
            if ($type === 'row') {
                self::validateRow($block);
                continue;
            }
            if ($type !== 'tabs' || $hasTabs) {
                throw new UserError('Use supported blocks and at most one Tabs block.');
            }
            $hasTabs = true;
            $items = $block['items'] ?? null;
            if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > 12) {
                throw new UserError('Add between one and twelve related tabs.');
            }
            $routeQuery = $block['routeQuery'];
            if (!is_string($routeQuery) || ($routeQuery !== '' && !preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/', $routeQuery))) {
                throw new UserError('Enter a valid tab URL query parameter.');
            }
            $routeKeys = [];
            foreach ($items as $index => $tab) {
                $key = $tab['routeKey'] ?? '';
                if ($routeQuery !== '') {
                    if (!is_string($key) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/', $key) || isset($routeKeys[$key])) {
                        throw new UserError('Give each tab a unique URL value, such as details or products.');
                    }
                    $routeKeys[$key] = true;
                }
                $children = $tab['blocks'] ?? null;
                $label = $tab['label'] ?? null;
                if (!is_string($label) || trim($label) === '' || mb_strlen($label) > 100) {
                    throw new UserError('Enter a name for tab ' . ($index + 1) . ' (up to 100 characters).');
                }
                if (!is_array($children) || !array_is_list($children) || (!$allowEmpty && $children === [])) {
                    throw new UserError(sprintf('Add at least one block inside the "%s" tab.', $label));
                }
                $hasTable = false;
                foreach ($children as $child) {
                    $childType = $child['type'] ?? null;
                    if ($childType === 'form') {
                        continue;
                    }
                    if ($childType === 'recordDetails') {
                        self::validateDetails($child);
                        continue;
                    }
                    if ($childType === 'table') {
                        self::validateTable($child);
                        continue;
                    }
                    if ($childType === 'card') {
                        self::validateCard($child);
                        continue;
                    }
                    if ($childType === 'row') {
                        self::validateRow($child);
                        continue;
                    }
                    if ($childType !== 'relatedTable' || $hasTable) {
                        throw new UserError('Use supported blocks and at most one Related Table per tab.');
                    }
                    $hasTable = true;
                    if (!is_string($child['model'] ?? null) || !is_string($child['field'] ?? null)
                        || !DatabaseModelRecords::hasRelation($child['model'], $child['field'], $model)) {
                        throw new UserError('Choose a readable, filterable relation to the page model for each Related Table.');
                    }
                    self::validateFields($child['columns'] ?? []);
                    $filters = self::fixedFilters($child);
                    DatabaseModelRecords::validateFilters($child['model'], $filters, static fn (): bool => true);
                }
            }
        }
        return $blocks;
    }

    private static function validateForms(array $blocks, string $model, ?string $mode, int &$count): void
    {
        foreach ($blocks as $block) {
            $type = $block['type'] ?? null;
            if ($type === 'row') {
                foreach ($block['columns'] as $column) {
                    self::validateForms($column['blocks'] ?? [], $model, $mode, $count);
                }
            } elseif ($type === 'card') {
                self::validateForms($block['blocks'], $model, $mode, $count);
            } elseif ($type === 'tabs') {
                foreach ($block['items'] as $tab) {
                    self::validateForms($tab['blocks'] ?? [], $model, $mode, $count);
                }
            } elseif ($type === 'form') {
                if (++$count > 1) {
                    throw new UserError('Use only one Form block per page.');
                }
                if ($mode === null || ($block['mode'] !== '' && $block['mode'] !== $mode)) {
                    throw new UserError('Use Add mode on /Model/add or Edit mode on /Model/:id/edit.');
                }
                self::validateFields($block['fields']);
                $redirect = $block['redirect'];
                if (!is_string($redirect) || ($redirect !== '' && !preg_match('~\A/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]*\z~', $redirect))) {
                    throw new UserError('Enter an internal path for the success redirect.');
                }
                $fields = self::formFields($mode === 'add' ? "/$model/add" : "/$model/:id/edit", static fn (): bool => true);
                if ($fields === []) {
                    throw new UserError('Enable the model form and configure writable fields first.');
                }
                if (array_diff($block['fields'], array_column($fields, 'name')) !== []) {
                    throw new UserError('Choose writable fields from the model form.');
                }
                $selected = DatabaseModelRecords::selectFields(array_column($fields, null, 'name'), $block['fields']);
                self::validateFormRules($block['validation'], $selected);
                foreach ($fields as $field) {
                    if ($mode === 'add' && $field['required'] && $block['fields'] !== [] && !in_array($field['name'], $block['fields'], true)) {
                        throw new UserError('Include all required fields in the Add form.');
                    }
                }
            }
        }
    }

    private static function validateFormRules(mixed $validation, array $fields): void
    {
        if (!is_array($validation) || array_diff_key($validation, $fields) !== []) {
            throw new UserError('Configure validation only for fields shown on the form.');
        }
        foreach ($validation as $name => $rules) {
            if (!is_array($rules) || array_diff(array_keys($rules), ['required', 'email', 'minLength', 'maxLength', 'min', 'max']) !== []) {
                throw new UserError("Invalid validation rules for $name.");
            }
            $field = $fields[$name];
            $text = in_array($field['type'], ['text', 'textarea'], true) && $field['input'] !== 'select';
            $number = in_array($field['type'], ['integer', 'decimal'], true);
            foreach ($rules as $rule => $value) {
                $valid = match ($rule) {
                    'required' => is_bool($value) && (!$field['required'] || $value),
                    'email' => $text && is_bool($value),
                    'minLength', 'maxLength' => $text && is_int($value) && $value >= 0,
                    'min', 'max' => $number && (is_int($value) || is_float($value)) && is_finite((float) $value),
                };
                if (!$valid) {
                    throw new UserError("Invalid $rule rule for $name.");
                }
            }
            if (($rules['minLength'] ?? 0) > ($rules['maxLength'] ?? PHP_INT_MAX)
                || ($rules['min'] ?? -INF) > ($rules['max'] ?? INF)
                || ($text && $field['length'] > 0 && ($rules['minLength'] ?? 0) > $field['length'])) {
                throw new UserError("Check the minimum and maximum for $name.");
            }
        }
    }

    private static function validateCard(array $card): void
    {
        $title = $card['title'] ?? '';
        $children = $card['blocks'] ?? null;
        if (!is_string($title) || mb_strlen($title) > 160 || !is_bool($card['minimizable'] ?? false)
            || !is_array($children) || !array_is_list($children)) {
            throw new UserError('Enter valid card settings.');
        }
        foreach ($children as $child) {
            match ($child['type'] ?? null) {
                'form' => null,
                'recordDetails' => self::validateDetails($child),
                'table' => self::validateTable($child),
                'row' => self::validateRow($child),
                default => throw new UserError('Use Record Details, Form, Table or Row blocks inside a Card.'),
            };
        }
    }

    private static function validateRow(array $row): void
    {
        $columns = $row['columns'];
        if ($columns === [] || count($columns) > 12) {
            throw new UserError('Add between one and twelve columns to each Row.');
        }
        foreach ($columns as $column) {
            $md = $column['md'] ?? null;
            if (($column['type'] ?? null) !== 'column' || !is_int($md) || $md < 1 || $md > 12) {
                throw new UserError('Use Columns with an MD width between 1 and 12 inside a Row.');
            }
            foreach ($column['blocks'] as $child) {
                match ($child['type'] ?? null) {
                    'recordDetails' => self::validateDetails($child),
                    'form' => null,
                    'table' => self::validateTable($child),
                    'card' => self::validateCard($child),
                    default => throw new UserError('Use Record Details, Form, Table or Card blocks inside a Column.'),
                };
            }
        }
    }

    private static function validateTable(array $block): void
    {
        if (!is_string($block['model'] ?? null) || DatabaseModelRecords::listFields($block['model'], static fn (): bool => true) === []) {
            throw new UserError('Choose a published model with a readable list for each Table block.');
        }
        self::validateFields($block['columns'] ?? []);
        if (array_diff($block['actions'], ['view', 'edit', 'delete']) !== []) {
            throw new UserError('Choose valid Table actions.');
        }
    }

    private static function appendTable(array &$blocks, array $definition, Closure $isAllowed): void
    {
        $name = $definition['model'];
        $model = DatabaseModelRecords::listDefinition($name, $isAllowed);
        $columns = DatabaseModelRecords::selectFields($model['fields'] ?? [], $definition['columns'] ?? []);
        if ($columns !== []) {
            $key = $model['primary_key_column'];
            $actions = [];
            if (isset($model['fields'][$key])) {
                foreach (array_unique($definition['actions']) as $action) {
                    $allowed = match ($action) {
                        'view' => DatabaseModelRecords::canView($name, $isAllowed),
                        'edit' => DatabaseModelRecords::form($name, $isAllowed, updating: true, loadOptions: false) !== null,
                        'delete' => DatabaseModelRecords::canDelete($name, $isAllowed),
                        default => false,
                    };
                    if ($allowed) {
                        $actions[] = $action;
                    }
                }
            }
            $blocks[] = [
                'type' => 'table', 'fields' => $columns, 'actions' => $actions,
                'source' => [
                    'model' => $name,
                    'query' => DatabaseModelSchema::queryName($name),
                    'key' => isset($columns[$key]) || $actions !== [] ? $key : null,
                ],
            ];
        }
    }

    private static function fixedFilters(array $table): array
    {
        $filters = $table['fixedFilters'];
        if (!is_array($filters) || count($filters) > 31 || array_key_exists($table['field'], $filters)) {
            throw new UserError('Choose fixed filters on fields other than the relation field.');
        }
        foreach ($filters as $condition) {
            if (!is_array($condition) || array_keys($condition) !== ['eq']) {
                throw new UserError('Use Equals for fixed filters.');
            }
        }
        return $filters;
    }

    private static function validateFields(mixed $fields): void
    {
        if (!is_array($fields) || !array_is_list($fields) || array_filter($fields, static fn ($name): bool =>
            !is_string($name) || !preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', $name))) {
            throw new UserError('Choose valid field names.');
        }
    }

    private static function validateDetails(array $block): void
    {
        $title = $block['title'] ?? '';
        if (!is_string($title) || mb_strlen($title) > 160) {
            throw new UserError('Enter a Record Details card title of up to 160 characters.');
        }
        self::validateFields($block['fields'] ?? []);
    }

    private static function appendDetails(array &$blocks, array $definition, array $record): void
    {
        $fields = DatabaseModelRecords::selectFields($record['fields'], $definition['fields'] ?? []);
        if ($fields !== []) {
            $blocks[] = ['type' => 'recordDetails', 'title' => trim($definition['title'] ?? ''), 'details' => [
                'fields' => $fields,
                'record' => array_intersect_key($record['record'], $fields),
            ]];
        }
    }

    private static function appendCard(array &$blocks, array $card, array $record, Closure $isAllowed, ?array $form, string $model, string $id): void
    {
        $children = [];
        foreach ($card['blocks'] as $child) {
            self::appendBlock($children, $child, $record, $isAllowed, $form, $model, $id);
        }
        if ($children !== [] || $card['blocks'] === []) {
            $blocks[] = [
                'type' => 'card',
                'title' => trim($card['title'] ?? ''),
                'minimizable' => $card['minimizable'] ?? false,
                'blocks' => $children,
            ];
        }
    }

    private static function appendForm(array &$blocks, array $block, ?array $form, string $model, string $id): void
    {
        $fields = DatabaseModelRecords::selectFields(array_column($form['fields'] ?? [], null, 'name'), $block['fields']);
        if ($fields === []) {
            return;
        }
        $blocks[] = [
            'type' => 'form', 'model' => $model, 'id' => $id === '' ? null : $id,
            'fields' => array_values($fields), 'values' => array_intersect_key($form['values'] ?? [], $fields),
            'redirect' => $block['redirect'] ?: "/$model",
            'validation' => (object) array_intersect_key($block['validation'], $fields),
        ];
    }

    private static function appendBlock(array &$blocks, array $block, array $record, Closure $isAllowed, ?array $form, string $model, string $id): void
    {
        switch ($block['type']) {
            case 'recordDetails':
                self::appendDetails($blocks, $block, $record);
                break;
            case 'form':
                self::appendForm($blocks, $block, $form, $model, $id);
                break;
            case 'table':
                self::appendTable($blocks, $block, $isAllowed);
                break;
            case 'card':
                self::appendCard($blocks, $block, $record, $isAllowed, $form, $model, $id);
                break;
            case 'row':
                $columns = [];
                foreach ($block['columns'] as $column) {
                    $children = [];
                    foreach ($column['blocks'] as $child) {
                        self::appendBlock($children, $child, $record, $isAllowed, $form, $model, $id);
                    }
                    $columns[] = ['md' => $column['md'], 'blocks' => $children];
                }
                $blocks[] = ['type' => 'row', 'columns' => $columns];
                break;
        }
    }

    private static function render(string $title, array $definitions, string $model, string $id, array $record, Closure $isAllowed, ?array $form): array
    {
        $blocks = [];
        foreach ($definitions as $block) {
            if ($block['type'] !== 'tabs') {
                self::appendBlock($blocks, $block, $record, $isAllowed, $form, $model, $id);
                continue;
            }
            $tabs = [];
            foreach ($block['items'] as $index => $tab) {
                $children = [];
                foreach ($tab['blocks'] as $child) {
                    if ($child['type'] !== 'relatedTable') {
                        self::appendBlock($children, $child, $record, $isAllowed, $form, $model, $id);
                        continue;
                    }
                    if ($id === '') {
                        continue;
                    }
                    $fields = DatabaseModelRecords::relatedFields($child['model'], $child['field'], $model, $isAllowed);
                    $columns = DatabaseModelRecords::selectFields($fields ?? [], $child['columns'] ?? []);
                    if ($columns !== []) {
                        try {
                            $fixed = self::fixedFilters($child);
                            if ($fixed !== []) {
                                DatabaseModelRecords::validateFilters($child['model'], $fixed, $isAllowed);
                            }
                        } catch (UserError) {
                            continue;
                        }
                        $children[] = [
                            'type' => 'relatedTable', 'fields' => $columns,
                            'source' => [
                                'model' => $child['model'],
                                'query' => DatabaseModelSchema::queryName($child['model']),
                                'filters' => [$child['field'] => ['eq' => $id]] + $fixed,
                            ],
                        ];
                    }
                }
                if ($children !== []) {
                    $tabs[] = ['index' => $index, 'label' => $tab['label'], 'routeKey' => $tab['routeKey'], 'blocks' => $children];
                }
            }
            if ($tabs !== []) {
                $blocks[] = ['type' => 'tabs', 'routeQuery' => $block['routeQuery'], 'items' => $tabs];
            }
        }
        return ['page' => ['title' => $title, 'blocks' => $blocks]];
    }
}
