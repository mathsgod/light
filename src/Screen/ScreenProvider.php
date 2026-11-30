<?php

namespace Light\Framework\Screen;

interface ScreenProvider
{
    public function model(): string;

    /**
     * @return array{permission: string, schemaVersion?: int, idField?: string, fields: array<string, array>, screen: array}|null
     */
    public function screen(string $mode): ?array;
}
