<?php

declare(strict_types=1);

namespace App\Shared\Auth;

use Illuminate\Database\Connection;
use LogicException;

final class AccountEmailLock
{
    public static function normalize(mixed $email): ?string
    {
        if (! is_string($email) || trim($email) === '') {
            return null;
        }

        return mb_strtolower(trim($email));
    }

    public static function acquire(Connection $connection, ?string $email): void
    {
        if ($email === null) {
            return;
        }

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Account email locking requires a transaction.');
        }

        $connection->statement('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$email]);
    }
}
