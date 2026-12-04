<?php

namespace Light\Framework\Screen;

final class CustomFieldScreens implements ScreenProvider
{
    public function model(): string
    {
        return 'CustomField';
    }

    public function screen(string $mode): ?array
    {
        if ($mode === 'index') {
            $searchable = ['sortable' => true, 'searchable' => true];
            $fields = [
                'name' => ['label' => 'Name', ...$searchable],
                'model' => ['label' => 'Model', ...$searchable],
                'type' => ['label' => 'Type', ...$searchable],
                'virtual' => ['label' => 'Virtual field', 'display' => 'checkmark'],
                'validation' => ['label' => 'Validation', ...$searchable],
            ];

            return [
                'permission' => 'custom_field.list',
                'blocks' => [[
                    'type' => 'table',
                    'model' => $this->model(),
                    'idField' => 'custom_field_id',
                    'columns' => array_keys($fields),
                    'fields' => $fields,
                    'actions' => ['edit', 'delete'],
                ]],
            ];
        }

        $permission = match ($mode) {
            'add' => 'custom_field.add',
            'edit' => 'custom_field.update',
            default => null,
        };
        if ($permission === null) {
            return null;
        }

        $fields = [
            'name' => ['label' => 'Name', 'required' => true, 'readonly' => $mode === 'edit'],
            'model' => ['label' => 'Model', 'input' => 'select', 'optionsSource' => 'models', 'required' => true, 'readonly' => $mode === 'edit'],
            'virtual' => ['label' => 'Virtual field', 'input' => 'checkbox', 'readonly' => $mode === 'edit'],
            'expression' => ['label' => 'SQL expression', 'input' => 'textarea'],
            'output_type' => ['label' => 'Output type', 'input' => 'select', 'options' => array_map(
                static fn (string $type): array => ['label' => ucfirst($type), 'value' => $type],
                \Light\Framework\Model\CustomField::OUTPUT_TYPES,
            )],
            'filterable' => ['label' => 'Allow filtering', 'input' => 'checkbox'],
            'sortable' => ['label' => 'Allow sorting', 'input' => 'checkbox'],
            'type' => ['label' => 'Type', 'input' => 'select', 'readonly' => $mode === 'edit', 'options' => [
                ['label' => 'Text', 'value' => 'text'],
                ['label' => 'Textarea', 'value' => 'textarea'],
                ['label' => 'Select', 'value' => 'select'],
                ['label' => 'Date', 'value' => 'date'],
                ['label' => 'Time', 'value' => 'time'],
            ]],
            'validation' => ['label' => 'Validation', 'input' => 'hidden'],
            'label' => ['label' => 'Label', 'required' => true],
            'options' => ['label' => 'Options', 'input' => 'hidden'],
            'default_value' => ['label' => 'Default Value'],
            'placeholder' => ['label' => 'Placeholder'],
            'order' => ['label' => 'Order', 'input' => 'number'],
            'help' => ['label' => 'Help'],
        ];

        return [
            'permission' => $permission,
            'idField' => 'custom_field_id',
            'fields' => $fields,
            'blocks' => [['type' => 'form', 'fields' => array_keys($fields)]],
        ];
    }
}
