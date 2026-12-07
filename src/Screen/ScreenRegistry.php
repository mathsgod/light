<?php

namespace Light\Framework\Screen;

use GraphQL\Error\UserError;
use Light\Framework\App;
use Light\Framework\GraphQL\DatabaseModelSchema;
use Light\Framework\Model\User;

final class ScreenRegistry
{
    /** @var array<string, ScreenProvider> */
    private array $providers = [];
    /** @var array<string, array{title: string, model: string, mode: string, dataSource: array{kind: 'collection'|'record', path: non-empty-list<string>}, permission: string}> */
    private array $routes = [];
    /** @var array<string, true> */
    private array $routePrefixes = [];

    public function registerRoutePrefix(string $prefix): void
    {
        if (!preg_match('~^/[A-Za-z][A-Za-z0-9]*(?:-[A-Za-z0-9]+)*$~D', $prefix)
            || in_array(strtolower($prefix), ['/api', '/login'], true)) {
            throw new \InvalidArgumentException("Invalid managed route prefix: {$prefix}");
        }

        $this->routePrefixes[$prefix] = true;
    }

    /** @param array{kind: 'collection'|'record', path: non-empty-list<string>} $dataSource */
    public function registerRoute(string $path, string $title, string $model, string $mode, array $dataSource, string $permission): void
    {
        $path = rtrim($path, '/');
        $prefix = '/' . (explode('/', $path)[1] ?? '');
        if (!isset($this->routePrefixes[$prefix])
            || !preg_match('~^/[A-Za-z][A-Za-z0-9]*(?:-[A-Za-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*)*$~D', $path)
            || isset($this->routes[$path])) {
            throw new \InvalidArgumentException("Invalid or duplicate screen route: {$path}");
        }

        $this->routes[$path] = compact('title', 'model', 'mode', 'dataSource', 'permission');
    }

    public function resolveRoute(string $path, App $app, User $user): ?array
    {
        $route = $this->routes[rtrim($path, '/')] ?? null;
        if ($route === null) {
            return DatabaseModelSchema::screenRoute(
                $path,
                $app->getSchemaFactory()->createSchema(...),
                fn (string $permission): bool => $user->isGranted($app, $permission),
            );
        }
        if (!$user->isGranted($app, $route['permission'])) {
            return null;
        }

        return [
            'title' => $route['title'],
            'dataSource' => $route['dataSource'],
            'screen' => $this->resolve($route['model'], $route['mode'], $app, $user),
        ];
    }

    public function register(ScreenProvider $provider): void
    {
        $model = $provider->model();
        if (isset($this->providers[$model])) {
            throw new \LogicException("Screen provider already registered for {$model}.");
        }
        $this->providers[$model] = $provider;
    }

    public function resolve(string $model, string $mode, App $app, User $user): array
    {
        $definition = ($this->providers[$model] ?? null)?->screen($mode);
        if ($definition === null) {
            throw new UserError('Unknown model screen.');
        }
        if ($definition['permission'] !== null && !$user->isGranted($app, $definition['permission'])) {
            throw new UserError('Access denied.');
        }

        unset($definition['permission']);
        $customFields = $app->getCustomFieldRegistry();
        if ($customFields->modelClass($model) !== null) {
            $definition = $customFields->expandScreen($model, $definition);
        }
        return ['schemaVersion' => 1, ...$definition];
    }
}
