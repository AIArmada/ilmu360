<?php

declare(strict_types=1);

namespace App\Features\Ai\Api;

use Closure;

interface AiBudget
{
    public function decide(
        string $operation,
        ?string $provider,
        ?string $model,
        ?float $estimatedCostUsd,
        bool $actorIsPrivileged = false,
    ): AiBudgetDecision;

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function execute(
        string $operation,
        ?string $provider,
        ?string $model,
        ?float $estimatedCostUsd,
        Closure $callback,
        bool $actorIsPrivileged = false,
    ): mixed;
}
