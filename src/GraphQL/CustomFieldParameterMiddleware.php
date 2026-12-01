<?php

declare(strict_types=1);

namespace Light\Framework\GraphQL;

use GraphQL\Type\Definition\NonNull;
use Light\Framework\GraphQL\Parameters\CustomFieldInputParameter;
use phpDocumentor\Reflection\DocBlock;
use phpDocumentor\Reflection\Type;
use ReflectionParameter;
use TheCodingMachine\GraphQLite\Annotations\ParameterAnnotations;
use TheCodingMachine\GraphQLite\Mappers\Parameters\ParameterHandlerInterface;
use TheCodingMachine\GraphQLite\Mappers\Parameters\ParameterMiddlewareInterface;
use TheCodingMachine\GraphQLite\Parameters\InputTypeParameterInterface;
use TheCodingMachine\GraphQLite\Parameters\ParameterInterface;

final class CustomFieldParameterMiddleware implements ParameterMiddlewareInterface
{
    public function __construct(private readonly CustomFieldRegistry $registry)
    {
    }

    public function mapParameter(ReflectionParameter $parameter, DocBlock $docBlock, ?Type $paramTagType, ParameterAnnotations $parameterAnnotations, ParameterHandlerInterface $next): ParameterInterface
    {
        $mapped = $next->mapParameter($parameter, $docBlock, $paramTagType, $parameterAnnotations);
        if ($mapped instanceof InputTypeParameterInterface) {
            $type = $mapped->getType();
            if ($type instanceof NonNull) {
                $type = $type->getWrappedType();
            }
            $model = $this->registry->modelForInput($type->name ?? '');
            if ($model !== null) {
                return new CustomFieldInputParameter($mapped, $model, $this->registry->modelClass($model));
            }
        }
        return $mapped;
    }
}
