<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollectionItem;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Events\Features\Attendance\Models\EventAttendanceLog;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventReference;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationAnswer;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationItem;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use App\Features\Events\Actions\Delete\DeleteEventAction;
use App\Features\Events\Api\EventDeletion;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Models\MediaLink;
use App\Features\Moderation\Api\ModerationActionHistory;
use App\Features\Moderation\Models\ModerationReview;
use App\Features\Persons\Models\Person;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Str;

it('deletes all related records when an event is deleted', function () {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $occurrenceLocation = EventLocation::factory()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);
    $person = Person::factory()->create();
    $user = User::factory()->create();

    EventAccessPolicy::factory()->create(['event_id' => $event->id]);
    EventKeyPerson::factory()->create([
        'event_id' => $event->id,
        'involveable_type' => 'person',
        'involveable_id' => $person->id,
        'role_code' => 'person',
    ]);
    EventReference::factory()->create(['event_id' => $event->id]);
    $registration = Registration::factory()->forRegistrant($user)->create(['event_id' => $event->id]);
    $participant = $registration->participants()->where('is_primary', true)->sole();
    $childRegistration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Child Participant')
        ->create(['parent_registration_id' => $registration->id]);
    $childParticipant = $childRegistration->participants()->where('is_primary', true)->sole();
    $childAttendance = EventCheckin::factory()->create([
        'event_id' => $event->id,
        'event_registration_id' => null,
        'event_registration_participant_id' => $childParticipant->id,
        'attendee_type' => $user->getMorphClass(),
        'attendee_id' => $user->id,
    ]);
    $childAttendanceLog = EventAttendanceLog::query()->create([
        'event_attendance_id' => $childAttendance->id,
        'action' => 'check_in',
        'source' => 'test',
        'occurred_at' => now(),
    ]);
    $answer = EventRegistrationAnswer::query()->create([
        'event_registration_id' => $registration->id,
        'event_registration_participant_id' => $participant->id,
        'event_id' => $event->id,
        'field_key' => 'diet',
        'question' => 'Dietary requirement',
        'answer' => 'Vegetarian',
    ]);
    $item = EventRegistrationItem::query()->create([
        'event_registration_id' => $registration->id,
        'event_id' => $event->id,
        'ticket_type_id' => (string) Str::uuid(),
        'quantity' => 1,
        'status' => 'paid',
    ]);
    $checkin = EventCheckin::factory()->create([
        'event_id' => $event->id,
        'event_registration_id' => $registration->id,
        'event_registration_participant_id' => $participant->id,
        'attendee_type' => $user->getMorphClass(),
        'attendee_id' => $user->id,
    ]);
    $log = EventAttendanceLog::query()->create([
        'event_attendance_id' => $checkin->id,
        'action' => 'check_in',
        'source' => 'test',
        'occurred_at' => now(),
    ]);
    EventSubmission::factory()->create(['event_id' => $event->id, 'submitter_type' => $user->getMorphClass(), 'submitter_id' => $user->id]);
    EventChangeAnnouncement::factory()->create(['event_id' => $event->id]);

    MediaLink::factory()->create([
        'mediable_id' => $event->id,
        'mediable_type' => $event->getMorphClass(),
    ]);
    ModerationReview::factory()->create([
        'actionable_type' => (new Event)->getMorphClass(),
        'actionable_id' => $event->id,
        'actioned_by_type' => $user->getMorphClass(),
        'actioned_by_id' => $user->id,
    ]);

    $bookmark = Bookmark::factory()->create([
        'status' => 'active',
        'bookmarker_type' => $user->getMorphClass(),
        'bookmarker_id' => $user->id,
        'bookmarkable_type' => $event->getMorphClass(),
        'bookmarkable_id' => $event->id,
    ]);
    $collection = BookmarkCollection::query()->create([
        'name' => 'Saved events',
        'visibility' => 'private',
        'status' => 'active',
    ]);
    $collectionItem = BookmarkCollectionItem::query()->create([
        'bookmark_collection_id' => $collection->id,
        'bookmark_id' => $bookmark->id,
    ]);
    Response::factory()->create([
        'responder_type' => $user->getMorphClass(),
        'responder_id' => $user->id,
        'respondable_type' => $event->getMorphClass(),
        'respondable_id' => $event->id,
        'response_type' => 'going',
    ]);

    $eventId = $event->id;
    $occurrenceId = (string) $occurrence->getKey();
    $occurrenceLocationId = (string) $occurrenceLocation->getKey();
    $registrationId = $registration->id;
    $childRegistrationId = $childRegistration->id;
    $childParticipantId = $childParticipant->id;
    $childAttendanceId = $childAttendance->id;
    $childAttendanceLogId = $childAttendanceLog->id;
    $participantId = $participant->id;
    $answerId = $answer->id;
    $itemId = $item->id;
    $checkinId = $checkin->id;
    $logId = $log->id;
    $contactMethodIds = DB::table('contact_methods')
        ->where('contactable_type', $participant->getMorphClass())
        ->where('contactable_id', $participant->id)
        ->pluck('id')
        ->all();

    $deletingRegistrationIds = [];
    EventFacade::listen('eloquent.deleting: '.Registration::class, function (Registration $deletingRegistration) use (&$deletingRegistrationIds): void {
        $deletingRegistrationIds[] = (string) $deletingRegistration->getKey();
    });

    $event->delete();

    expect(EventAccessPolicy::query()->where('event_id', $eventId)->exists())->toBeFalse()
        ->and(EventOccurrence::query()->withoutOwnerScope()->whereKey($occurrenceId)->exists())->toBeFalse()
        ->and(EventLocation::query()->withoutOwnerScope()->whereKey($occurrenceLocationId)->exists())->toBeFalse()
        ->and(EventKeyPerson::query()->where('event_id', $eventId)->exists())->toBeFalse()
        ->and(EventReference::query()->where('event_id', $eventId)->exists())->toBeFalse()
        ->and(EventCheckin::query()->where('event_id', $eventId)->exists())->toBeFalse()
        ->and(EventSubmission::query()->where('event_id', $eventId)->exists())->toBeFalse()
        ->and(EventChangeAnnouncement::query()->where('event_id', $eventId)->exists())->toBeFalse()
        ->and(MediaLink::query()
            ->where('mediable_type', $event->getMorphClass())
            ->where('mediable_id', $eventId)
            ->exists()
        )->toBeFalse()
        ->and(ModerationReview::query()
            ->where('actionable_type', (new Event)->getMorphClass())
            ->where('actionable_id', $eventId)
            ->exists()
        )->toBeFalse()
        ->and(DB::table('event_registrations')->where('id', $registrationId)->exists())->toBeFalse()
        ->and(DB::table('event_registration_participants')->where('id', $participantId)->exists())->toBeFalse()
        ->and(DB::table('contact_methods')->whereIn('id', $contactMethodIds)->exists())->toBeFalse()
        ->and(DB::table('event_registration_answers')->where('id', $answerId)->exists())->toBeFalse()
        ->and(DB::table('event_registration_items')->where('id', $itemId)->exists())->toBeFalse()
        ->and(DB::table('event_attendances')->where('id', $checkinId)->exists())->toBeFalse()
        ->and(DB::table('event_attendance_logs')->where('id', $logId)->exists())->toBeFalse()
        ->and(DB::table('event_registrations')->where('id', $childRegistrationId)->exists())->toBeFalse()
        ->and(DB::table('event_registration_participants')->where('id', $childParticipantId)->exists())->toBeFalse()
        ->and(DB::table('event_attendances')->where('id', $childAttendanceId)->exists())->toBeFalse()
        ->and(DB::table('event_attendance_logs')->where('id', $childAttendanceLogId)->exists())->toBeFalse()
        ->and($deletingRegistrationIds)->toBe([$childRegistrationId, $registrationId])
        ->and(Bookmark::query()
            ->where('bookmarkable_type', $event->getMorphClass())
            ->where('bookmarkable_id', $eventId)
            ->exists()
        )->toBeFalse()
        ->and($collectionItem->fresh())->toBeNull()
        ->and($collection->fresh())->not->toBeNull()
        ->and(Response::query()
            ->where('respondable_type', $event->getMorphClass())
            ->where('respondable_id', $eventId)
            ->exists()
        )->toBeFalse();
});

