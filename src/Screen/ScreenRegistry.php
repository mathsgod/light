<?php

namespace Light\Framework\Screen;

use GraphQL\Error\UserError;
use Light\Framework\App;
use Light\Framework\Model\User;

final class ScreenRegistry
{
    /** @var array<string, ScreenProvider> */
    private array $providers = [];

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
        if (!$user->isGranted($app, $definition['permission'])) {
            throw new UserError('Access denied.');
        }

        unset($definition['permission']);
        return ['schemaVersion' => 1, ...$definition];
    }
}
