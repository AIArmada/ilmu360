<?php

declare(strict_types=1);

namespace App\Features\Ai\Services;

use Closure;
use LogicException;

final class AiBudgetReservationContext
{
    private ?string $reservationId = null;

    public function current(): ?string
    {
        return $this->reservationId;
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function run(string $reservationId, Closure $callback): mixed
    {
        if ($this->reservationId !== null) {
            throw new LogicException('Nested AI budget reservations are not supported.');
        }

        $this->reservationId = $reservationId;

        try {
            return $callback();
        } finally {
            $this->reservationId = null;
        }
    }
}