it('deletes an event through the named delete action', function () {
    $event = Event::factory()->create();
    $eventId = (string) $event->getKey();

    OwnerContext::flushState();

    $deleted = app(DeleteEventAction::class)->handle($eventId);

    expect($deleted)->toBeTrue()
        ->and(Event::query()->whereKey($eventId)->exists())->toBeFalse()
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and(app(DeleteEventAction::class)->handle($eventId))->toBeFalse();
});

it('rejects event deletion before cleanup when a registration tree crosses events', function (): void {
    // This test targets the cross-event registration guard. A randomly
    // published event may hit the separate last-occurrence guard first.
    $event = Event::factory()->create([
        'status' => 'draft',
        'published_at' => null,
    ]);
    $otherEvent = Event::factory()->create();
    $user = User::factory()->create();
    $event->members()->attach($user);
    $registration = Registration::factory()->for($event)->withPrimaryParticipant('Parent')->create([
        'event_occurrence_id' => $event->occurrences()->firstOrFail()->getKey(),
    ]);
    $foreignChild = Registration::factory()->for($otherEvent)->withPrimaryParticipant('Foreign Child')->create([
        'parent_registration_id' => $registration->getKey(),
    ]);
    $eventId = (string) $event->getKey();
    $registrationIds = [(string) $registration->getKey(), (string) $foreignChild->getKey()];

    // Both deletion paths must reject the cross-event child before removing
    // any registration or membership rows.
    expect(fn () => $event->delete())
        ->toThrow(LogicException::class, 'A child registration belongs to a different event than its parent.')
        ->and(fn () => $event->primaryOccurrence?->delete())
        ->toThrow(LogicException::class, 'A child registration belongs to a different event than its parent.')
        ->and(DB::table('events')->where('id', $eventId)->exists())->toBeTrue()
        ->and(DB::table('event_members')->where('event_id', $eventId)->where('user_id', $user->getKey())->exists())->toBeTrue()
        ->and(DB::table('event_registrations')->whereIn('id', $registrationIds)->count())->toBe(2)
        ->and(DB::table('event_registration_participants')->whereIn('event_registration_id', $registrationIds)->count())->toBe(2);
});

