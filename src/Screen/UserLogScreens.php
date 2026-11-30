<?php

namespace Light\Framework\Screen;

final class UserLogScreens implements ScreenProvider
{
    public function model(): string
    {
        return 'UserLog';
    }

    public function screen(string $mode): ?array
    {
        if ($mode !== 'index' && $mode !== 'user') {
            return null;
        }

        $fields = [
            'userlog_id' => ['label' => 'ID', 'autoWidth' => true, 'searchMethod' => 'equals'],
            'username' => ['label' => 'User'],
            'login_dt' => ['label' => 'Login time', 'searchType' => 'date'],
            'last_access_time' => ['label' => 'Last access time', 'searchType' => 'date'],
            'logout_dt' => ['label' => 'Logout time', 'searchType' => 'date'],
            'result' => [
                'label' => 'Result',
                'searchType' => 'select',
                'searchOptions' => [
                    ['label' => 'SUCCESS', 'value' => 'SUCCESS'],
                    ['label' => 'FAIL', 'value' => 'FAIL'],
                ],
            ],
            'user_agent' => ['label' => 'User agent', 'display' => 'multiline'],
            'ip' => ['label' => 'IP Address'],
        ];

        foreach ($fields as &$field) {
            $field['sortable'] = true;
            $field['searchable'] = true;
        }
        unset($field);

        if ($mode === 'user') {
            unset($fields['username'], $fields['ip']);
        }

        return [
            'schemaVersion' => 1,
            'permission' => 'user_log.list',
            'idField' => 'userlog_id',
            'fields' => $fields,
            'screen' => ['layout' => [[
                'type' => 'table',
                'model' => 'UserLog',
                'columns' => array_keys($fields),
                'sortBy' => 'login_dt:desc',
            ]]],
        ];
    }
}
