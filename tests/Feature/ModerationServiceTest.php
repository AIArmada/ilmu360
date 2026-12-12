<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Moderation\Enums\ModerationActionType;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use App\Features\Events\Actions\Authoring\SyncEventKeyPeopleAction;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Notifications\EventSubmittedNotification;
use App\Features\Events\Services\ModerationService;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Features\Moderation\Api\ModerationActionHistory;
use App\Features\Moderation\Models\ModerationReview;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Notification;
use Tests\Support\SignalsConsentFixture;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(EventRoleSeeder::class);
    $this->service = app(ModerationService::class);
});

describe('Event Submission', function () {
    it('sets event to pending and notifies moderators', function () {
        SignalsConsentFixture::grant();
        $this->service = app(ModerationService::class);

        Notification::fake();

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $institution = Institution::factory()->create();

        // Create with initial state string, factory should handle this if cast properly
        // However, factory sets string. Spatie writes string to DB.
        $event = Event::factory()->create([
            'institution_id' => $institution->id,
            'status' => 'draft',
            'published_at' => null,
        ]);

        $this->service->submitForModeration($event);

        expect((string) $event->fresh()->status)->toBe('pending')
            ->and(SignalEvent::query()->where('event_name', 'moderation.event.submitted')->exists())->toBeTrue();
        Notification::assertSentTo($moderator, EventSubmittedNotification::class);
    });

    it('does not auto-approve events during submission', function () {
        $institution = Institution::factory()->create();

        $event = Event::factory()->create([
            'institution_id' => $institution->id,
            'status' => 'draft',
            'starts_at' => now()->addDays(7),
            'title' => 'Moderation test '.uniqid(),
            'published_at' => null,
        ]);

        $this->service->submitForModeration($event);

        expect((string) $event->fresh()->status)->toBe('pending')
            ->and($event->fresh()->published_at)->toBeNull();
    });
});

describe('Event Approval', function () {
    it('creates review record and updates status', function () {
        SignalsConsentFixture::grant();
        $this->service = app(ModerationService::class);

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $event = Event::factory()->create([
            'status' => 'pending',
        ]);

        // Service returns void now (transitions handle logic), so we check DB for review
        $this->service->approve($event, $moderator, 'Looks good!');

        $review = ModerationReview::query()->where('actionable_id', $event->id)->where('actionable_type', (new Event)->getMorphClass())->latest()->first();

        expect($review)->toBeInstanceOf(ModerationReview::class)
            ->and($review->type)->toBe(ModerationActionType::Approve)
            ->and((string) $event->fresh()->status)->toBe('approved')
            ->and($event->fresh()->published_at)->not->toBeNull()
            ->and(SignalEvent::query()->where('event_name', 'moderation.event.approved')->exists())->toBeTrue();
    });

    it('notifies submitter on approval', function () {
        $submitter = User::factory()->create();

        $event = Event::factory()->create([
            'status' => 'pending',
        ]);
        EventSubmission::factory()->for($event)->for($submitter, 'submitter')->create();

        $this->service->approve($event);

        // Package inbox stores mapped communications triggers (submission_approved → event_published).
        $this->assertDatabaseHas('notification_inboxes', [
            'recipient_id' => $submitter->id,
            'trigger' => 'event_published',
        ]);
    });

    it('auto-verifies pending related records on approval', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        // Create pending person
        $person = Person::factory()->create([
            'status' => 'pending',
        ]);

        // Create pending institution (organizer)
        $organizerInstitution = Institution::factory()->create([
            'status' => 'pending',
        ]);

        // Create pending institution (location)
        $locationInstitution = Institution::factory()->create([
            'status' => 'pending',
        ]);

        // Create pending venue
        $venue = Venue::factory()->create([
            'status' => 'pending',
        ]);

        $event = Event::factory()->create([
            'status' => 'pending',
            'institution_id' => $locationInstitution->id,
            'default_venue_id' => $venue->id,
        ]);
        OwnerContext::withOwner(null, fn () => $event->setPrimaryOrganizer($organizerInstitution));

        app(SyncEventKeyPeopleAction::class)->syncEvent($event, [(string) $person->id]);

        // Approve event
        OwnerContext::withOwner(null, fn () => $this->service->approve($event, $moderator));

        // Package taxonomy uses EventTerm/Classification (no Spatie Tag dual-verify on approve).
        expect($person->fresh()->status)->toBe('verified')
            ->and($organizerInstitution->fresh()->status)->toBe(InstitutionStatus::Verified)
            ->and($locationInstitution->fresh()->status)->toBe(InstitutionStatus::Verified)
            ->and($venue->fresh()->status)->toBe('verified');
    });

    it('does not change already verified records on approval', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        // Create already verified person
        $person = Person::factory()->create([
            'status' => 'verified',
        ]);

        $event = Event::factory()->create([
            'status' => 'pending',
        ]);

        app(SyncEventKeyPeopleAction::class)->syncEvent($event, [(string) $person->id]);

        $this->service->approve($event, $moderator);

        // Should remain verified
        expect($person->fresh()->status)->toBe('verified');
    });
});