it('detaches members when event is deleted', function () {
    $event = Event::factory()->create();
    $user = User::factory()->create();

    $event->members()->attach($user);

    expect(DB::table('event_members')->where('event_id', $event->id)->exists())->toBeTrue();

    $event->delete();

    expect(DB::table('event_members')->where('event_id', $event->id)->exists())->toBeFalse();
});

it('cleans up event submissions across deletion batches before the vendor cascade', function (): void {
    $event = Event::factory()->create();
    $otherEvent = Event::factory()->create();
    $user = User::factory()->create();

    EventSubmission::factory()->count(1001)->createQuietly([
        'event_id' => $event->id,
        'submitter_type' => $user->getMorphClass(),
        'submitter_id' => $user->id,
    ]);
    $otherSubmission = EventSubmission::factory()->create([
        'event_id' => $otherEvent->id,
        'submitter_type' => $user->getMorphClass(),
        'submitter_id' => $user->id,
    ]);

    OwnerContext::withOwner(null, fn () => app(EventDeletion::class)->cleanup((string) $event->getKey()));

    expect(EventSubmission::query()->where('event_id', $event->id)->count())->toBe(0);
    $this->assertModelExists($otherSubmission);
});

it('deletes moderation reviews across batches without deleting unrelated reviews', function (): void {
    $event = Event::factory()->create();
    $otherEvent = Event::factory()->create();
    $user = User::factory()->create();

    $attributes = [
        'actionable_type' => $event->getMorphClass(),
        'actioned_by_type' => $user->getMorphClass(),
        'actioned_by_id' => $user->getKey(),
    ];

    ModerationReview::factory()->count(1001)->createQuietly([
        ...$attributes,
        'actionable_id' => $event->getKey(),
    ]);
    $otherReview = ModerationReview::factory()->create([
        ...$attributes,
        'actionable_id' => $otherEvent->getKey(),
    ]);

    OwnerContext::withOwner(null, fn () => app(ModerationActionHistory::class)->deleteForActionable(
        $event->getMorphClass(),
        (string) $event->getKey(),
    ));

    expect(ModerationReview::query()->forActionable($event->getMorphClass(), (string) $event->getKey())->count())->toBe(0);
    $this->assertModelExists($otherReview);
});

