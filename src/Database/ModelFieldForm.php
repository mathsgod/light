<?php

declare(strict_types=1);

namespace Light\Framework\Database;

use GraphQL\Error\UserError;
use JsonException;

/** Form metadata stays separate from the database column type. */
final class ModelFieldForm
{
    public static function decode(?string $json): array
    {
        return $json === null ? [] : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function normalize(string $json, array $column): array
    {
        try {
            $config = self::decode($json);
        } catch (JsonException | \TypeError) {
            throw new UserError('Enter valid field form settings.');
        }
        $input = $config['input'] ?? 'auto';
        $required = $config['required'] ?? false;
        $storage = DatabaseModelRecords::inputType($column);
        $inputs = match ($storage) {
            'integer' => ['auto', 'number', 'select', 'relation', 'checkbox'],
            'boolean' => ['auto', 'checkbox'],
            'decimal' => ['auto', 'number'],
            'text' => ['auto', 'text', 'textarea', 'select', 'relation'],
            'textarea' => ['auto', 'text', 'textarea', 'select'],
            default => ['auto'],
        };
        if (!in_array($input, $inputs, true) || !is_bool($required) || ($required && $storage === null)) {
            throw new UserError('The input or required setting is incompatible with this column.');
        }
        if ($input === 'relation') {
            return [
                'input' => $input, 'required' => $required, 'options' => [],
                'relation' => ModelRelation::normalize($config['relation'] ?? null, $storage),
            ];
        }
        if ($input !== 'select') {
            return ['input' => $input, 'required' => $required, 'options' => []];
        }
        $options = $config['options'] ?? [];
        if (!is_array($options) || !array_is_list($options) || $options === [] || count($options) > 100) {
            throw new UserError('Enter between 1 and 100 options for a select field.');
        }
        $normalized = [];
        $seen = [];
        foreach ($options as $option) {
            $raw = $option['value'] ?? null;
            $label = $option['label'] ?? null;
            if ((!is_string($raw) && !is_int($raw)) || !is_string($label)
                || trim($label) === '' || mb_strlen($label) > 128) {
                throw new UserError('Each option requires a value and label.');
            }
            $value = (string) $raw;
            if ($value === '' || mb_strlen($value) > 255
                || ($storage === 'integer' && !preg_match('/\\A(?:0|-?[1-9][0-9]{0,19})\\z/', $value))
                || ($storage === 'decimal' && !preg_match('/\\A-?[0-9]+(?:\\.[0-9]+)?\\z/', $value))
                || (($column['unsigned'] ?? false) && str_starts_with($value, '-'))
                || (!empty($column['length']) && mb_strlen($value) > (int) $column['length'])
                || isset($seen[$value])) {
                throw new UserError('Option values must be distinct and match the column type.');
            }
            $seen[$value] = true;
            $normalized[] = ['value' => $value, 'label' => trim($label)];
        }
        return ['input' => $input, 'required' => $required, 'options' => $normalized];
    }
}