describe('Event Needs Changes', function () {
    it('creates review with reason and notifies', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $submitter = User::factory()->create();

        $event = Event::factory()->create([
            'status' => 'pending',
        ]);
        EventSubmission::factory()->for($event)->for($submitter, 'submitter')->create();

        $this->service->requestChanges(
            $event,
            $moderator,
            'incomplete_info',
            'Please add person details'
        );

        $review = ModerationReview::query()->where('actionable_id', $event->id)->where('actionable_type', (new Event)->getMorphClass())->latest()->first();

        expect($review->type)->toBe(ModerationActionType::ChangesRequested)
            ->and($review->reason)->toBe('incomplete_info')
            ->and((string) $event->fresh()->status)->toBe('needs_changes');

        // Package inbox maps submission_needs_changes → event_updated.
        $this->assertDatabaseHas('notification_inboxes', [
            'recipient_id' => $submitter->id,
            'trigger' => 'event_updated',
        ]);
    });
});

describe('Event Rejection', function () {
    it('rejects event and notifies submitter', function () {
        SignalsConsentFixture::grant();
        $this->service = app(ModerationService::class);

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $submitter = User::factory()->create();

        $event = Event::factory()->create([
            'status' => 'pending',
        ]);
        EventSubmission::factory()->for($event)->for($submitter, 'submitter')->create();

        $this->service->reject(
            $event,
            $moderator,
            'spam',
            'This appears to be spam.'
        );

        $review = ModerationReview::query()->where('actionable_id', $event->id)->where('actionable_type', (new Event)->getMorphClass())->latest()->first();

        expect($review->type)->toBe(ModerationActionType::Reject)
            ->and((string) $event->fresh()->status)->toBe('rejected')
            ->and(SignalEvent::query()->where('event_name', 'moderation.event.rejected')->exists())->toBeTrue();

        // Package inbox maps submission_rejected → event_cancelled.
        $this->assertDatabaseHas('notification_inboxes', [
            'recipient_id' => $submitter->id,
            'trigger' => 'event_cancelled',
        ]);
    });
});

describe('Event Cancellation', function () {
    it('cancels event and notifies affected users', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $submitter = User::factory()->create();
        $goingUser = User::factory()->create();
        $savedUser = User::factory()->create();

        $event = Event::factory()->create([
            'status' => 'approved',
            'published_at' => now(),
        ]);
        EventSubmission::factory()->for($event)->for($submitter, 'submitter')->create();

        $goingUser->respond($event, 'going');
        $savedUser->bookmark($event);

        $this->service->cancel($event, $moderator, 'Venue emergency closure.');

        $event->refresh();
        expect((string) $event->status)->toBe('cancelled')
            ->and($event->published_at)->not->toBeNull();

        $review = ModerationReview::query()->where('actionable_id', $event->id)->where('actionable_type', (new Event)->getMorphClass())->latest()->first();
        expect($review)->toBeInstanceOf(ModerationReview::class)
            ->and($review->type)->toBe(ModerationActionType::Cancelled);

        // Package inbox maps submission_cancelled → event_cancelled.
        $this->assertDatabaseHas('notification_inboxes', [
            'recipient_id' => $submitter->id,
            'trigger' => 'event_cancelled',
        ]);
        $this->assertDatabaseHas('notification_inboxes', [
            'recipient_id' => $goingUser->id,
            'trigger' => 'event_cancelled',
        ]);
        $this->assertDatabaseHas('notification_inboxes', [
            'recipient_id' => $savedUser->id,
            'trigger' => 'event_cancelled',
        ]);
    });
});

