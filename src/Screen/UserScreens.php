<?php

namespace Light\Framework\Screen;

final class UserScreens implements ScreenProvider
{
    public function model(): string
    {
        return 'User';
    }

    public function screen(string $mode): ?array
    {
        if ($mode === 'index') {
            return $this->index();
        }

        $permission = match ($mode) {
            'add' => 'user.create',
            'edit' => 'user.update',
            default => null,
        };
        if ($permission === null) {
            return null;
        }

        $fields = [
            'username' => ['label' => 'Username', 'required' => true],
            'password' => ['label' => 'Password', 'input' => 'password', 'validationSource' => 'passwordPolicy', 'autocomplete' => 'new-password'],
            'first_name' => ['label' => 'First name', 'required' => true],
            'last_name' => ['label' => 'Last name'],
            'email' => ['label' => 'Email', 'validation' => 'required|email'],
            'phone' => ['label' => 'Phone'],
            'addr1' => ['label' => 'Address1'],
            'addr2' => ['label' => 'Address2'],
            'addr3' => ['label' => 'Address3'],
            'join_date' => ['label' => 'Join date', 'input' => 'date', 'required' => true, 'default' => gmdate('Y-m-d')],
            'expiry_date' => ['label' => 'Expiry date', 'input' => 'date'],
            'status' => [
                'label' => 'Status',
                'input' => 'select',
                'required' => true,
                'default' => 0,
                'options' => [['label' => 'Active', 'value' => 0], ['label' => 'Inactive', 'value' => 1]],
            ],
            'language' => ['label' => 'Language', 'input' => 'select', 'required' => true, 'default' => 'en', 'optionsSource' => 'languages'],
            'default_page' => ['label' => 'Default page'],
            'roles' => ['label' => 'Roles', 'input' => 'option-group', 'default' => ['Users'], 'optionsSource' => 'roles'],
        ];

        $groups = [
            ['fields' => ['username', 'password', 'first_name', 'last_name', 'email']],
            ['fields' => ['phone', 'addr1', 'addr2', 'addr3']],
            ['fields' => ['join_date', 'expiry_date', 'status', 'language', 'default_page', 'roles'], 'fullWidth' => true],
        ];

        if ($mode === 'edit') {
            unset($fields['password'], $fields['roles']);
            foreach ($groups as &$group) {
                $group['fields'] = array_values(array_intersect($group['fields'], array_keys($fields)));
            }
            unset($group);
        }

        return [
            'permission' => $permission,
            'idField' => 'user_id',
            'fields' => $fields,
            'screen' => [
                'layout' => 'two-column',
                'fields' => array_keys($fields),
                'groups' => $groups,
            ],
        ];
    }

    private function index(): array
    {
        $searchable = ['sortable' => true, 'searchable' => true];
        $fields = [
            'username' => ['label' => 'Username', 'searchPlaceholder' => 'Search by username...', ...$searchable],
            'first_name' => ['label' => 'First name', ...$searchable],
            'email' => ['label' => 'Email', ...$searchable],
            'phone' => ['label' => 'Phone', ...$searchable],
            'join_date' => [
                'label' => 'Join date',
                'searchType' => 'date',
                'searchPlaceholder' => 'Pick a date range...',
                ...$searchable,
            ],
            'has2FA' => ['label' => '2FA', 'display' => 'checkmark'],
        ];

        return [
            'permission' => 'user.list',
            'idField' => 'user_id',
            'fields' => $fields,
            'screen' => ['columns' => array_keys($fields)],
        ];
    }
}
