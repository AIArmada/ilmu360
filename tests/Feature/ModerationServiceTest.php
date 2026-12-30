<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Moderation\Enums\ModerationActionType;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use App\Features\Events\Actions\Authoring\SyncEventKeyPeopleAction;
use App\Features\Events\Api\Enums\EventChangeDecision;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Notifications\EventSubmittedNotification;
use App\Features\Events\Services\EventChangeCoordinator;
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

        $this->assertDatabaseHas('notification_inboxes', [
            'recipient_id' => $submitter->id,
            'trigger' => 'event_published',
        ]);
    });

    it('auto-verifies pending related records on approval', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $person = Person::factory()->create([
            'status' => 'pending',
        ]);

        $organizerInstitution = Institution::factory()->create([
            'status' => 'pending',
        ]);

        $locationInstitution = Institution::factory()->create([
            'status' => 'pending',
        ]);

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

        OwnerContext::withOwner(null, fn () => $this->service->approve($event, $moderator));

        expect($person->fresh()->status)->toBe('verified')
            ->and($organizerInstitution->fresh()->status)->toBe(InstitutionStatus::Verified)
            ->and($locationInstitution->fresh()->status)->toBe(InstitutionStatus::Verified)
            ->and($venue->fresh()->status)->toBe('verified');
    });

    it('does not change already verified records on approval', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');

        $person = Person::factory()->create([
            'status' => 'verified',
        ]);

        $event = Event::factory()->create([
            'status' => 'pending',
        ]);

        app(SyncEventKeyPeopleAction::class)->syncEvent($event, [(string) $person->id]);

        $this->service->approve($event, $moderator);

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
        $submitterNotice = AIArmada\Communications\Features\Inbox\Models\NotificationInbox::query()
            ->where('recipient_id', $submitter->id)
            ->where('trigger', 'event_cancelled')
            ->sole();
        expect(json_encode($submitterNotice->toArray(), JSON_THROW_ON_ERROR))->not->toContain('Venue emergency closure.')
            ->and($event->changeAnnouncements()->sole()->notes)->toBe('Venue emergency closure.')
            ->and($event->changeAnnouncements()->sole()->update_type)->toBe(EventChangeType::Cancelled)
            ->and(AIArmada\Communications\Features\Inbox\Models\NotificationInbox::query()
                ->where('recipient_id', $goingUser->id)
                ->where('trigger', 'event_cancelled')
                ->count())->toBe(1);
    });

    it('excludes the cancelling moderator when they also submitted the event', function () {
        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');
        $event = Event::factory()->create(['status' => 'approved', 'published_at' => now()]);
        EventSubmission::factory()->for($event)->for($moderator, 'submitter')->create();

        $this->service->cancel($event, $moderator);

        $this->assertDatabaseMissing('notification_inboxes', [
            'recipient_id' => $moderator->id,
            'trigger' => 'event_cancelled',
        ]);
    });
});

describe('Event Change Classification', function () {
    it('requires replacement when a published event changes venue', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'published_at' => now(),
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(3)->addHours(2),
        ]);
        $venue = Venue::factory()->create();

        $assessment = app(EventChangeCoordinator::class)->preview($event, [
            'venue_id' => (string) $venue->getKey(),
        ]);

        expect($assessment->decision)->toBe(EventChangeDecision::ReplacementRequired)
            ->and((string) $event->fresh()->status)->toBe('approved');
    });

    it('requires review and notice for a small same-day time shift', function () {
        $startsAt = now()->addDays(3)->startOfHour();
        $event = Event::factory()->create([
            'status' => 'approved',
            'published_at' => now(),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHours(2),
            'timezone' => 'Asia/Kuala_Lumpur',
        ]);

        $assessment = app(EventChangeCoordinator::class)->preview($event, [
            'starts_at' => $startsAt->copy()->addMinutes(15)->utc()->toIso8601String(),
            'ends_at' => $startsAt->copy()->addHours(2)->addMinutes(15)->utc()->toIso8601String(),
        ]);

        $review = ModerationReview::query()->where('actionable_id', $event->id)->where('actionable_type', (new Event)->getMorphClass())->latest()->first();

        expect($assessment->decision)->toBe(EventChangeDecision::NotifyInPlace)
            ->and($review)->toBeNull();
    });

    it('does not mutate a published event when previewing a title change', function () {
        $event = Event::factory()->create([
            'status' => 'approved',
            'published_at' => now(),
        ]);

        $assessment = app(EventChangeCoordinator::class)->preview($event, [
            'title' => 'New Title',
        ]);

        expect($assessment->decision)->toBe(EventChangeDecision::ClarificationRequired)
            ->and($event->fresh()->title)->not->toBe('New Title')
            ->and((string) $event->fresh()->status)->toBe('approved');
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
