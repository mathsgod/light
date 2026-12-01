<?php

namespace Light\Framework\Tests\Fixtures;

use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\Input;
use TheCodingMachine\GraphQLite\Undefined;

#[Input(name: 'CreateCustomerInput', default: true)]
#[Input(name: 'UpdateCustomerInput')]
final class CustomerInput
{
    #[Field]
    public string|Undefined $first_name = Undefined::VALUE;

    #[Field]
    public string|Undefined $last_name = Undefined::VALUE;
}
