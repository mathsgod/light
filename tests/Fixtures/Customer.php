<?php

namespace Light\Framework\Tests\Fixtures;

use Light\Framework\Model;
use TheCodingMachine\GraphQLite\Annotations\MagicField;
use TheCodingMachine\GraphQLite\Annotations\Type;

#[Type]
#[MagicField(name: 'id', outputType: 'Int!')]
#[MagicField(name: 'first_name', outputType: 'String')]
#[MagicField(name: 'last_name', outputType: 'String')]
final class Customer extends Model
{
}
