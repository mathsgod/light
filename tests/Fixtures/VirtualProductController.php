<?php

namespace Light\Framework\Tests\Fixtures;

use Light\Db\Query as RecordQuery;
use Light\Framework\GraphQL\ExplicitController;
use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Annotations\UseInputType;

final class VirtualProductController implements ExplicitController
{
    /**
     * @return VirtualProduct[]
     * @param ?mixed $filters
     */
    #[Query]
    public function virtualProducts($filters = null, ?string $sort = null): RecordQuery
    {
        return VirtualProduct::Query()->filters($filters)->sort($sort);
    }

    #[Query]
    public function virtualProduct(int $id): ?VirtualProduct
    {
        return VirtualProduct::Get($id);
    }

    #[Mutation]
    public function saveVirtualProduct(CustomerInput $data): bool
    {
        return true;
    }

    #[Mutation]
    public function editVirtualProduct(#[UseInputType(inputType: 'UpdateCustomerInput')] CustomerInput $data): bool
    {
        return true;
    }
}
