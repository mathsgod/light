<?php

namespace Light\Framework\Screen;

final class SystemScreens implements ScreenProvider
{
    public function model(): string
    {
        return 'System';
    }

    public function screen(string $mode): ?array
    {
        if ($mode !== 'index') {
            return null;
        }

        $fields = [
            'arch' => ['label' => 'Arch'],
            'os' => ['label' => 'OS'],
            'CPUCores' => ['label' => 'CPUCores'],
            'hostname' => ['label' => 'Hostname'],
            'memoryTotal' => ['label' => 'Memory Total'],
            'memoryFree' => ['label' => 'Memory Free'],
            'memoryAvailable' => ['label' => 'Memory Available'],
        ];

        return [
            'schemaVersion' => 1,
            'permission' => 'system.index',
            'fields' => $fields,
            'screen' => ['layout' => [
                ['type' => 'view', 'fields' => array_keys($fields)],
                [
                    'type' => 'table',
                    'source' => 'server',
                    'columns' => [
                        ['name' => 'name', 'label' => 'Name', 'sortable' => true],
                        ['name' => 'value', 'label' => 'Value', 'display' => 'wrap'],
                    ],
                ],
            ]],
        ];
    }
}
