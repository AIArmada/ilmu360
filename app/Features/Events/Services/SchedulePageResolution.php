<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use Closure;
use Throwable;

final class SchedulePageResolution
{
    /** @var array{rows: list<array{event_id: string, occurrence_id: string, distance_km?: float}>, total: int, valid_until: ?int}|null */
    private ?array $result = null;

    private ?Throwable $failure = null;

    /**
     * @param  Closure(): array{rows: list<array{event_id: string, occurrence_id: string, distance_km?: float}>, total: int, valid_until: ?int}  $resolver
     */
    public function __construct(private readonly Closure $resolver) {}

    /**
     * @return array{rows: list<array{event_id: string, occurrence_id: string, distance_km?: float}>, total: int, valid_until: ?int}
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
