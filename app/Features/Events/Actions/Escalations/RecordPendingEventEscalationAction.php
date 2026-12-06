<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Escalations;

use AIArmada\Events\Data\EventEscalationType;
use AIArmada\Events\Features\Governance\Actions\RecordEventEscalationAction;
use AIArmada\Events\Features\Governance\Models\EventEscalation;
use App\Features\Events\Models\Event;
use Carbon\CarbonImmutable;

final readonly class RecordPendingEventEscalationAction
{
    public function __construct(private RecordEventEscalationAction $writer) {}

    public function record(Event $event, EventEscalationType $type, string $reason, CarbonImmutable $now): ?EventEscalation
    {
        return $this->writer->record($event, $type, $reason, $now);
    }

    public function markDispatched(EventEscalation $escalation, CarbonImmutable $now): void
    {
        $this->writer->markDispatched($escalation, $now);
    }
}
