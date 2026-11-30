<?php

namespace Light\Framework\Auth;

use Light\Framework\Database\Sql;
use Light\Framework\Model\UserRole;
use Light\Rbac\Rbac;
use Light\Rbac\User;

/** Loads user assignments on demand while keeping the framework's Rbac service API. */
final class DatabaseRbac extends Rbac
{
    private bool $hasDirectUserPermissions = false;

    /** @var array<int, list<string>> */
    private array $userRoles = [];

    /** @var array<int, true> */
    private array $loadedUsers = [];

    public function loadSharedAssignments(): void
    {
        $this->clearUserAssignments();
        // Some deployments extend the Permission table with direct user grants.
        $this->hasDirectUserPermissions = in_array('user_id', array_column(Sql::columns('Permission'), 'name'), true);

        foreach (Sql::rows('SELECT `role`, `value` FROM `Permission` WHERE OCTET_LENGTH(`role`) > 0') as $row) {
            if ($row['role']) {
                $this->addRole($row['role'])->addPermission($row['value']);
            }
        }

        // A role can exist solely through a user assignment. Preserve exact role names.
        foreach (Sql::rows('SELECT CAST(`role` AS BINARY) AS `role_name` FROM `UserRole` GROUP BY `role_name` ORDER BY MIN(`user_role_id`)') as $row) {
            $this->registerAssignedRole($row['role_name']);
        }
    }

    private function registerAssignedRole(string $role): void
    {
        $this->addRole($role)->addPermission('#' . strtolower($role));
    }

    /** @return list<string> */
    public function getUserRoleNames(int $userId): array
    {
        return $this->userRoles[$userId] ??= UserRole::roleNamesForUser($userId);
    }

    public function getUser(string $name): ?User
    {
        $userId = (int) $name;
        if ((string) $userId !== $name || isset($this->loadedUsers[$userId])) {
            return parent::getUser($name);
        }

        $existing = parent::getUser($name);
        if ($existing !== null) {
            return $existing;
        }

        $roles = $this->getUserRoleNames($userId);
        $permissions = $this->hasDirectUserPermissions && $userId !== 0
            ? array_column(Sql::rows('SELECT `value` FROM `Permission` WHERE `user_id` = ?', [$userId]), 'value')
            : [];
        $this->loadUser($userId, $roles, $permissions);

        return parent::getUser($name);
    }

    public function hasUser(string $name): bool
    {
        return $this->getUser($name) !== null;
    }

    /** @return User[] */
    public function getUsers(): array
    {
        // Full enumeration is reserved for callers explicitly requesting all users.
        $roles = [];
        $permissions = [];
        if ($this->hasDirectUserPermissions) {
            foreach (Sql::rows('SELECT `user_id`, `value` FROM `Permission` WHERE `user_id` <> 0') as $row) {
                $permissions[$row['user_id']][] = $row['value'];
            }
        }
        foreach (Sql::rows('SELECT `user_id`, `role` FROM `UserRole`') as $row) {
            $roles[$row['user_id']][] = $row['role'];
        }

        foreach ($permissions + $roles as $userId => $_) {
            if (!isset($this->loadedUsers[$userId]) && parent::getUser((string) $userId) === null) {
                $this->loadUser($userId, $this->userRoles[$userId] ?? $roles[$userId] ?? [], $permissions[$userId] ?? []);
            }
        }

        return parent::getUsers();
    }

    /** @return string[] */
    public function getPermissions(): array
    {
        $this->getUsers();
        return parent::getPermissions();
    }

    /** @param list<string> $roles @param list<string> $permissions */
    private function loadUser(int $userId, array $roles, array $permissions): void
    {
        if ($roles !== [] || $permissions !== []) {
            foreach (array_unique($roles) as $role) {
                if (!$this->getRole($role)?->hasPermission('#' . strtolower($role))) {
                    $this->registerAssignedRole($role);
                }
            }

            $user = parent::addUser((string) $userId, $roles);
            foreach ($permissions as $permission) {
                $user->addPermission($permission);
            }
        }

        $this->userRoles[$userId] = $roles;
        $this->loadedUsers[$userId] = true;
    }

    public function clearUserAssignments(): void
    {
        foreach ($this->loadedUsers as $userId => $_) {
            parent::removeUser((string) $userId);
        }
        $this->loadedUsers = [];
        $this->userRoles = [];
    }
}
