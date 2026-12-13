<?php

declare(strict_types=1);

namespace App\Platform\Auth;

use App\Models\User;
use Closure;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Auth\Passwords\PasswordBroker;

final class LockedPasswordBroker extends PasswordBroker
{
    /** @param  array<string, mixed>  $credentials */
    public function sendResetLink(#[\SensitiveParameter] array $credentials, ?Closure $callback = null)
    {
        return $this->withinAccountLock($credentials, fn (): mixed => parent::sendResetLink($credentials, $callback));
    }

    /** @param  array<string, mixed>  $credentials */
    public function reset(#[\SensitiveParameter] array $credentials, Closure $callback)
    {
        return $this->withinAccountLock($credentials, fn (): mixed => parent::reset($credentials, $callback));
    }

    /** @param  array<string, mixed>  $credentials */
    private function withinAccountLock(array $credentials, Closure $work): mixed
    {
        $email = $credentials['email'] ?? null;

        if (! is_string($email) || $email === '') {
            return $work();
        }

        $connection = $this->tokens instanceof DatabaseTokenRepository
            ? $this->tokens->getConnection()
            : (new User)->getConnection();

        return $connection->transaction(function () use ($connection, $email, $work): mixed {
            $connection->statement('select pg_advisory_xact_lock(hashtextextended(?, 0))', [mb_strtolower($email)]);
            $connection->table((new User)->getTable())->where('email', $email)->lockForUpdate()->first();

            return $work();
        });
    }
}
