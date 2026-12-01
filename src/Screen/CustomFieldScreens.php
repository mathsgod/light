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
            'name' => ['label' => 'Name', 'required' => true],
            'model' => ['label' => 'Model', 'input' => 'select', 'optionsSource' => 'models', 'required' => true],
            'type' => ['label' => 'Type', 'input' => 'select', 'required' => true, 'options' => [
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
