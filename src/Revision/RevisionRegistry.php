<?php

namespace Light\Framework\Revision;

use Light\Db\Database;
use Light\Framework\Model;

final class RevisionRegistry
{
    private array $fields = [];

    /** @param class-string<Model> $model */
    public function register(string $model, array $readableFields, array $restorableFields = []): void
    {
        if (!is_subclass_of($model, Model::class) || isset($this->fields[$model])
            || array_diff($restorableFields, $readableFields)) {
            throw new \InvalidArgumentException('Invalid revision model or field registration.');
        }
        $this->fields[$model] = ['read' => $readableFields, 'restore' => $restorableFields];
    }

    public function readableFields(string $model): array
    {
        return $this->fields[$model]['read'] ?? [];
    }

    public function restorableFields(Model $record): array
    {
        $mapping = Database::getDefault()->metadata($record::class);
        return array_values(array_diff(
            array_intersect($this->fields[$record::class]['restore'] ?? [], $record->__fields()),
            $mapping->keys,
            ['created_time', 'created_by', 'updated_time', 'updated_by'],
        ));
    }

    public function load(string $model, int $id): ?Model
    {
        return isset($this->fields[$model]) ? $model::Get($id) : null;
    }
}
