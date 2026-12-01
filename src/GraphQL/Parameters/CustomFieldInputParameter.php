<?php

declare(strict_types=1);

namespace Light\Framework\GraphQL\Parameters;

use GraphQL\Type\Definition\InputType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Light\Framework\Model\CustomField;
use TheCodingMachine\GraphQLite\Parameters\InputTypeParameterInterface;

final readonly class CustomFieldInputParameter implements InputTypeParameterInterface
{
    public function __construct(private InputTypeParameterInterface $parameter, private string $model, private string $modelClass)
    {
    }

    public function resolve(?object $source, array $args, mixed $context, ResolveInfo $info): object
    {
        $data = $this->parameter->resolve($source, $args, $context, $info);
        $values = $args[$this->getName()] ?? [];
        $fields = array_intersect_key($values, array_flip(CustomField::physicalFieldNames($this->model)));
        CustomField::rememberInput($data, $this->model, $this->modelClass, $fields);
        return $data;
    }

    public function getType(): InputType&Type
    {
        return $this->parameter->getType();
    }

    public function hasDefaultValue(): bool
    {
        return $this->parameter->hasDefaultValue();
    }

    public function getDefaultValue(): mixed
    {
        return $this->parameter->getDefaultValue();
    }

    public function getName(): string
    {
        return $this->parameter->getName();
    }

    public function getDescription(): string
    {
        return $this->parameter->getDescription();
    }
}
