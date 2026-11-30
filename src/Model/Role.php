<?php

namespace Light\Framework\Model;

use Light\Framework\App;
use Light\Rbac\Role as RbacRole;
use TheCodingMachine\GraphQLite\Annotations\Autowire;
use TheCodingMachine\GraphQLite\Annotations\FailWith;
use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\InjectUser;
use TheCodingMachine\GraphQLite\Annotations\MagicField;
use TheCodingMachine\GraphQLite\Annotations\Right;
use TheCodingMachine\GraphQLite\Annotations\Type;

#[Type]
class Role extends \Light\Db\Model
{


    /**
     * @var RbacRole
     */
    protected $_role;


    #[Field]
    /**
     * @return User[]
     */
    #[Right('role.getUser')]
    public function getUser(): array
    {
        $name = $this->getName();

        $user_ids = UserRole::Query(["role" => $name])->asEnumerable()->select(function ($ur) {
            return $ur->user_id;
        })->toArray();

        $q = User::Query();
        $q = $q->where(["user_id" => $user_ids]);
        return $q->toArray();
    }


    #[Field]
    public function canDelete(#[InjectUser] ?User $by): bool
    {
        if ($this->getName() == "Administrators") return false;
        if ($this->getName() == "Users") return false;
        if ($this->getName() == "Power Users") return false;
        if ($this->getName() == "Everyone") return false;
        return true;
    }

    #[Field]
    public function canUpdate(#[InjectUser] ?User $by): bool
    {
        if ($this->getName() == "Administrators") return false;
        if ($this->getName() == "Users") return false;
        if ($this->getName() == "Power Users") return false;
        if ($this->getName() == "Everyone") return false;
        return true;
    }



    public function setRole(RbacRole $role)
    {
        $this->_role = $role;
    }

    public static function LoadByRole(RbacRole $role)
    {
        $r = new Role();
        $r->setRole($role);
        return $r;
    }

    #[Field]
    public function getName(): string
    {
        return $this->_role->getName();
    }

    #[Field]
    /**
     * @return Role[]
     */
    public function getParents(): array
    {
        $ps = [];
        foreach ($this->_role->getParents() as $p) {
            $ps[] = Role::LoadByRole($p);
        }
        return $ps;
    }

    #[Field]
    /**
     * @return string[]
     */
    public function getChildren(): array
    {
        $cs = [];
        foreach ($this->_role->getChildren() as $c) {
            $cs[] = $c->getName();
        }
        return $cs;
    }

    #[Field]
    /**
     * @return string[]
     */
    public function getPermissions(bool $children = true): array
    {
        return $this->_role->getPermissions($children);
    }

    #[Field]
    /** @return string[] */
    public function getConfiguredPermissions(#[Autowire] App $app, bool $children = true): array
    {
        if (!$children) {
            return $app->getConfiguredRolePermissions($this->getName());
        }

        $roles = [$this->_role];
        $visited = [];
        $permissions = [];
        while ($role = array_pop($roles)) {
            $name = $role->getName();
            if (isset($visited[$name])) {
                continue;
            }
            $visited[$name] = true;
            $permissions = [...$permissions, ...$app->getConfiguredRolePermissions($name)];
            array_push($roles, ...$role->getChildren());
        }

        return array_values(array_unique($permissions));
    }

    #[Field]
    /** @return string[] */
    public function getInheritedPermissions(): array
    {
        $permissions = [];
        foreach ($this->_role->getChildren() as $child) {
            $permissions = [...$permissions, ...$child->getPermissions()];
        }

        return array_values(array_unique($permissions));
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->getPermissions());
    }

    public function is(string $role): bool
    {
        if ($this->getName() == $role) return true;
        foreach ($this->getParents() as $p) {
            if ($p->is($role)) return true;
        }
        return false;
    }
}
