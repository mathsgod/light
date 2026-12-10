<?php

declare(strict_types=1);

namespace Light\Framework\GraphQL;

use GraphQL\Error\UserError;
use GraphQL\Type\Definition\NamedType;
use GraphQL\Type\Definition\OutputType;
use GraphQL\Type\Definition\Type;
use Light\Framework\App;
use Light\Framework\Model;
use Light\Framework\Model\CustomField;
use TheCodingMachine\GraphQLite\Mappers\CannotMapTypeException;
use TheCodingMachine\GraphQLite\Mappers\TypeMapperInterface;
use TheCodingMachine\GraphQLite\Types\MutableInterface;
use TheCodingMachine\GraphQLite\Types\MutableObjectType;
use TheCodingMachine\GraphQLite\Types\ResolvableMutableInputInterface;

final class CustomFieldTypeMapper implements TypeMapperInterface
{
    public function __construct(private readonly CustomFieldRegistry $registry, private readonly ?App $app = null)
    {
    }

    public function canMapClassToType(string $className): bool
    {
        return false;
    }

    public function mapClassToType(string $className, ?OutputType $subType): MutableInterface
    {
        throw CannotMapTypeException::createForType($className);
    }

    public function canMapNameToType(string $typeName): bool
    {
        return false;
    }

    public function mapNameToType(string $typeName): Type&NamedType
    {
        throw CannotMapTypeException::createForName($typeName);
    }

    public function getSupportedClasses(): array
    {
        return [];
    }

    public function canMapClassToInputType(string $className): bool
    {
        return false;
    }

    public function mapClassToInputType(string $className): ResolvableMutableInputInterface
    {
        throw CannotMapTypeException::createForInputType($className);
    }

    public function canExtendTypeForClass(string $className, MutableInterface $type): bool
    {
        return $this->canExtendTypeForName($type->name, $type);
    }

    public function extendTypeForClass(string $className, MutableInterface $type): void
    {
        $this->extendTypeForName($type->name, $type);
    }

    public function canExtendTypeForName(string $typeName, MutableInterface $type): bool
    {
        return $this->registry->modelForOutput($typeName) !== null;
    }

    public function extendTypeForName(string $typeName, MutableInterface $type): void
    {
        $model = $this->registry->modelForOutput($typeName);
        if ($this->registry->usesCustomFields($model)) {
            $type->addFields(function () use ($model): array {
                $fields = [];
                foreach (CustomField::physicalFieldNames($model) as $name) {
                    $fields[$name] = [
                        'type' => Type::string(),
                        'resolve' => static fn (object $record): ?string => $record->{$name} ?? null,
                    ];
                }
                foreach ($this->registry->virtualFields($model) as $name => [$definition]) {
                    $fields[$name] = $this->virtualField($name, $definition->output_type);
                }
                return $fields;
            });
        }
        if ($type instanceof MutableObjectType) {
            $type->addFields(function () use ($model, $type): array {
                $definitions = $this->registry->modelDefinitionFields($model);
                if ($definitions === []) {
                    return [];
                }
                // GraphQLite has already loaded the code fields and earlier extensions.
                $definitions = array_diff_key($definitions, array_fill_keys($type->getFieldNames(), true));
                $this->registry->activateModelDefinitionFields($model, $definitions);
                $fields = [];
                foreach ($definitions as $name => $field) {
                    $fields[$name] = $this->virtualField($name, $field['output'], $field['permission']);
                }
                return $fields;
            });
        }
    }

    private function virtualField(string $name, string $output, string $permission = ''): array
    {
        return [
            'type' => match ($output) {
                'integer' => Type::int(),
                'float' => Type::float(),
                'boolean' => Type::boolean(),
                default => Type::string(),
            },
            'resolve' => function (Model $record) use ($name, $output, $permission): mixed {
                if ($permission !== '' && !$this->app?->isAllowedForCurrentRequest($permission)) {
                    throw new UserError('Access denied.');
                }
                $value = $record->getVirtualValue($name);
                return $value === null ? null : match ($output) {
                    'integer' => (int) $value,
                    'float' => (float) $value,
                    'boolean' => (bool) $value,
                    default => (string) $value,
                };
            },
        ];
    }

    public function canDecorateInputTypeForName(string $typeName, ResolvableMutableInputInterface $type): bool
    {
        return $this->registry->modelForInput($typeName) !== null;
    }

    public function decorateInputTypeForName(string $typeName, ResolvableMutableInputInterface $type): void
    {
        $model = $this->registry->modelForInput($typeName);
        $type->addFields(static fn (): array => array_fill_keys(CustomField::physicalFieldNames($model), Type::string()));
    }
}
