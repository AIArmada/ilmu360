<?php

declare(strict_types=1);

namespace App\Features\Events\Api\Data;

final readonly class EventChangeConfirmation
{
    /** @param array<string, array{before: mixed, after: mixed}>|null $reviewedDiff */
    public function __construct(
        public bool $confirmed = false,
        public bool $notify = true,
        public ?string $publicMessage = null,
        public ?string $internalNote = null,
        public ?string $resolution = null,
        public ?array $reviewedDiff = null,
    ) {}
}
