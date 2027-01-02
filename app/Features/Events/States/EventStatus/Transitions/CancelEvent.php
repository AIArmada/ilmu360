<?php

namespace App\Features\Events\States\EventStatus\Transitions;

use App\Features\Events\Actions\Submission\SynchronizeSubmissionApprovalStateAction;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\EventChangePublisher;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeNoticeDelivery;
use App\Features\Events\Persistence\EventStatusWriter;
use App\Features\Events\Services\EventChangeNoticeOutbox;
use App\Features\Events\States\EventStatus\Cancelled;
use App\Features\Moderation\Api\RecordModerationAction;
use App\Features\ShareTracking\Api\ParticipationOutcomeReversals;
use App\Models\User;
use Filament\Support\Colors\Color;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Spatie\ModelStates\Transition;

class CancelEvent extends Transition implements HasColor, HasIcon, HasLabel
{
    public function __construct(
        public Event $event,
        public ?User $moderator = null,
        public ?string $note = null
    ) {}

    #[\Override]
    public function canTransition(): bool
    {
        return $this->moderator instanceof User;
    }

    public function handle(): Event
    {
        $this->assertTransitionContext();

        /** @var User $moderator */
        $moderator = $this->moderator;

        return DB::transaction(function () use ($moderator): Event {
            app(RecordModerationAction::class)->record([
                'actionable_type' => $this->event->getMorphClass(),
                'actionable_id' => $this->event->id,
                'actioned_by_type' => (new User)->getMorphClass(),
                'actioned_by_id' => $moderator->id,
                'type' => 'cancelled',
                'reason' => 'cancelled',
                'notes' => $this->note,
            ]);

            app(EventStatusWriter::class)->apply($this->event, Cancelled::class, [
                'cancelled_at' => now(),
                'last_state_change_at' => now(),
            ]);
            app(SynchronizeSubmissionApprovalStateAction::class)->cancelForEvent($this->event, $this->note);
            $this->event->resolveEscalations();
            app(ParticipationOutcomeReversals::class)->reverse('event', (string) $this->event->getKey(), (string) $moderator->getKey(), 'event_cancelled');

            $announcementId = app(EventChangePublisher::class)->publish(
                eventId: (string) $this->event->getKey(),
                actorId: (string) $moderator->getKey(),
                type: EventChangeType::Cancelled,
                publicMessage: null,
                internalNote: $this->note,
                notify: true,
            );

            $event = $this->event;
            $moderatorId = $moderator->id;
            $outbox = app(EventChangeNoticeOutbox::class);
            $cancelledDeliveryId = $outbox->schedule(
                announcementId: $announcementId,
                eventId: (string) $event->getKey(),
                ownerType: $event->owner_type,
                ownerId: $event->owner_id,
                kind: EventChangeNoticeDelivery::KIND_SUBMISSION_CANCELLED,
            );
            $outbox->dispatchAfterCommit($cancelledDeliveryId);

            DB::afterCommit(function () use ($event, $moderatorId): void {
                Log::info('Event cancelled', [
                    'event_id' => $event->id,
                    'moderator_id' => $moderatorId,
                ]);
            });

            return $this->event;
        });
    }

    protected function assertTransitionContext(): void
    {
        if (! $this->canTransition()) {
            throw new LogicException('Moderator is required to cancel an event.');
        }
    }

    public function getLabel(): string
    {
        return __('Cancel Event');
    }

    public function getColor(): string|array
    {
        return Color::Red;
    }

    public function getIcon(): string
    {
        return 'heroicon-o-x-circle';
    }
}
