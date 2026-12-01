<?php

namespace Light\Framework\Screen;

interface ScreenProvider
{
    public function model(): string;

    /**
     * @return array{permission: string|null, schemaVersion?: int, idField?: string, fields?: array<string, array>, blocks: list<array>}|null
     */
    public function screen(string $mode): ?array;
}
