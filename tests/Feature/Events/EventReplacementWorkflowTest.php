<?php

use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Events\Features\Catalog\Actions\UpdateEventOccurrenceAction;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Contributions\Api\ContributionRequestLifecycle;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Actions\Changes\CreateReplacementDraftAction;
use App\Features\Events\Actions\Changes\FinalizeEventReplacementAction;
use App\Features\Events\Api\Enums\EventChangeDecision;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\EventChangePublisher;
use App\Features\Events\Api\EventChangeSeverity;
use App\Features\Events\Contracts\EventChangeNoticeNotifier;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Services\EventChangeCoordinator;
use App\Features\Events\Services\EventExposureProtection;
use App\Features\Events\Services\ModerationService;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Models\Venue;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ScopedMemberRolesSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

function replacementWorkflowAdmin(): User
{
    test()->seed(RoleSeeder::class);
    test()->seed(PermissionSeeder::class);
    test()->seed(ScopedMemberRolesSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $admin = User::factory()->create();
    $admin->assignRole('super_admin');

    return $admin;
}

function replacementWorkflowEvent(array $attributes = []): Event
{
    return Event::factory()->create(array_replace([
        'status' => 'approved',
        'published_at' => now()->subMinute(),
        'visibility' => 'public',
        'starts_at' => now()->addDays(8),
        'ends_at' => now()->addDays(8)->addHours(2),
        'timezone' => 'Asia/Kuala_Lumpur',
    ], $attributes));
}

beforeEach(function (): void {
    config(['events.features.owner.enabled' => false]);
});

it('creates an independent replacement draft without copying commitments or private metadata', function (): void {
    $admin = replacementWorkflowAdmin();
    $source = replacementWorkflowEvent([
        'title' => 'Kuliah Asal',
        'slug' => 'kuliah-asal',
        'metadata' => ['private_join_token' => 'secret-token'],
    ]);
    $newStart = now()->addDays(12)->setTime(20, 0);

    $replacement = app(CreateReplacementDraftAction::class)->handle($source, $admin, [
        'title' => 'Kuliah Pengganti',
        'description' => 'Replacement description',
        'starts_at' => $newStart->utc()->toDateTimeString(),
        'ends_at' => $newStart->copy()->addHours(2)->utc()->toDateTimeString(),
    ]);

    expect((string) $replacement->status)->toBe('draft')
        ->and((string) $replacement->getKey())->not->toBe((string) $source->getKey())
        ->and($replacement->slug)->not->toBe($source->slug)
        ->and($replacement->title)->toBe('Kuliah Pengganti')
        ->and($replacement->metadata)->toBeNull()
        ->and($replacement->created_by_id)->toBe((string) $admin->getKey())
        ->and($replacement->primaryOccurrence?->starts_at?->utc()->toDateTimeString())->toBe($newStart->utc()->toDateTimeString())
        ->and($source->fresh()->title)->toBe('Kuliah Asal')
        ->and($source->fresh()->slug)->toBe('kuliah-asal')
        ->and($source->fresh()->primaryOccurrence?->starts_at?->utc()->toDateTimeString())->not->toBe($newStart->utc()->toDateTimeString())
        ->and($replacement->registrations()->count())->toBe(0)
        ->and($replacement->savedBy()->count())->toBe(0);
});

it('finalizes a replacement atomically while preserving the original record and URL', function (): void {
    $admin = replacementWorkflowAdmin();
    $source = replacementWorkflowEvent([
        'title' => 'Kuliah Asal',
        'slug' => 'kuliah-asal-asal',
    ]);
    $replacement = app(CreateReplacementDraftAction::class)->handle($source, $admin, [
        'title' => 'Kuliah Pengganti',
    ]);

    $announcementId = app(FinalizeEventReplacementAction::class)->handle(
        source: $source,
        replacement: $replacement,
        actor: $admin,
        disposition: 'cancelled',
        publicMessage: 'Majlis ini dibatalkan dan diganti.',
        notify: false,
    );

    $source = $source->fresh();
    $replacement = $replacement->fresh();
    $announcement = EventChangeAnnouncement::query()->findOrFail($announcementId);

    expect((string) $source->status)->toBe('cancelled')
        ->and($source->title)->toBe('Kuliah Asal')
        ->and($source->slug)->toBe('kuliah-asal-asal')
        ->and((string) $replacement->status)->toBe('approved')
        ->and($replacement->published_at)->not->toBeNull()
        ->and($announcement->update_type)->toBe(EventChangeType::Cancelled)
        ->and($announcement->replacement_event_id)->toBe((string) $replacement->getKey())
        ->and($source->latestPublishedReplacementAnnouncement?->replacement_event_id)->toBe((string) $replacement->getKey());

    $this->get(route('events.show', $source))
        ->assertOk()
        ->assertSee('Kuliah Asal')
        ->assertSee(route('events.show', $replacement), false);
});

it('requires approval authority before finalizing a pending replacement event', function (): void {
    replacementWorkflowAdmin();
    $organizer = Institution::factory()->create(['status' => 'verified']);
    $actor = User::factory()->create();
    addTestMember($organizer, $actor, MemberRole::Admin);

    $source = replacementWorkflowEvent(['title' => 'Kuliah Sumber Skop']);
    $source->setPrimaryOrganizer($organizer);
    $replacement = replacementWorkflowEvent([
        'title' => 'Kuliah Pengganti Skop',
        'status' => 'pending',
        'published_at' => null,
    ]);
    $replacement->setPrimaryOrganizer($organizer);

    expect(fn () => app(FinalizeEventReplacementAction::class)->handle(
        source: $source,
        replacement: $replacement,
        actor: $actor,
        disposition: 'cancelled',
        notify: false,
    ))->toThrow(AuthorizationException::class)
        ->and((string) $source->fresh()->status)->toBe('approved')
        ->and((string) $replacement->fresh()->status)->toBe('pending');
});

it('exposes only currently eligible public change notices', function (): void {
    $admin = replacementWorkflowAdmin();
    $event = replacementWorkflowEvent(['title' => 'Kuliah Notis']);

    $create = function (array $attributes) use ($event, $admin): void {
        EventChangeAnnouncement::query()->create(array_replace([
            'event_id' => $event->id,
            'created_by_type' => $admin->getMorphClass(),
            'created_by_id' => $admin->getKey(),
            'update_type' => EventChangeType::Other,
            'severity' => EventChangeSeverity::Info,
            'message' => 'Notis',
            'visibility' => 'public',
            'published_at' => now()->subMinute(),
        ], $attributes));
    };

    $create(['message' => 'Visible notice']);
    $create(['message' => 'Private notice', 'visibility' => 'private']);
    $create(['message' => 'Future notice', 'published_at' => now()->addHour()]);
    $create(['message' => 'Window not started', 'starts_showing_at' => now()->addHour()]);
    $create(['message' => 'Window expired', 'stops_showing_at' => now()->subMinute()]);
    $create(['message' => 'Archived notice', 'archived_at' => now()]);

    $published = $event->fresh()->publishedChangeAnnouncements()->pluck('message')->all();

    expect($published)->toBe(['Visible notice'])
        ->and($event->fresh()->latestPublishedChangeAnnouncement?->message)->toBe('Visible notice');
});

it('rejects replacement targets that are unlisted, unapproved, or owned by another owner', function (): void {
    $admin = replacementWorkflowAdmin();
    $source = replacementWorkflowEvent(['title' => 'Kuliah Asal']);

    $unlisted = replacementWorkflowEvent(['title' => 'Kuliah Unlisted', 'visibility' => 'unlisted']);
    $pending = replacementWorkflowEvent(['title' => 'Kuliah Pending', 'status' => 'pending', 'published_at' => now()]);
    $foreignOwner = replacementWorkflowEvent([
        'title' => 'Kuliah Asing',
        'owner_type' => 'organization',
        'owner_id' => (string) Str::uuid(),
    ]);

    $futurePublication = replacementWorkflowEvent(['published_at' => now()->addDay()]);

    foreach ([$unlisted, $pending, $foreignOwner, $futurePublication] as $target) {
        expect(fn () => app(EventChangePublisher::class)->publish(
            eventId: (string) $source->getKey(),
            actorId: (string) $admin->getKey(),
            type: EventChangeType::ReplacementLinked,
            publicMessage: 'Ganti.',
            replacementEventId: (string) $target->getKey(),
            notify: false,
        ))->toThrow(ValidationException::class);
    }

    expect(EventChangeAnnouncement::query()->where('event_id', $source->id)->exists())->toBeFalse();
});

it('keeps first-exposure protection after a published event is returned to draft', function (): void {
    $admin = replacementWorkflowAdmin();
    $event = replacementWorkflowEvent([
        'title' => 'Kuliah Dilindungi',
        'status' => 'approved',
        'published_at' => now()->subDay(),
    ]);

    $moderation = app(ModerationService::class);
    $moderation->cancel($event, $admin, 'Temporary moderation action.');
    $moderation->revertToDraft($event->fresh(), $admin);

    $event->refresh();

    expect((string) $event->status)->toBe('draft')
        ->and(app(EventExposureProtection::class)->baseline($event))->not->toBeNull()
        ->and(app(EventChangeCoordinator::class)->preview($event, ['title' => 'Kuliah Baharu'])->decision)
        ->toBe(EventChangeDecision::ClarificationRequired);
});

it('blocks approving a contribution request that requires a replacement', function (): void {
    $admin = replacementWorkflowAdmin();
    $institution = Institution::factory()->create();
    $venue = Venue::factory()->create();
    $source = replacementWorkflowEvent([
        'title' => 'Kuliah Permohonan',
        'institution_id' => $institution->id,
        'default_venue_id' => null,
    ]);

    $request = ContributionRequest::factory()->create([
        'subject_type' => 'event',
        'entity_type' => $source->getMorphClass(),
        'entity_id' => (string) $source->getKey(),
        'proposed_data' => [
            'institution_id' => null,
            'venue_id' => (string) $venue->getKey(),
            'space_ids' => [],
        ],
        'original_data' => [
            'institution_id' => (string) $institution->getKey(),
            'venue_id' => null,
            'space_ids' => [],
        ],
    ]);

    expect(fn () => app(ContributionRequestLifecycle::class)->approve(
        (string) $request->getKey(),
        (string) $admin->getKey(),
    ))->toThrow(EventChangeReviewRequiredException::class)
        ->and($request->fresh()?->isPending())->toBeTrue()
        ->and($source->fresh()?->default_venue_id)->toBeNull()
        ->and($source->fresh()?->institution_id)->toBe($institution->id);
});

it('delivers one durable in-app change notice to committed users and excludes the acting admin', function (): void {
    $admin = replacementWorkflowAdmin();
    $event = replacementWorkflowEvent(['title' => 'Kuliah Notifikasi']);
    $committed = User::factory()->create();

    app(ManageInteractionsAction::class)->bookmark($committed, $event);
    app(ManageInteractionsAction::class)->bookmark($admin, $event);

    $announcementId = app(EventChangePublisher::class)->publish(
        eventId: (string) $event->getKey(),
        actorId: (string) $admin->getKey(),
        type: EventChangeType::Other,
        publicMessage: 'Maklumat majlis dikemas kini.',
        notify: false,
    );

    $notifier = app(EventChangeNoticeNotifier::class);
    $notifier->notify($announcementId);
    $notifier->notify($announcementId);

    $committedInbox = NotificationInbox::query()
        ->where('recipient_id', $committed->id)
        ->where('recipient_type', $committed->getMorphClass())
        ->get()
        ->filter(fn (NotificationInbox $inbox): bool => ($inbox->data['meta']['fingerprint'] ?? null) === 'event-change:'.$announcementId);

    $adminInbox = NotificationInbox::query()
        ->where('recipient_id', $admin->id)
        ->where('recipient_type', $admin->getMorphClass())
        ->get()
        ->filter(fn (NotificationInbox $inbox): bool => ($inbox->data['meta']['fingerprint'] ?? null) === 'event-change:'.$announcementId);

    expect($committedInbox)->toHaveCount(1)
        ->and($adminInbox)->toBeEmpty();
});

it('blocks package-level occurrence schedule edits from bypassing the change policy', function (): void {
    $admin = replacementWorkflowAdmin();
    $source = replacementWorkflowEvent(['title' => 'Kuliah Skop Pakej']);
    $occurrence = $source->primaryOccurrence;
    $originalStartsAt = $occurrence->starts_at?->utc()->toIso8601String();

    expect(fn () => app(UpdateEventOccurrenceAction::class)->handle($occurrence, [
        'starts_at' => Carbon\CarbonImmutable::instance($occurrence->starts_at)->addMinutes(15)->utc()->toIso8601String(),
    ]))->toThrow(EventChangeReviewRequiredException::class)
        ->and($occurrence->fresh()->starts_at?->utc()->toIso8601String())->toBe($originalStartsAt);
});

it('rejects a second outgoing replacement and unused duplicate replacement payloads', function (): void {
    $admin = replacementWorkflowAdmin();
    $source = replacementWorkflowEvent(['title' => 'Kuliah Asal Berganti']);
    $first = replacementWorkflowEvent(['title' => 'Kuliah Ganti Satu']);
    $second = replacementWorkflowEvent(['title' => 'Kuliah Ganti Dua']);

    app(EventChangePublisher::class)->publish(
        eventId: (string) $source->getKey(),
        actorId: (string) $admin->getKey(),
        type: EventChangeType::ReplacementLinked,
        publicMessage: 'Ganti pertama.',
        replacementEventId: (string) $first->getKey(),
        notify: false,
    );

    expect(fn () => app(EventChangePublisher::class)->publish(
        eventId: (string) $source->getKey(),
        actorId: (string) $admin->getKey(),
        type: EventChangeType::ReplacementLinked,
        publicMessage: 'Ganti kedua.',
        replacementEventId: (string) $second->getKey(),
        notify: false,
    ))->toThrow(ValidationException::class)
        ->and(DB::table('event_updates')->where('event_id', $source->id)->whereNotNull('replacement_event_id')->count())->toBe(1);
});

it('preserves distinct session schedules without copying private links or cancelled sessions', function (): void {
    $admin = replacementWorkflowAdmin();
    $source = replacementWorkflowEvent();
    $source->links()->create(['link_type' => 'streaming', 'url' => 'https://example.org/private', 'label' => 'Private', 'visibility' => 'private']);
    $session = app(AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction::class)->handle($source->primaryOccurrence, [
        'title' => 'Panel discussion',
        'starts_at' => $source->starts_at->addMinutes(20),
        'ends_at' => $source->starts_at->addMinutes(40),
        'metadata' => ['private' => 'token'],
    ]);
    app(AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction::class)->handle($source->primaryOccurrence, [
        'title' => 'Cancelled session',
        'status' => 'cancelled',
        'starts_at' => $source->starts_at->addHour(),
    ]);

    $draft = app(CreateReplacementDraftAction::class)->handle($source, $admin, [
        'starts_at' => $source->starts_at->addDays(2)->toIso8601String(),
        'ends_at' => $source->ends_at->addDays(2)->toIso8601String(),
    ]);

    expect($draft->links()->count())->toBe(0);
    $copy = $draft->primaryOccurrence->sessions()->sole();
    expect($copy->title)->toBe('Panel discussion')
        ->and($copy->starts_at->equalTo($session->starts_at->addDays(2)))->toBeTrue()
        ->and($copy->ends_at->equalTo($session->ends_at->addDays(2)))->toBeTrue()
        ->and($copy->metadata)->toBeNull();
});

it('keeps a finalized outgoing replacement locked when its notice expires', function (): void {
    $admin = replacementWorkflowAdmin();
    $source = replacementWorkflowEvent();
    $replacement = replacementWorkflowEvent();
    $publisher = app(EventChangePublisher::class);
    $id = $publisher->publish($source->id, $admin->id, EventChangeType::ReplacementLinked, null, replacementEventId: $replacement->id, notify: false);
    EventChangeAnnouncement::query()->findOrFail($id)->update(['stops_showing_at' => now()->subMinute()]);

    expect($source->fresh()->latestPublishedReplacementAnnouncement)->toBeNull()
        ->and($publisher->publish($source->id, $admin->id, EventChangeType::ReplacementLinked, null, replacementEventId: $replacement->id, notify: false))
        ->toBe($id)
        ->and(DB::table('event_updates')->where('event_id', $source->id)->whereNotNull('replacement_event_id')->count())->toBe(1)
        ->and(app(EventChangeCoordinator::class)->preview($source, ['title' => 'Changed'])->decision)->toBe(EventChangeDecision::Blocked);
});

it('excludes withdrawn responses and refunded registrations from change notices', function (): void {
    $admin = replacementWorkflowAdmin();
    $event = replacementWorkflowEvent();
    $withdrawn = User::factory()->create();
    $withdrawn->respond($event, 'going');
    $withdrawn->cancelResponse($event);
    $refunded = User::factory()->create();
    App\Features\Registration\Models\Registration::factory()->for($event)->forRegistrant($refunded)->create(['status' => 'refunded']);

    $id = app(EventChangePublisher::class)->publish($event->id, $admin->id, EventChangeType::Other, 'Changed', notify: false);
    app(EventChangeNoticeNotifier::class)->notify($id);

    expect(NotificationInbox::query()->whereIn('recipient_id', [$withdrawn->id, $refunded->id])->where('data->meta->fingerprint', 'event-change:'.$id)->count())->toBe(0)
        ->and(app(EventChangeCoordinator::class)->preview($event, [])->audience->totalRecipientCount)->toBe(0);
});

it('blocks direct lifecycle reschedules of a protected occurrence', function (): void {
    $event = replacementWorkflowEvent();
    $occurrence = $event->primaryOccurrence;
    expect(fn () => $occurrence->reschedule($occurrence->starts_at->addDay(), $occurrence->ends_at->addDay()))
        ->toThrow(EventChangeReviewRequiredException::class);
});

it('persists a confirmed contribution in UTC and enforces cumulative drift against first exposure', function (): void {
    $admin = replacementWorkflowAdmin();
    $start = now()->addDays(4)->setTime(4, 0);
    $event = replacementWorkflowEvent(['starts_at' => $start, 'ends_at' => $start->copy()->addHours(2)]);
    $writer = app(App\Features\Contributions\Api\ContributionDirectUpdates::class);
    $confirmation = new App\Features\Events\Api\Data\EventChangeConfirmation(confirmed: true, notify: false);
    $apply = fn (int $minutes) => $writer->apply($admin->id, 'event', $event->id, [
        'starts_at' => $start->copy()->addMinutes($minutes)->toDateTimeString(),
    ], changeConfirmation: $confirmation);

    $apply(35);
    expect($event->fresh()->starts_at->equalTo($start->copy()->addMinutes(35)))->toBeTrue()
        ->and(fn () => $apply(65))->toThrow(EventChangeReviewRequiredException::class)
        ->and($event->changeAnnouncements()->count())->toBe(1)
        ->and(app(EventExposureProtection::class)->baseline($event)->startsAt->equalTo($start))->toBeTrue();
});

it('allows scoped event owners to publish a replacement draft and denies outsiders', function (): void {
    replacementWorkflowAdmin();
    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    $source = replacementWorkflowEvent();
    addTestMember($source, $owner, MemberRole::Owner);
    $draft = app(CreateReplacementDraftAction::class)->handle($source, $owner);

    expect(fn () => app(FinalizeEventReplacementAction::class)->handle($source, $draft, $outsider, notify: false))
        ->toThrow(AuthorizationException::class)
        ->and((string) $draft->fresh()->status)->toBe('draft')
        ->and((string) $source->fresh()->status)->toBe('approved');

    $announcementId = app(FinalizeEventReplacementAction::class)->handle($source, $draft, $owner, notify: false);

    expect($announcementId)->toBeString()
        ->and((string) $source->fresh()->status)->toBe('cancelled')
        ->and((string) $draft->fresh()->status)->toBe('approved');
});

it('returns the same replacement draft and finalization for identical retries', function (): void {
    $admin = replacementWorkflowAdmin();
    $source = replacementWorkflowEvent(['title' => 'Kuliah Idempoten']);
    $changes = ['title' => 'Kuliah Idempoten Pengganti', 'description' => 'Sama'];

    $first = app(CreateReplacementDraftAction::class)->handle($source, $admin, $changes, 'replacement-retry-1');
    $second = app(CreateReplacementDraftAction::class)->handle($source->fresh(), $admin, $changes, 'replacement-retry-1');

    expect((string) $second->getKey())->toBe((string) $first->getKey())
        ->and(Event::query()->where('title', 'Kuliah Idempoten Pengganti')->count())->toBe(1);

    $firstAnnouncement = app(FinalizeEventReplacementAction::class)->handle($source, $first, $admin, disposition: 'cancelled', notify: false);
    $retryAnnouncement = app(FinalizeEventReplacementAction::class)->handle($source->fresh(), $first->fresh(), $admin, disposition: 'cancelled', notify: false);

    expect($retryAnnouncement)->toBe($firstAnnouncement);
});

it('prevents direct change announcements from moving the venue of an exposed event', function (): void {
    $admin = replacementWorkflowAdmin();
    $event = replacementWorkflowEvent(['institution_id' => Institution::factory()->create()->id, 'default_venue_id' => null]);
    $venue = Venue::factory()->create();

    expect(fn () => app(EventChangePublisher::class)->publish(
        $event->id, $admin->id, EventChangeType::LocationChanged, 'Moving',
        changes: ['venue_id' => $venue->id, 'space_ids' => []], notify: false,
    ))->toThrow(EventChangeReviewRequiredException::class)
        ->and($event->fresh()->default_venue_id)->toBeNull()
        ->and($event->changeAnnouncements()->count())->toBe(0);
});

it('stores the full public notice without overflowing the announcement title', function (): void {
    $admin = replacementWorkflowAdmin();
    $event = replacementWorkflowEvent();
    $message = str_repeat('Long notice. ', 50).'Done.';
    $id = app(EventChangePublisher::class)->publish($event->id, $admin->id, EventChangeType::Other, $message, notify: false);
    $announcement = EventChangeAnnouncement::query()->findOrFail($id);

    expect($announcement->message)->toBe($message)
        ->and(mb_strlen($announcement->title))->toBeLessThanOrEqual(255);
});

it('authorizes admin updates before evaluating changes to the locked event', function (): void {
    $event = replacementWorkflowEvent();
    $actor = User::factory()->create();

    expect(fn () => app(App\Features\Events\Api\AdminEventWriter::class)->save(['title' => 'Override'], $actor->id, $event->id))
        ->toThrow(AuthorizationException::class)
        ->and($event->fresh()->title)->toBe($event->title);
});

it('postpones and cancels all active occurrences while preserving completed history', function (): void {
    $admin = replacementWorkflowAdmin();
    $event = replacementWorkflowEvent();
    $creator = app(AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction::class);
    $delayed = $creator->handle($event, [
        'title' => 'Delayed',
        'starts_at' => now()->addDays(10),
        'status' => 'delayed',
    ]);
    $completed = $creator->handle($event, [
        'title' => 'Completed',
        'starts_at' => now()->subDays(10),
        'status' => 'completed',
    ]);
    $publisher = app(EventChangePublisher::class);
    $publisher->publish($event->id, $admin->id, EventChangeType::Postponed, 'Postponed', notify: false);

    expect((string) $delayed->fresh()->status)->toBe('postponed')
        ->and($event->occurrences()->where('status', 'postponed')->count())->toBe(2);
    $publisher->publish($event->id, $admin->id, EventChangeType::Cancelled, 'Cancelled', notify: false);

    expect((string) $completed->fresh()->status)->toBe('completed')
        ->and($event->occurrences()->where('status', 'cancelled')->count())->toBe(2);
});

it('checks a session against its own time and capacity rather than the primary occurrence', function (): void {
    $event = replacementWorkflowEvent();
    $session = app(AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction::class)->handle($event->primaryOccurrence, [
        'title' => 'Discussion',
        'starts_at' => $event->starts_at->addMinutes(30),
        'ends_at' => $event->starts_at->addHour(),
        'capacity' => 25,
    ]);
    $writer = app(App\Features\Events\Actions\Schedule\SaveSessionAction::class);
    $save = fn (array $changes) => $writer->handle($event, $event->primaryOccurrence->id, $changes, $session->id);

    expect($save(['starts_at' => $session->starts_at, 'capacity' => 25])->id)->toBe($session->id)
        ->and(fn () => $save(['starts_at' => $event->starts_at]))->toThrow(EventChangeReviewRequiredException::class)
        ->and(fn () => $save(['capacity' => null]))->toThrow(EventChangeReviewRequiredException::class)
        ->and($session->fresh()->capacity)->toBe(25)
        ->and($session->fresh()->starts_at->equalTo($session->starts_at))->toBeTrue();
});

it('retires the original schedule when linking a replacement directly and prevents reopening it', function (): void {
    $admin = replacementWorkflowAdmin();
    $source = replacementWorkflowEvent();
    $replacement = replacementWorkflowEvent();

    app(EventChangePublisher::class)->publish($source->id, $admin->id, EventChangeType::ReplacementLinked, null, replacementEventId: $replacement->id, notify: false);

    expect((string) $source->fresh()->status)->toBe('cancelled')
        ->and((string) $source->primaryOccurrence->fresh()->status)->toBe('cancelled')
        ->and(fn () => app(ModerationService::class)->revertToDraft($source->fresh(), $admin))->toThrow(ValidationException::class)
        ->and((string) $source->fresh()->status)->toBe('cancelled');
});

it('reuses the cancellation announcement on an identical retry', function (): void {
    $admin = replacementWorkflowAdmin();
    $event = replacementWorkflowEvent();
    $cancel = fn () => app(EventChangePublisher::class)->publish($event->id, $admin->id, EventChangeType::Cancelled, 'Cancelled', notify: false);

    $id = $cancel();

    expect($cancel())->toBe($id)
        ->and($event->changeAnnouncements()->count())->toBe(1);
});

it('protects occurrence and session titles from unreviewed schedule edits', function (): void {
    $event = replacementWorkflowEvent();
    $occurrence = $event->primaryOccurrence;
    $session = app(AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Panel discussion',
        'starts_at' => $event->starts_at->addMinutes(10),
    ]);

    expect(fn () => app(UpdateEventOccurrenceAction::class)->handle($occurrence, ['title' => 'Different subject']))
        ->toThrow(EventChangeReviewRequiredException::class)
        ->and(fn () => app(AIArmada\Events\Features\Catalog\Actions\UpdateEventSessionAction::class)->handle($session, ['title' => 'Different subject']))
        ->toThrow(EventChangeReviewRequiredException::class)
        ->and($occurrence->fresh()->title)->toBe($occurrence->title)
        ->and($session->fresh()->title)->toBe('Panel discussion');
});

