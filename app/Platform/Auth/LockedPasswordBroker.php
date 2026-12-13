<?php

declare(strict_types=1);

namespace App\Platform\Auth;

use App\Models\User;
use App\Shared\Auth\AccountEmailLock;
use Closure;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Connection;
use Illuminate\Support\Timebox;
use LogicException;

final class LockedPasswordBroker extends PasswordBroker
{
    /** @param  array<string, mixed>  $credentials */
    public function sendResetLink(#[\SensitiveParameter] array $credentials, ?Closure $callback = null)
    {
        return $this->timebox->dontReturnEarly()->call(function () use ($credentials, $callback): mixed {
            $connection = $this->connection();
            $result = $this->withinAccountLock($credentials, function (array $canonical, User $locked) use ($connection, $callback): string|array {
                $user = $this->getUser($canonical);

                if (! $user instanceof User || ! $user->is($locked)) {
                    return static::INVALID_USER;
                }

                if ($this->tokens->recentlyCreatedToken($user)) {
                    return static::RESET_THROTTLED;
                }

                $token = $this->tokens->create($user);

                if ($callback !== null) {
                    return [$user, $token];
                }

                $connection->afterCommit(function () use ($user, $token): void {
                    $user->sendPasswordResetNotification($token);
                    $this->events?->dispatch(new PasswordResetLinkSent($user));
                });

                return static::RESET_LINK_SENT;
            });

            if (is_array($result) && $callback !== null) {
                return $callback($result[0], $result[1]) ?? static::RESET_LINK_SENT;
            }

            return $result;
        }, $this->timeboxDuration);
    }

    /** @param  array<string, mixed>  $credentials */
    public function reset(#[\SensitiveParameter] array $credentials, Closure $callback)
    {
        return $this->timebox->dontReturnEarly()->call(function (Timebox $timebox) use ($credentials, $callback): mixed {
            $status = $this->withinAccountLock($credentials, function (array $canonical, User $locked) use ($callback): string {
                $user = $this->validateReset($canonical);

                if (is_string($user)) {
                    return $user;
                }

                if (! $user instanceof User || ! $user->is($locked)) {
                    return static::INVALID_USER;
                }

                $callback($user, $canonical['password']);
                $this->tokens->delete($user);

                return static::PASSWORD_RESET;
            });

            if ($status === static::PASSWORD_RESET) {
                $timebox->returnEarly();
            }

            return $status;
        }, $this->timeboxDuration);
    }

    public function deleteToken(CanResetPassword $user)
    {
        $this->connection();

        parent::deleteToken($user);
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @param  Closure(array<string, mixed>, User): mixed  $work
     */
    private function withinAccountLock(array $credentials, Closure $work): mixed
    {
        $email = AccountEmailLock::normalize($credentials['email'] ?? null);

        if ($email === null) {
            return static::INVALID_USER;
        }

        $connection = $this->connection();

        return $connection->transaction(function () use ($connection, $email, $credentials, $work): mixed {
            AccountEmailLock::acquire($connection, $email);

            $matches = User::query()
                ->whereRaw('lower(trim(email)) = ?', [$email])
                ->orderBy('id')
                ->limit(2)
                ->lockForUpdate()
                ->get();

            $user = $matches->first();

            if ($matches->count() !== 1 || ! $user instanceof User || ! is_string($user->email)) {
                return static::INVALID_USER;
            }

            return $work([...$credentials, 'email' => $user->email], $user);
        });
    }

    private function connection(): Connection
    {
        $connection = (new User)->getConnection();

        if (! $this->tokens instanceof DatabaseTokenRepository || $this->tokens->getConnection() !== $connection) {
            throw new LogicException('Password reset tokens must use the account database connection.');
        }

        return $connection;
    }
}
