<?php

declare(strict_types=1);

namespace App\Features\Events\Notifications;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Enums\ContactMethodType;
use App\Features\Events\Contracts\OccurrenceReviewNotifier;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Root notification adapter: Events owns moderation while this integration
 * resolves Laravel notifiables and the existing queued notification.
 */
final readonly class EventOccurrenceReviewNotifier implements OccurrenceReviewNotifier
{
    public function notify(
        string $submissionId,
        string $eventId,
        string $occurrenceId,
        bool $approved,
        ?string $reason,
        ?string $note,
    ): void {
        DB::afterCommit(function () use ($submissionId, $eventId, $occurrenceId, $approved, $reason, $note): void {
            $event = Event::query()->withoutOwnerScope()->whereKey($eventId)->firstOrFail();

            OwnerContext::withOwner($event->owner, function () use ($event, $submissionId, $occurrenceId, $approved, $reason, $note): void {
                $submission = EventSubmission::query()->where('event_id', $event->getKey())->findOrFail($submissionId);
                $occurrence = $event->occurrences()->findOrFail($occurrenceId);
                $notification = new EventOccurrenceReviewedNotification($event, $occurrence, $approved, $reason, $note);
                $submitter = $submission->submitter;

                if ($submitter instanceof User) {
                    $submitter->notify($notification);

                    return;
                }

                $email = $submission->contactMethods()
                    ->where('type', ContactMethodType::Email->value)
                    ->value('value');

                if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                    Notification::route('mail', $email)->notify($notification);
                }
            });
        });
    }
}
