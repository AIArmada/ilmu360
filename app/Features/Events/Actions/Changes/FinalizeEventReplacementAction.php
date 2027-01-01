<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Changes;

use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\EventChangePublisher;
use App\Features\Events\Api\EventModeration;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventReplacementDraft;
use App\Features\Events\Support\UrusEventVisibility;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class FinalizeEventReplacementAction
{
    public function __construct(
        private EventChangePublisher $publisher,
        private EventModeration $moderation,
    ) {}

    public function handle(
        Event $source,
        Event $replacement,
        User $actor,
        string $disposition = 'cancelled',
        ?string $publicMessage = null,
        ?string $internalNote = null,
        bool $notify = true,
    ): string {
        if (UrusEventVisibility::isDirectEventWorkspace()) {
            throw ValidationException::withMessages([
                'replacement' => __('Replacement workflows are unavailable in direct event workspaces.'),
            ]);
        }

        if (! in_array($disposition, ['cancelled', 'postponed'], true)) {
            throw ValidationException::withMessages([
                'disposition' => __('The original event must be cancelled or postponed before linking a replacement.'),
            ]);
        }

        if ((string) $source->getKey() === (string) $replacement->getKey()) {
            throw ValidationException::withMessages([
                'replacement_event_id' => __('An event cannot replace itself.'),
            ]);
        }

        return DB::transaction(function () use ($source, $replacement, $actor, $disposition, $publicMessage, $internalNote, $notify): string {
            DB::selectOne('SELECT pg_advisory_xact_lock(hashtext(?))', ['event-replacement-link']);
            $ids = array_values(array_unique([(string) $source->getKey(), (string) $replacement->getKey()]));
            $events = Event::query()->withoutOwnerScope()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $events->get((string) $source->getKey());
            $replacement = $events->get((string) $replacement->getKey());

            if (! $source instanceof Event || ! $replacement instanceof Event) {
                throw ValidationException::withMessages([
                    'replacement_event_id' => __('The source or replacement event could not be found.'),
                ]);
            }

            Gate::forUser($actor)->authorize('linkReplacement', $source);
            Gate::forUser($actor)->authorize('update', $replacement);

            $matching = $source->matchingFinalizedReplacement((string) $replacement->getKey(), $disposition);

            if ($matching instanceof \App\Features\Events\Models\EventChangeAnnouncement) {
                return (string) $matching->getKey();
            }

            if ($source->hasFinalizedReplacement()) {
                throw ValidationException::withMessages([
                    'replacement_event_id' => __('This event already has a finalized replacement link.'),
                ]);
            }

            $isActorReplacementDraft = EventReplacementDraft::query()
                ->where('source_event_id', (string) $source->getKey())
                ->where('draft_event_id', (string) $replacement->getKey())
                ->where('requested_by_id', (string) $actor->getKey())
                ->exists();

            if ((string) $replacement->status === 'draft') {
                $this->moderation->submitForModeration((string) $replacement->getKey());
                $replacement->refresh();
            }

            if ((string) $replacement->status === 'pending') {
                if (! $isActorReplacementDraft) {
                    Gate::forUser($actor)->authorize('approve', $replacement);
                }

                $this->moderation->approve((string) $replacement->getKey(), (string) $actor->getKey());
                $replacement->refresh();
            }

            if (! $replacement->isEligibleReplacementTarget()) {
                throw ValidationException::withMessages([
                    'replacement_event_id' => __('The replacement event must be a public approved event with an eligible future schedule.'),
                ]);
            }

            $type = $disposition === 'postponed'
                ? EventChangeType::Postponed
                : EventChangeType::Cancelled;

            $message = trim($publicMessage ?? '');
            $message = $message !== ''
                ? $message
                : ($disposition === 'postponed'
                    ? __('This event has been postponed. A replacement event has been linked for the latest details.')
                    : __('This event has been cancelled. A replacement event has been linked for the latest details.'));

            return $this->publisher->publish(
                eventId: (string) $source->getKey(),
                actorId: (string) $actor->getKey(),
                type: $type,
                publicMessage: $message,
                internalNote: $internalNote,
                replacementEventId: (string) $replacement->getKey(),
                changes: [],
                notify: $notify,
            );
        });
    }
}