it('preserves an exposed slug before the first baseline is captured', function (): void {
    $source = replacementWorkflowEvent(['status' => 'draft', 'published_at' => null, 'slug' => 'saved-event']);
    app(ManageInteractionsAction::class)->bookmark(User::factory()->create(), $source);

    $source->update(['title' => 'Updated subject']);
    app(App\Features\Events\Actions\Authoring\GenerateEventSlugAction::class)->syncEventSlugsForTitle('Updated subject');

    expect($source->fresh()->slug)->toBe('saved-event');
});

it('requires review for a domain-only edit and records the confirmed topic change', function (): void {
    $admin = replacementWorkflowAdmin();
    $event = replacementWorkflowEvent();
    $old = submitEventTerm('domain')->getKey();
    $new = submitEventTerm('domain')->getKey();
    app(App\Features\Events\Actions\Authoring\SyncEventClassificationsAction::class)->handle($event, ['domain_tags' => [$old]]);
    $changes = ['domain_tags' => [$new]];
    $writer = app(App\Features\Contributions\Api\ContributionDirectUpdates::class);

    expect(fn () => $writer->apply($admin->id, 'event', $event->id, $changes))
        ->toThrow(EventChangeReviewRequiredException::class)
        ->and($event->classifications()->where('taxonomy_code', 'domain')->sole()->event_term_id)->toBe($old);

    $writer->apply($admin->id, 'event', $event->id, $changes, changeConfirmation: new App\Features\Events\Api\Data\EventChangeConfirmation(
        confirmed: true,
        notify: false,
        resolution: 'same_event',
    ));

    expect($event->classifications()->where('taxonomy_code', 'domain')->sole()->event_term_id)->toBe($new)
        ->and($event->changeAnnouncements()->sole()->update_type)->toBe(EventChangeType::TopicChanged);
});
