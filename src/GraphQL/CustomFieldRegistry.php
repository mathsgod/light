<?php

declare(strict_types=1);

namespace Light\Framework\GraphQL;

use Light\Framework\Model;
use Light\Framework\Model\CustomField;

final class CustomFieldRegistry
{
    private array $models = [];
    private array $outputs = [];
    private array $inputs = [];

    /** @param class-string<Model> $modelClass */
    public function register(string $model, string $modelClass, string $outputType, string ...$inputTypes): void
    {
        if ($model === '' || $outputType === '' || isset($this->models[$model])
            || !is_subclass_of($modelClass, Model::class)
            || array_intersect([$outputType, ...$inputTypes], [...array_keys($this->inputs), ...array_keys($this->outputs)])
            || count(array_unique([$outputType, ...$inputTypes])) !== count($inputTypes) + 1) {
            throw new \InvalidArgumentException('Invalid or duplicate custom field model registration.');
        }

        $this->models[$model] = ['class' => $modelClass, 'types' => [$outputType, ...$inputTypes]];
        $this->outputs[$outputType] = $model;
        foreach ($inputTypes as $type) {
            $this->inputs[$type] = $model;
        }
    }

    public function modelForOutput(string $type): ?string
    {
        return $this->outputs[$type] ?? null;
    }

    public function modelForInput(string $type): ?string
    {
        return $this->inputs[$type] ?? null;
    }

    public function modelClass(string $model): ?string
    {
        return $this->models[$model]['class'] ?? null;
    }

    public function types(string $model): array
    {
        return $this->models[$model]['types'] ?? [];
    }

    public function expandScreen(string $model, array $screen): array
    {
        $fields = [];
        $screen['blocks'] = $this->expandBlocks($model, $screen['blocks'], $fields);
        if ($fields !== []) {
            $screen['fields'] = ($screen['fields'] ?? []) + $fields;
        }
        return $screen;
    }

    private function expandBlocks(string $model, array $blocks, array &$fields): array
    {
        foreach ($blocks as &$block) {
            if (!empty($block['customFields']) && in_array($block['type'], ['form', 'view'], true)) {
                $fields = CustomField::screenFields($model, direct: true);
                $names = array_values(array_diff(array_keys($fields), $block['fields']));
                $block['fields'] = [...$block['fields'], ...$names];
                if ($names !== [] && isset($block['groups'])) {
                    $block['groups'][] = ['fields' => $names, 'fullWidth' => true];
                }
                unset($block['customFields']);
            }
            if (isset($block['blocks'])) {
                $block['blocks'] = $this->expandBlocks($model, $block['blocks'], $fields);
            }
            foreach ($block['items'] ?? [] as $key => $item) {
                $block['items'][$key]['blocks'] = $this->expandBlocks($model, $item['blocks'], $fields);
            }
        }
        return $blocks;
    }
}
