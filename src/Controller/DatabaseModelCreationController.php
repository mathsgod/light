<?php

declare(strict_types=1);

namespace Light\Framework\Controller;

use Light\Framework\App;
use Light\Framework\Database\DatabaseModelRecords;
use Light\Framework\Model\User;
use TheCodingMachine\GraphQLite\Annotations\{Autowire, InjectUser, Logged, Mutation, Query};

final class DatabaseModelCreationController
{
    #[Query(outputType: 'mixed')]
    #[Logged]
    public function databaseModelRecord(string $model, string $id, #[InjectUser] User $user, #[Autowire] App $app): ?array
    {
        return DatabaseModelRecords::view($model, $id, fn (string $right): bool => $user->isGranted($app, $right));
    }

    #[Query(outputType: 'mixed')]
    #[Logged]
    public function modelCreationForm(string $model, #[InjectUser] User $user, #[Autowire] App $app): ?array
    {
        $form = DatabaseModelRecords::form($model, fn (string $right): bool => $user->isGranted($app, $right));
        return $form === null ? null : array_values($form['fields']);
    }

    /** @param mixed $data */
    #[Mutation]
    #[Logged]
    public function createDatabaseModelRecord(string $model, $data, #[InjectUser] User $user, #[Autowire] App $app): bool
    {
        DatabaseModelRecords::insert($model, $data, fn (string $right): bool => $user->isGranted($app, $right));
        return true;
    }

    #[Query(outputType: 'mixed')]
    #[Logged]
    public function modelUpdateForm(string $model, string $id, #[InjectUser] User $user, #[Autowire] App $app): ?array
    {
        return DatabaseModelRecords::editForm($model, $id, fn (string $right): bool => $user->isGranted($app, $right));
    }

    /** @param mixed $data */
    #[Mutation]
    #[Logged]
    public function updateDatabaseModelRecord(string $model, string $id, $data, #[InjectUser] User $user, #[Autowire] App $app): bool
    {
        return DatabaseModelRecords::update($model, $id, $data, fn (string $right): bool => $user->isGranted($app, $right));
    }

    #[Mutation]
    #[Logged]
    public function deleteDatabaseModelRecord(string $model, string $id, #[InjectUser] User $user, #[Autowire] App $app): bool
    {
        return DatabaseModelRecords::delete($model, $id, fn (string $right): bool => $user->isGranted($app, $right));
    }

}
