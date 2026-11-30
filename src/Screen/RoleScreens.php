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
            'schemaVersion' => 1,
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
            'screen' => ['layout' => [['type' => 'form', 'fields' => ['name', 'childs']]]],
        ];
    }
}
