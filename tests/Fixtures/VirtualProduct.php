<?php

namespace Light\Framework\Tests\Fixtures;

use Light\Framework\Model;
use TheCodingMachine\GraphQLite\Annotations\MagicField;
use TheCodingMachine\GraphQLite\Annotations\Type;

#[Type]
#[MagicField(name: 'id', outputType: 'Int!')]
#[MagicField(name: 'name', outputType: 'String')]
final class VirtualProduct extends Model
{
    protected static function queryFilterDefinitions(): array
    {
        return ['visible' => \Light\Linq\Expr::eq(\Light\Linq\Expr::field('visible'), 1)];
    }
}
