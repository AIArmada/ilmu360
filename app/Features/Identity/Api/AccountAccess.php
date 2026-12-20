<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

interface AccountAccess
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): AccountProfile;

    public function findByEmail(string $email): ?AccountProfile;

    public function authenticate(string $login, string $password, string $deviceName): AccountSession;

    public function issueToken(string $accountId, string $deviceName): string;

    public function dispatchRegistered(string $accountId): void;

    public function revokeCurrentToken(string $accountId, int|string|null $accessTokenId): void;

    public function markEmailVerified(string $accountId): void;

    public function sendEmailVerification(string $accountId): void;

    /**
     * Persist the reset password and completion Signal before caller-owned token and event effects.
     */
    public function persistResetPassword(string $accountId, string $password): void;

    public function resetPassword(string $accountId, string $password): void;
}
