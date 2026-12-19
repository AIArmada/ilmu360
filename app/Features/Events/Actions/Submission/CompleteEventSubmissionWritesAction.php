<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Submission;

use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Features\Governance\Models\EventSubmission as PackageEventSubmission;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use RuntimeException;

/**
 * Persist the completion writes owned by Events.
 *
 * Guest submitter contacts are attached to the submission and a newly created
 * parent event is normalised to open-door admission. Session submissions and
 * grouped child submissions write no event state. Moderation, share tracking
 * and notifications remain with the root completion orchestrator.
 */
final readonly class CompleteEventSubmissionWritesAction
{
    /**
     * @param  array<string, mixed>  $state
     * @return 'approve'|'submit'|null
     */
    public function handle(
        string $eventId,
        string $submissionId,
        array $state,
        bool $storeSubmitterContacts,
        bool $sessionSubmission,
        bool $parentCreated,
        bool $autoApproved,
    ): ?string {
        $event = Event::query()->withoutOwnerScope()->lockForUpdate()->find($eventId);

        if (! $event instanceof PackageEvent) {
            throw new RuntimeException("The event [{$eventId}] does not exist.");
        }

        $submission = $this->submission($submissionId, $eventId);

        if ($storeSubmitterContacts) {
            $this->storeSubmitterContacts($submission, $state);
        }

        // Session submissions attach to an existing container; grouped child
        // submissions keep the parent's admission defaults and lifecycle
        // state untouched.
        if ($sessionSubmission || ! $parentCreated) {
            return null;
        }

        if (! $event->forceFill(['registration_mode' => RegistrationMode::None->value])->save()) {
            throw new RuntimeException('Event registration mode was not saved.');
        }

        $policy = $event->accessPolicy()->firstOrNew(['event_id' => $event->getKey()]);

        if (! $policy->fill(['registration_required' => false, 'walk_in_allowed' => true])->save()) {
            throw new RuntimeException('Event access policy was not saved.');
        }

        if ($autoApproved) {
            return 'approve';
        }

        return (string) $event->status === 'draft' ? 'submit' : null;
    }

    /** @return EventSubmission */
    private function submission(string $submissionId, string $eventId): PackageEventSubmission
    {
        $submission = EventSubmission::query()->where('event_id', $eventId)->lockForUpdate()->find($submissionId);

        if (! $submission instanceof PackageEventSubmission) {
            throw new RuntimeException("The event submission [{$submissionId}] does not exist.");
        }

        return $submission;
    }

    /**
     * @param  EventSubmission  $submission
     * @param  array<string, mixed>  $state
     */
    private function storeSubmitterContacts(PackageEventSubmission $submission, array $state): void
    {
        $order = 1;

        foreach (['submitter_email' => ContactMethodType::Email, 'submitter_phone' => ContactMethodType::Phone] as $key => $type) {
            if (! filled($state[$key] ?? null)) {
                continue;
            }

            $contact = $submission->contactMethods()->create([
                'type' => $type->value,
                'purpose' => ContactPurpose::General->value,
                'value' => $state[$key],
                'is_public' => false,
                'sort_order' => $order++,
            ]);

            if (! $contact->exists) {
                throw new RuntimeException('Submitter contact was not created.');
            }
        }
    }
}
