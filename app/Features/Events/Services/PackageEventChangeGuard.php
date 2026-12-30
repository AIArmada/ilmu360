<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use AIArmada\Events\Contracts\EventChangeGuard;
use App\Features\Events\Actions\Changes\PreviewEventChangeAction;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use Closure;
use InvalidArgumentException;

final class PackageEventChangeGuard implements EventChangeGuard
{
    private ?string $reviewedOccurrenceId = null;

    private ?string $reviewedTitleScopeId = null;

    public function __construct(private readonly PreviewEventChangeAction $preview) {}

    public function duringReviewedChange(Event $event, Closure $write): mixed
    {
        $previous = $this->reviewedOccurrenceId;
        $this->reviewedOccurrenceId = $event->primaryOccurrence?->getKey();

        try {
            return $write();
        } finally {
            $this->reviewedOccurrenceId = $previous;
        }
    }

    public function duringTitleReview(string $scopeId, Closure $write): void
    {
        $previous = $this->reviewedTitleScopeId;
        $this->reviewedTitleScopeId = $scopeId;

        try {
            $write();
        } finally {
            $this->reviewedTitleScopeId = $previous;
        }
    }

    /** @param array<string, mixed> $changes */
    public function assertChangeAllowed(string $scopeType, string $scopeId, string $eventId, array $changes): void
    {
        $changes = array_intersect_key($changes, array_flip([
            'title', 'starts_at', 'ends_at', 'timezone', 'capacity', 'registration_mode', 'pricing_mode', 'visibility', 'delivery_mode',
        ]));

        if ($changes === []) {
            return;
        }

        $event = Event::query()->withoutOwnerScope()->findOrFail($eventId);
        $scope = match ($scopeType) {
            'occurrence' => $event->occurrences()->whereKey($scopeId)->firstOrFail(),
            'session' => $event->sessions()->whereKey($scopeId)->firstOrFail(),
            default => throw new InvalidArgumentException('Unsupported event schedule scope.'),
        };

        $assessment = $this->preview->handleScheduleScope($event, $scope, $changes);
        $reviewed = ($scopeType === 'occurrence' && $scopeId === $this->reviewedOccurrenceId)
            || ($scopeId === $this->reviewedTitleScopeId && $assessment->changedFields === ['title']);

        if ($assessment->blocksInPlace() || (! $reviewed && $assessment->requiresReview())) {
            throw new EventChangeReviewRequiredException($assessment);
        }
    }
}
