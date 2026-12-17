<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use Closure;
use Throwable;

/** @template TSelection of array<string, mixed> */
final class ScheduleSelectionResolution
{
    /** @var TSelection|null */
    private ?array $result = null;

    private ?Throwable $failure = null;

    /**
     * @param  Closure(): TSelection  $resolver
     */
    public function __construct(private readonly Closure $resolver) {}

    /**
     * @return TSelection
     */
    public function resolve(): array
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        if ($this->result !== null) {
            return $this->result;
        }

        try {
            return $this->result = ($this->resolver)();
        } catch (Throwable $exception) {
            $this->failure = $exception;

            throw $exception;
        }
    }
}
