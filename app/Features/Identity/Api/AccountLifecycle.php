<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

interface AccountLifecycle
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public function snapshot(string $accountId): array;

    public function detach(string $accountId): void;

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function restore(string $accountId, array $snapshot): void;

    public function afterRestore(string $accountId): void;
}
