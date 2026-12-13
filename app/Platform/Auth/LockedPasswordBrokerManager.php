<?php

declare(strict_types=1);

namespace App\Platform\Auth;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Passwords\PasswordBrokerManager;
use InvalidArgumentException;
use LogicException;

final class LockedPasswordBrokerManager extends PasswordBrokerManager
{
    protected function resolve($name)
    {
        $config = $this->getConfig($name);

        if (is_null($config)) {
            throw new InvalidArgumentException("Password resetter [{$name}] is not defined.");
        }

        $userProvider = $this->app->make(AuthManager::class)->createUserProvider($config['provider'] ?? null);

        if ($userProvider === null) {
            throw new LogicException('Password user provider is not configured.');
        }

        return new LockedPasswordBroker(
            $this->createTokenRepository($config),
            $userProvider,
            $this->app->bound('events') ? $this->app->make('events') : null,
            timeboxDuration: (int) config('auth.timebox_duration', 200000),
        );
    }
}
