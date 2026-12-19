<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

interface EventContributionOptionsCountry
{
    /**
     * @param  array<string, mixed>  $formState
     */
    public function forFormState(array $formState, ?string $eventId = null): string;
}
