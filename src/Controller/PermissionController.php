<?php

namespace Light\Framework\Controller;

use Light\Framework\App;
use Light\Framework\Model\Permission;
use Light\Framework\Model\User;
use TheCodingMachine\GraphQLite\Annotations\Autowire;
use TheCodingMachine\GraphQLite\Annotations\InjectUser;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Right;
use TheCodingMachine\GraphQLite\Annotations\Logged;


class PermissionController
{

    #[Query]
    /**
     * @param string[] $rights
     * @return string[]
     * @deprecated use my { grantedRights }
     */
    public function granted(#[Autowire] App $app, #[InjectUser] ?User $user, array $rights): array
    {
        if (!$user) {
            return [];
        }

        $data = [];
        foreach ($rights as $right) {
            if ($user->isGranted($app, $right)) {
                $data[] = $right;
            }
        }
        return $data;
    }


    #[Query()]
    #[Logged]
    #[Right("permission.all")]
    /**
     * @return string[]
     * @deprecated use app { permissions }
     */
    public function allPermission(#[Autowire] App $app): array
    {
        return $app->getPermissions();
    }

    #[Query]
    #[Logged]
    /**
     * @return \Light\Framework\Model\Permission[]
     * @param ?mixed $filters
     * @deprecated use { app { permissions }}
     */
    #[Right("permission.list")]
    public function listPermission(#[InjectUser] \Light\Framework\Model\User $user, $filters = null,  ?string $sort = ''): \Light\Db\Query
    {
        return Permission::Query()->filters($filters)->sort($sort);
    }


    #[Mutation]
    #[Right("role.permission.add")]
    public function addPermission(string $role, string $value): bool
    {
        $permission = Permission::Create([
            'role' => $role,
            'value' => $value
        ]);
        $permission->save();
        return true;
    }

    #[Mutation]
    #[Right("role.permission.add")]
    /**
     * @param string[] $roles
     */
    public function addPermissionRoles(string $value, array $roles): bool
    {
        foreach ($roles as $role) {
            $permission = Permission::Create([
                'role' => $role,
                'value' => $value
            ]);
            $permission->save();
        }

        return true;
    }

    #[Mutation]
    #[Right("role.permission.remove")]
    public function removePermission(string $role, string $value): bool
    {
        if ($permission = Permission::Get([
            'role' => $role,
            'value' => $value
        ])) {
            $permission->delete();
        }

        return true;
    }

    #[Mutation]
    #[Logged]
    #[Right("user.permission.add")]
    public function addUserPermission(int $user_id, string $value): bool
    {
        if ($user_id <= 0 || trim($value) === '' || mb_strlen($value) > 100 || !User::Get($user_id)) {
            return false;
        }

        $grant = ['user_id' => $user_id, 'value' => $value];
        if (!Permission::Get($grant)) {
            Permission::Create($grant)->save();
        }

        return true;
    }

    #[Mutation]
    #[Logged]
    #[Right("user.permission.remove")]
    public function removeUserPermission(int $user_id, string $value): bool
    {
        if ($user_id <= 0) {
            return false;
        }

        foreach (Permission::Query(['user_id' => $user_id, 'value' => $value]) as $permission) {
            $permission->delete();
        }

        return true;
    }

    #[Mutation]
    #[Right("permission.delete")]
    public function deletePermission(int $id): bool
    {
        if ($permission = Permission::Get($id)) {
            $permission->delete();
        }

        return true;
    }
}
