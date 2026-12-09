<?php

declare(strict_types=1);

namespace Light\Framework\Controller;

use Light\Framework\App;
use Light\Framework\Database\Sql;
use Light\Framework\Model\User;
use Light\Framework\Screen\PageView;
use TheCodingMachine\GraphQLite\Annotations\{Autowire, InjectUser, Logged, Mutation, Query, Right};

final class PageViewController
{
    #[Query(outputType: 'mixed')]
    #[Logged]
    #[Right('page_definition.manage')]
    public function pageViews(): array
    {
        return PageView::all();
    }

    #[Mutation]
    #[Logged]
    #[Right('page_definition.manage')]
    public function savePageView(string $title, string $routePattern, string $permission, string $status, string $definition, ?int $id = null): bool
    {
        return PageView::save($id, $title, $routePattern, $permission, $status, $definition);
    }

    #[Mutation]
    #[Logged]
    #[Right('page_definition.manage')]
    public function deletePageView(int $id): bool
    {
        return Sql::execute('DELETE FROM PageView WHERE page_view_id = ?', [$id]) > 0;
    }

    #[Query(outputType: 'mixed')]
    #[Logged]
    public function resolveBuiltPage(string $path, #[InjectUser] User $user, #[Autowire] App $app): array
    {
        $result = PageView::resolve($path, fn (string $right): bool => $user->isGranted($app, $right));
        return ['found' => $result['found'], 'page' => $result['page'] ?? null];
    }

    #[Query(outputType: 'mixed')]
    #[Logged]
    #[Right('page_definition.manage')]
    public function pageViewTableOptions(#[InjectUser] User $user, #[Autowire] App $app): array
    {
        return PageView::tableOptions(fn (string $right): bool => $user->isGranted($app, $right));
    }

    #[Query(outputType: 'mixed')]
    #[Logged]
    #[Right('page_definition.manage')]
    public function pageViewFormFields(string $routePattern, #[InjectUser] User $user, #[Autowire] App $app): array
    {
        return PageView::formFields($routePattern, fn (string $right): bool => $user->isGranted($app, $right));
    }

    #[Query(outputType: 'mixed')]
    #[Logged]
    #[Right('page_definition.manage')]
    public function pageViewRecordFields(string $routePattern, #[InjectUser] User $user, #[Autowire] App $app): array
    {
        return PageView::recordFields($routePattern, fn (string $right): bool => $user->isGranted($app, $right));
    }

    #[Query(outputType: 'mixed')]
    #[Logged]
    #[Right('page_definition.manage')]
    public function pageViewRelations(string $routePattern, #[InjectUser] User $user, #[Autowire] App $app): array
    {
        return PageView::relationOptions($routePattern, fn (string $right): bool => $user->isGranted($app, $right));
    }

    #[Query(outputType: 'mixed')]
    #[Logged]
    #[Right('page_definition.manage')]
    public function previewPageView(string $title, string $routePattern, string $recordId, string $definition,
        #[InjectUser] User $user, #[Autowire] App $app): ?array
    {
        $allowed = fn (string $right): bool => $user->isGranted($app, $right);
        $result = PageView::preview($title, $routePattern, $recordId, $definition, $allowed);
        return $result['page'] ?? null;
    }
}
