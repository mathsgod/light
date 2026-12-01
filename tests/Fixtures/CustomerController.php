<?php

namespace Light\Framework\Tests\Fixtures;

use Light\Framework\GraphQL\ExplicitController;
use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Annotations\UseInputType;

final class CustomerController implements ExplicitController
{
    #[Mutation]
    public function addCustomer(CustomerInput $data): int
    {
        $customer = Customer::Create($data);
        $customer->save();
        return $customer->id;
    }

    #[Mutation]
    public function updateCustomer(int $id, #[UseInputType(inputType: 'UpdateCustomerInput')] CustomerInput $data): bool
    {
        $customer = Customer::Get($id);
        $customer->bind($data)->save();
        return true;
    }

    #[Query]
    public function customer(int $id): ?Customer
    {
        return Customer::Get($id);
    }
}
