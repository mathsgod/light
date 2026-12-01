<?php

namespace Light\Framework\Model;

use Light\Db\Query;
use Laminas\Permissions\Rbac\Role as RbacRole;
use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\MagicField;
use TheCodingMachine\GraphQLite\Annotations\Type;

#[Type]
#[MagicField(name: "permission_id", outputType: "Int")]
#[MagicField(name: "value", outputType: "String")]
#[MagicField(name: "role", outputType: "String")]
class Permission extends \Light\Framework\Model
{
    #[Field]
    public function getUsername(): ?string
    {
        return $this->user_id === null ? null : User::Get($this->user_id)?->username;
    }

    protected function afterPersistence(bool $deleted): void
    {
        self::$container?->get(\Light\Framework\App::class)?->clearRbacUserAssignments();
        parent::afterPersistence($deleted);
    }
}

Permission::RegisterFilter('username', static function ($filter, Query $query): Query {
    $users = User::Query()->filters(['username' => $filter])->select('user_id');
    return $query->whereIn('user_id', $users);
});