describe('Sensitive Change Handling', function () {
    it('keeps approved events approved when sensitive changes are saved without an announcement', function () {
        Notification::fake();

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $event = Event::factory()->create([
            'status' => 'approved',
            'published_at' => now(),
        ]);

        $this->service->handleSensitiveChange($event, [
            'default_venue_id' => 'new-venue-id',
        ]);

        expect((string) $event->fresh()->status)->toBe('approved');

        Notification::assertNotSentTo($moderator, EventSubmittedNotification::class);
    });

    it('does not create remoderation review records for sensitive ordinary saves', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
        ]);

        $this->service->handleSensitiveChange($event, [
            'starts_at' => now()->addDays(1),
        ]);

        $review = ModerationReview::query()->where('actionable_id', $event->id)->where('actionable_type', (new Event)->getMorphClass())->latest()->first();

        expect($review)->toBeNull();
    });

    it('ignores non-sensitive changes', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
        ]);

        $this->service->handleSensitiveChange($event, [
            'title' => 'New Title',
        ]);

        // Status should remain approved
        expect((string) $event->fresh()->status)->toBe('approved');
    });
});

describe('Event Reconsideration', function () {
    it('moves rejected event back to pending', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $event = Event::factory()->create([
            'status' => 'rejected',
        ]);

        $this->service->reconsider($event, $moderator, 'Reconsidering after review.');

        expect((string) $event->fresh()->status)->toBe('pending');

        $review = ModerationReview::query()->where('actionable_id', $event->id)->where('actionable_type', (new Event)->getMorphClass())->latest()->first();
        expect($review->type)->toBe(ModerationActionType::Reconsidered)
            ->and($review->actioned_by_id)->toBe($moderator->id);
    });
});

describe('Revert to Draft', function () {
    it('reverts rejected event to draft', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $event = Event::factory()->create([
            'status' => 'rejected',
        ]);

        $this->service->revertToDraft($event, $moderator, 'Reverting to draft for submitter.');

        expect((string) $event->fresh()->status)->toBe('draft')
            ->and($event->fresh()->published_at)->toBeNull();

        $review = ModerationReview::query()->where('actionable_id', $event->id)->where('actionable_type', (new Event)->getMorphClass())->latest()->first();
        expect($review->type)->toBe(ModerationActionType::RevertedToDraft);
    });

    it('reverts needs_changes event to draft', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $event = Event::factory()->create([
            'status' => 'needs_changes',
        ]);

        $this->service->revertToDraft($event, $moderator);

        expect((string) $event->fresh()->status)->toBe('draft');
    });
});

describe('Re-moderation', function () {
    it('sends approved event back to pending', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $event = Event::factory()->create([
            'status' => 'approved',
            'published_at' => now(),
        ]);

        $this->service->remoderate($event, $moderator, 'Content needs re-review.');

        expect((string) $event->fresh()->status)->toBe('pending');

        $review = ModerationReview::query()->where('actionable_id', $event->id)->where('actionable_type', (new Event)->getMorphClass())->latest()->first();
        expect($review->type)->toBe(ModerationActionType::Remoderated)
            ->and($review->actioned_by_id)->toBe($moderator->id);
    });
});

it('rejects malformed moderation lifecycle identifiers without querying review rows', function (): void {
    $history = app(ModerationActionHistory::class);
    Illuminate\Support\Facades\DB::enableQueryLog();
    Illuminate\Support\Facades\DB::flushQueryLog();

    try {
        expect($history->idsForAccount('invalid-uuid'))->toBeEmpty();
        $history->detachAccount('invalid-uuid');
        $history->restoreAccount('invalid-uuid', [(string) Illuminate\Support\Str::uuid()]);
        $history->deleteForActionable((new Event)->getMorphClass(), 'invalid-uuid');

        expect(Illuminate\Support\Facades\DB::getQueryLog())->toBeEmpty();
    } finally {
        Illuminate\Support\Facades\DB::disableQueryLog();
    }
});
