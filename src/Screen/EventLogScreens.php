<?php

namespace Light\Framework\Screen;

final class EventLogScreens implements ScreenProvider
{
    public function model(): string
    {
        return 'EventLog';
    }

    public function screen(string $mode): ?array
    {
        if ($mode !== 'index' && $mode !== 'user') {
            return null;
        }

        $searchable = ['sortable' => true, 'searchable' => true];
        $fields = [
            'eventlog_id' => ['label' => 'EventLog ID', 'autoWidth' => true, ...$searchable],
            'class' => ['label' => 'Class', ...$searchable],
            'id' => ['label' => 'ID', 'searchType' => 'number', 'searchMethod' => 'range', ...$searchable],
            'action' => ['label' => 'Action', ...$searchable],
            'created_time' => ['label' => 'Created time', 'searchType' => 'date', ...$searchable],
            'username' => ['label' => 'Username', ...$searchable],
        ];

        if ($mode === 'user') {
            unset($fields['username']);
        }

        return [
            'schemaVersion' => 1,
            'permission' => 'event_log.list',
            'idField' => 'eventlog_id',
            'fields' => $fields,
            'screen' => ['layout' => [[
                'type' => 'table',
                'model' => 'EventLog',
                'columns' => array_keys($fields),
                'sortBy' => 'eventlog_id:desc',
                'actions' => $mode === 'index' ? ['view'] : [],
            ]]],
        ];
    }
}