it('rolls back event deletion when an owned dependent vetoes deletion', function (string $model): void {
    $event = Event::factory()->create(['status' => 'draft', 'published_at' => null]);
    $submission = EventSubmission::factory()->create(['event_id' => $event->getKey()]);
    $announcement = EventChangeAnnouncement::factory()->create(['event_id' => $event->getKey()]);
    $mediaLink = MediaLink::factory()->create([
        'mediable_type' => $event->getMorphClass(),
        'mediable_id' => $event->getKey(),
    ]);
    $model::deleting(static fn (): bool => false);

    expect(fn () => $event->delete())
        ->toThrow(RuntimeException::class, 'deletion was vetoed')
        ->and($event->fresh())->not->toBeNull()
        ->and($submission->fresh())->not->toBeNull()
        ->and($announcement->fresh())->not->toBeNull()
        ->and($mediaLink->fresh())->not->toBeNull();
})->with([EventSubmission::class, EventChangeAnnouncement::class, MediaLink::class]);

it('rejects event deletion when a dependent is inserted behind the cleanup cursor', function (): void {
    $event = Event::factory()->create(['status' => 'draft', 'published_at' => null]);
    $eventId = (string) $event->getKey();
    $firstId = 'ffffffff-ffff-7fff-bfff-ffffffffffff';
    $lateId = '00000000-0000-7000-8000-000000000001';
    EventSubmission::factory()->create(['id' => $firstId, 'event_id' => $eventId]);
    EventSubmission::deleting(static function (EventSubmission $submission) use ($firstId, $lateId, $eventId): void {
        if ($submission->getKey() === $firstId) {
            EventSubmission::factory()->createQuietly(['id' => $lateId, 'event_id' => $eventId]);
        }
    });

    expect(fn () => $event->delete())
        ->toThrow(RuntimeException::class, 'Event dependents remained after deletion cleanup.')
        ->and(Event::query()->whereKey($eventId)->exists())->toBeTrue()
        ->and(EventSubmission::query()->whereKey($firstId)->exists())->toBeTrue()
        ->and(EventSubmission::query()->whereKey($lateId)->exists())->toBeFalse();
});

it('rejects event deletion when a dependent appears after the cascade sweep', function (): void {
    $event = Event::factory()->create();
    $user = User::factory()->create();
    $registration = Registration::factory()->forRegistrant($user)->create(['event_id' => $event->getKey()]);
    $inserted = false;

    Registration::deleting(static function () use ($event, $user, &$inserted): void {
        if ($inserted) {
            return;
        }

        $inserted = true;

        Bookmark::factory()->create([
            'status' => 'active',
            'bookmarker_type' => $user->getMorphClass(),
            'bookmarker_id' => $user->getKey(),
            'bookmarkable_type' => $event->getMorphClass(),
            'bookmarkable_id' => $event->getKey(),
        ]);
    });

    expect(fn () => $event->delete())
        ->toThrow(RuntimeException::class, 'Event dependents remained after deletion cascade.')
        ->and(Event::query()->whereKey($event->getKey())->exists())->toBeTrue()
        ->and(Registration::query()->whereKey($registration->getKey())->exists())->toBeTrue()
        ->and(Bookmark::query()->where('bookmarkable_id', $event->getKey())->exists())->toBeFalse();
});
