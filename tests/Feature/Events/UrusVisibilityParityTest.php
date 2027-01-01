<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\FilamentEvents\Resources\EventRegistrationParticipantResource;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\EntryPoints\Admin\Member\EventMemberResourceHooks;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Models\Person;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;

it('scopes Urus event visibility to the selected workspace and excludes incidental involvements', function (): void {
    $user = User::factory()->create();
    $memberInstitution = Institution::factory()->create(['status' => 'verified']);
    $unrelatedInstitution = Institution::factory()->create(['status' => 'verified']);
    $speakerPerson = Person::factory()->create(['status' => 'verified']);

    addTestMember($memberInstitution, $user, MemberRole::Admin);
    addTestMember($speakerPerson, $user, MemberRole::Viewer);

    $institutionEvent = Event::factory()->create([
        'status' => 'approved',
        'institution_id' => (string) $memberInstitution->getKey(),
    ]);

    $organizerEvent = Event::factory()->create(['status' => 'approved']);
    $organizerEvent->setPrimaryOrganizer($speakerPerson);

    $speakerEvent = Event::factory()->create(['status' => 'approved']);
    EventKeyPerson::query()->create([
        'event_id' => (string) $speakerEvent->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => (string) $speakerPerson->getKey(),
        'role_code' => 'speaker',
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $incidentalEvent = Event::factory()->create([
        'status' => 'approved',
        'institution_id' => (string) $unrelatedInstitution->getKey(),
    ]);
    EventKeyPerson::query()->create([
        'event_id' => (string) $incidentalEvent->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => (string) $speakerPerson->getKey(),
        'role_code' => 'moderator',
        'is_primary' => false,
        'sort_order' => 1,
        'visibility' => 'public',
    ]);
    EventKeyPerson::query()->create([
        'event_id' => (string) $incidentalEvent->getKey(),
        'involveable_type' => (new Institution)->getMorphClass(),
        'involveable_id' => (string) $memberInstitution->getKey(),
        'role_code' => 'supporter',
        'is_primary' => false,
        'sort_order' => 2,
        'visibility' => 'public',
    ]);

    $unrelatedEvent = Event::factory()->create([
        'status' => 'approved',
        'institution_id' => (string) $unrelatedInstitution->getKey(),
    ]);

    $events = [$institutionEvent, $organizerEvent, $speakerEvent, $incidentalEvent, $unrelatedEvent];
    foreach ($events as $index => $event) {
        Registration::factory()
            ->for($event)
            ->withPrimaryParticipant("Visibility Participant {$index}", "visibility-{$index}@example.test")
            ->create(['status' => 'confirmed']);
    }

    $this->actingAs($user);
    activateUrusTenant($memberInstitution);

    $institutionEventIds = Event::query()
        ->pluck('id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->sort()
        ->values()
        ->all();

    expect($institutionEventIds)->toBe([(string) $institutionEvent->getKey()]);

    activateUrusTenant($speakerPerson);

    $sortedIds = static fn (iterable $ids): array => collect($ids)
        ->map(static fn (mixed $id): string => (string) $id)
        ->sort()
        ->values()
        ->all();

    $personEventIds = $sortedIds(Event::query()->pluck('id'));

    $participantEventIds = $sortedIds(
        EventRegistrationParticipantResource::getEloquentQuery()->pluck('event_id')->unique(),
    );

    $expectedPersonEventIds = $sortedIds([$organizerEvent->getKey(), $speakerEvent->getKey()]);

    expect($personEventIds)->toBe($expectedPersonEventIds)
        ->and($participantEventIds)->toBe($expectedPersonEventIds);

    Filament::setCurrentPanel('admin');
    Filament::setTenant(null, isQuiet: true);

    $memberEventIds = app(EventMemberResourceHooks::class)
        ->queryFor(EventResource::class)
        ->pluck('events.id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->sort()
        ->values()
        ->all();

    expect($memberEventIds)->toBe($sortedIds([
        $institutionEvent->getKey(),
        $organizerEvent->getKey(),
        $speakerEvent->getKey(),
    ]));

    app(MembershipCommands::class)->removeMember(
        MemberSubjectType::Institution,
        (string) $memberInstitution->getKey(),
        (string) $user->getKey(),
    );

    activateUrusTenant($speakerPerson);

    expect($sortedIds(Event::query()->pluck('id')))->toBe($expectedPersonEventIds);
});

it('does not allow listed speaker reviewers to create occurrences outside moderation', function (): void {
    $reviewer = User::factory()->create();
    $speaker = Person::factory()->create(['status' => 'verified']);
    addTestMember($speaker, $reviewer, MemberRole::Admin);

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
    ]);
    EventKeyPerson::query()->create([
        'event_id' => (string) $event->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => (string) $speaker->getKey(),
        'role_code' => 'speaker',
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $this->actingAs($reviewer);
    activateUrusTenant($speaker);

    expect(fn () => app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Unauthorized Occurrence',
        'starts_at' => now()->addDays(5),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]))->toThrow(AuthorizationException::class);
});

it('downgrading a reviewer role removes submission review access immediately', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = Event::factory()->create([
        'status' => 'pending',
        'institution_id' => (string) $institution->getKey(),
    ]);
    $submission = App\Features\Events\Models\EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => 'pending',
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Downgrade Submitter', 'submission_kind' => 'event'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);

    addTestMember($institution, $user, MemberRole::Admin);
    expect(Gate::forUser($user)->allows('update', $submission))->toBeTrue();

    app(MembershipCommands::class)->changeMemberRole(
        MemberSubjectType::Institution,
        (string) $institution->getKey(),
        (string) $user->getKey(),
        MemberRole::Editor->value,
    );
    expect(Gate::forUser($user)->allows('update', $submission))->toBeFalse();

    app(MembershipCommands::class)->removeMember(
        MemberSubjectType::Institution,
        (string) $institution->getKey(),
        (string) $user->getKey(),
    );
    expect(Gate::forUser($user)->allows('update', $submission))->toBeFalse()
        ->and(Gate::forUser($user)->allows('viewAny', AIarmada\Events\Platform\ModelResolver::submissionClass()))->toBeFalse();
});
