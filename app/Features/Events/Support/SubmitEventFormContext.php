<?php

declare(strict_types=1);

namespace App\Features\Events\Support;

use App\Features\Events\Models\Event;
use App\Models\User;

final readonly class SubmitEventFormContext
{
    public function __construct(
        public ?string $scopedInstitutionId,
        public ?Event $eventContainer,
        public ?User $submitter,
        public ?string $requestedOccurrenceId,
    ) {}
}
