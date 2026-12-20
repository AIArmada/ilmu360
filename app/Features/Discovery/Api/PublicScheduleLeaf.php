<?php

declare(strict_types=1);

namespace App\Features\Discovery\Api;

use Carbon\CarbonImmutable;

interface PublicScheduleLeaf
{
    public function id(): string;

    public function title(): string;

    public function eventId(): string;

    public function eventStatus(): string;

    /**
     * @return list<string>
     */
    public function sessionIds(): array;

    public function startsAt(): ?CarbonImmutable;

    public function endsAt(): ?CarbonImmutable;

    /**
     * @param  list<string>  $sessionIds
     */
    public function withSessions(array $sessionIds): self;
}
