<?php

namespace Light\Framework\Screen;

final class SystemValueScreens implements ScreenProvider
{
    public function model(): string
    {
        return 'SystemValue';
    }

    public function screen(string $mode): ?array
    {
        $right = match ($mode) {
            'add' => 'system_value.add',
            'edit' => 'system_value.update',
            'index', 'view' => 'system_value.list',
            default => null,
        };

        if ($right === null) {
            return null;
        }

        $fields = [
            'name' => [
                'label' => 'Name',
                'input' => 'text',
                'required' => true,
                'sortable' => true,
                'searchable' => true,
                'searchPlaceholder' => 'Search by name...',
            ],
            'value' => [
                'label' => 'Value',
                'input' => 'textarea',
                'required' => true,
                'display' => 'multiline',
                'autogrow' => $mode === 'edit',
                'sortable' => true,
            ],
        ];

        return [
            'permission' => $right,
            'idField' => 'systemvalue_id',
            'fields' => $fields,
            'screen' => $mode === 'index'
                ? ['columns' => ['name', 'value']]
                : ['layout' => 'stack', 'fields' => ['name', 'value']],
        ];
    }
}
