<?php

namespace Light\Framework\Screen;

final class RoleScreens implements ScreenProvider
{
    public function model(): string
    {
        return 'Role';
    }

    public function screen(string $mode): ?array
    {
        if ($mode !== 'add') {
            return null;
        }

        return [
            'permission' => 'role.add',
            'idField' => 'role_id',
            'fields' => [
                'name' => ['label' => 'Name', 'required' => true],
                'childs' => [
                    'label' => 'Child',
                    'input' => 'option-group',
                    'optionsSource' => 'roles',
                    'default' => ['Users'],
                ],
            ],
            'screen' => ['layout' => 'stack', 'fields' => ['name', 'childs']],
        ];
    }
}
