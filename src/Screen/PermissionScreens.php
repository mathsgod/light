<?php

namespace Light\Framework\Screen;

final class PermissionScreens implements ScreenProvider
{
    public function model(): string
    {
        return 'Permission';
    }

    public function screen(string $mode): ?array
    {
        if ($mode !== 'index') {
            return null;
        }

        $searchable = ['sortable' => true, 'searchable' => true];
        $fields = [
            'role' => ['label' => 'Role', ...$searchable],
            'username' => ['label' => 'User', 'searchable' => true],
            'value' => ['label' => 'Permission', ...$searchable],
        ];

        return [
            'permission' => 'permission.list',
            'blocks' => [[
                'type' => 'table',
                'model' => 'Permission',
                'idField' => 'permission_id',
                'columns' => array_keys($fields),
                'fields' => $fields,
                'actions' => ['delete'],
            ]],
        ];
    }
}
