<?php

namespace Light\Framework\Model;

use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\MagicField;
use TheCodingMachine\GraphQLite\Annotations\Type;

#[Type]
#[MagicField(name: "user_role_id", outputType: "Int!")]
#[MagicField(name: "user_id", outputType: "Int!")]
#[MagicField(name: "role", outputType: "String")]
class UserRole extends \Light\Framework\Model
{

    
    /** @return list<string> */
    public static function roleNamesForUser(int $userId): array
    {
        return self::Query(['user_id' => $userId])->select('role')->toArray();
    }

    protected function afterPersistence(bool $deleted): void
    {
        self::$container?->get(\Light\Framework\App::class)?->clearRbacUserAssignments();
        parent::afterPersistence($deleted);
    }
}
