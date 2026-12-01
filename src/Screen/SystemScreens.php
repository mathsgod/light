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
        if ($mode === 'package') {
            return [
                'permission' => 'system.package',
                'blocks' => [[
                    'type' => 'table',
                    'source' => 'package',
                    'columns' => [
                        ['name' => 'name', 'label' => 'Name'],
                        ['name' => 'version', 'label' => 'Version'],
                    ],
                ]],
            ];
        }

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
            'blocks' => [
                ['type' => 'card', 'blocks' => [
                    ['type' => 'view', 'fields' => array_keys($fields), 'layout' => 'stack'],
                ]],
                [
                    'type' => 'table',
                    'source' => 'server',
                    'columns' => [
                        ['name' => 'name', 'label' => 'Name', 'sortable' => true],
                        ['name' => 'value', 'label' => 'Value', 'display' => 'wrap'],
                    ],
                ],
            ],
        ];
    }
}
