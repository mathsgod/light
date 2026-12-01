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
        if ($mode === 'profile-edit') {
            return $this->profileEdit();
        }

        if ($mode === 'view') {
            return $this->view();
        }

        if ($mode === 'index' || $mode === 'index-layout') {
            return $this->index($mode === 'index-layout');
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
            'schemaVersion' => 1,
            'permission' => $permission,
            'idField' => 'user_id',
            'fields' => $fields,
            'blocks' => [[
                'type' => 'form',
                'layout' => 'two-column',
                'fields' => array_keys($fields),
                'customFields' => true,
                'groups' => $groups,
            ]],
        ];
    }

    private function profileEdit(): array
    {
        $fields = [
            'username' => ['label' => 'Username', 'readonly' => true],
            'email' => ['label' => 'Email', 'validation' => 'required|email'],
            'first_name' => ['label' => 'First name', 'required' => true],
            'last_name' => ['label' => 'Last name'],
            'phone' => ['label' => 'Phone'],
            'addr1' => ['label' => 'Address1'],
            'addr2' => ['label' => 'Address2'],
            'addr3' => ['label' => 'Address3'],
        ];

        return [
            'permission' => null,
            'fields' => $fields,
            'blocks' => [[
                'type' => 'form',
                'layout' => 'stack',
                'bordered' => false,
                'fields' => array_keys($fields),
                'groups' => [
                    ['label' => 'Personal information', 'fields' => ['username', 'email', 'first_name', 'last_name']],
                    ['label' => 'Contact information', 'fields' => ['phone', 'addr1', 'addr2', 'addr3']],
                ],
            ]],
        ];
    }

    private function view(): array
    {
        return [
            'schemaVersion' => 1,
            'permission' => 'user.view',
            'idField' => 'user_id',
            'fields' => [
                'username' => ['label' => 'Username'],
                'first_name' => ['label' => 'First name'],
                'last_name' => ['label' => 'Last name'],
                'email' => ['label' => 'Email'],
                'phone' => ['label' => 'Phone'],
                'roles' => ['label' => 'Roles', 'display' => 'badges'],
                'status' => ['label' => 'Status', 'labels' => ['Active', 'Inactive']],
                'join_date' => ['label' => 'Join date'],
                'twoFactorEnabled' => ['label' => 'Two factor authentication', 'display' => 'yes-no'],
            ],
            'blocks' => [
                ['type' => 'tabs', 'items' => [
                    ['id' => 'overview', 'label' => 'Overview', 'icon' => 'sym_o_person', 'blocks' => [
                        ['type' => 'columns', 'items' => [
                            ['md' => 7, 'blocks' => [
                                ['type' => 'view', 'fields' => ['username', 'first_name', 'last_name', 'email', 'phone'], 'customFields' => true],
                            ]],
                            ['md' => 5, 'blocks' => [
                                ['type' => 'view', 'fields' => ['roles', 'status', 'join_date', 'twoFactorEnabled']],
                            ]],
                        ]],
                    ]],
                    ['id' => 'userlog', 'label' => 'User log', 'icon' => 'sym_o_description', 'permission' => 'user_log.list', 'blocks' => [
                        ['type' => 'table', 'model' => 'UserLog', 'mode' => 'user', 'filterField' => 'user_id'],
                    ]],
                    ['id' => 'eventlog', 'label' => 'Event log', 'icon' => 'sym_o_description', 'permission' => 'event_log.list', 'blocks' => [
                        ['type' => 'table', 'model' => 'EventLog', 'mode' => 'user', 'filterField' => 'user_id'],
                    ]],
                ]],
            ],
        ];
    }

    private function index(bool $withTabs): array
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

        $table = ['type' => 'table', 'model' => 'User', 'columns' => array_keys($fields)];
        $layout = [$table];
        if ($withTabs) {
            $tabs = [];
            foreach (['active' => 0, 'inactive' => 1] as $id => $status) {
                $tabs[] = [
                    'id' => $id,
                    'label' => ucfirst($id),
                    'blocks' => [[
                        ...$table,
                        'name' => 'user-' . $id,
                        'filters' => ['status' => $status],
                        'actions' => ['view', 'update', 'delete'],
                    ]],
                ];
            }
            $layout = [['type' => 'tabs', 'routeQuery' => 'tab', 'items' => $tabs]];
        }

        return [
            'schemaVersion' => 1,
            'permission' => 'user.list',
            'idField' => 'user_id',
            'fields' => $fields,
            'blocks' => $layout,
        ];
    }
}
