<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Changes\Models\EventChangeLog;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\FilamentEvents\Resources\EventRegistrationParticipantResource;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Models\Organization;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Actions\Submission\EnsureSubmissionApprovalRequestAction;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * @return array{occurrence: EventOccurrence, session: EventSession, registration: Registration, participant: mixed, attendance: EventAttendance, change_log: EventChangeLog}
 */
function urusViewsEventGraph(Event $event, string $prefix): array
{
    $occurrence = EventOccurrence::factory()->for($event)->create([
        'title' => $prefix.' Occurrence',
        'slug' => Str::slug($prefix).'-occurrence-'.Str::lower(Str::random(5)),
    ]);

    $session = EventSession::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'title' => $prefix.' Session',
        'slug' => Str::slug($prefix).'-session-'.Str::lower(Str::random(5)),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'scheduled',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'sort_order' => 1,
    ]);

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant($prefix.' Participant', Str::slug($prefix).'@example.test')
        ->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();

    $attendance = EventAttendance::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'event_registration_id' => $registration->getKey(),
        'attendance_type' => 'in_person',
        'checked_in_at' => now(),
    ]);

    $changeLog = EventChangeLog::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'subject_type' => 'event',
        'subject_id' => (string) $event->getKey(),
        'change_type' => 'updated',
        'change_category' => 'details',
        'impact_level' => 'minor',
        'visibility' => 'public',
        'changed_at' => now(),
    ]);

    return [
        'occurrence' => $occurrence,
        'session' => $session,
        'registration' => $registration,
        'participant' => $participant,
        'attendance' => $attendance,
        'change_log' => $changeLog,
    ];
}

/**
 * @return array{event: Event, submission: EventSubmission, request: EventApprovalRequest}
 */
function urusViewsPendingApproval(Institution|Person|Organization|Event $subject, string $title): array
{
    return OwnerContext::withOwner(null, function () use ($subject, $title): array {
        $attributes = [
            'title' => $title,
            'status' => 'pending',
            'visibility' => 'public',
        ];

        if ($subject instanceof Institution) {
            $attributes['institution_id'] = (string) $subject->getKey();
        }

        if ($subject instanceof Organization) {
            $attributes['owner_type'] = $subject->getMorphClass();
            $attributes['owner_id'] = (string) $subject->getKey();
        }

        $event = Event::factory()->create($attributes);

        if ($subject instanceof Institution || $subject instanceof Person) {
            OwnerContext::withOwner(null, fn () => $event->setPrimaryOrganizer($subject));
        }

        $submission = EventSubmission::factory()->for($event)->create();
        $request = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());

        expect($request)->toBeInstanceOf(EventApprovalRequest::class);

        return ['event' => $event, 'submission' => $submission, 'request' => $request];
    });
}

function urusViewsContribution(mixed $entity, ContributionSubjectType $subjectType, User $proposer): ContributionRequest
{
    return ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => $subjectType,
        'entity_type' => $entity->getMorphClass(),
        'entity_id' => (string) $entity->getKey(),
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);
}

it('renders every permitted institution urus surface with strictly scoped content', function (): void {
    $actor = User::factory()->create();
    $other = User::factory()->create();

    $institution = Institution::factory()->create(['name' => 'Alpha Institution', 'status' => 'verified']);
    $outsideInstitution = Institution::factory()->create(['name' => 'Omega Institution', 'status' => 'verified']);
    addTestMember($institution, $actor, MemberRole::Owner);

    $event = Event::factory()->create([
        'title' => 'Alpha Institution Event',
        'status' => 'approved',
        'visibility' => 'public',
        'institution_id' => (string) $institution->getKey(),
        'published_at' => now()->subHour(),
    ]);
    OwnerContext::withOwner(null, fn () => $event->setPrimaryOrganizer($institution));
    $graph = urusViewsEventGraph($event, 'Alpha');

    $outsideEvent = Event::factory()->create([
        'title' => 'Omega Outside Event',
        'status' => 'approved',
        'visibility' => 'public',
        'institution_id' => (string) $outsideInstitution->getKey(),
        'published_at' => now()->subHour(),
    ]);
    OwnerContext::withOwner(null, fn () => $outsideEvent->setPrimaryOrganizer($outsideInstitution));
    $outsideGraph = urusViewsEventGraph($outsideEvent, 'Omega');

    $pending = urusViewsPendingApproval($institution, 'Alpha Pending Approval');
    $outsidePending = urusViewsPendingApproval($outsideInstitution, 'Omega Pending Approval');

    $contribution = urusViewsContribution($event, ContributionSubjectType::Event, $other);
    $outsideContribution = urusViewsContribution($outsideEvent, ContributionSubjectType::Event, $other);

    $tenant = activateUrusTenant($institution);
    $this->actingAs($actor);
    $t = (string) $tenant->getKey();

    $urls = [
        '/dashboard' => '/urus/'.$t.'/dashboard',
        '/events' => '/urus/'.$t.'/events',
        '/events/create' => '/urus/'.$t.'/events/create',
        '/events/'.$event->getKey() => '/urus/'.$t.'/events/'.$event->getKey(),
        '/events/'.$event->getKey().'/edit' => '/urus/'.$t.'/events/'.$event->getKey().'/edit',
        '/events/public-preview' => '/urus/'.$t.'/events/public-preview/'.$event->getKey(),
        '/event-occurrences' => '/urus/'.$t.'/event-occurrences',
        '/event-occurrences/create' => '/urus/'.$t.'/event-occurrences/create',
        '/event-occurrences/view' => '/urus/'.$t.'/event-occurrences/'.$graph['occurrence']->getKey(),
        '/event-occurrences/edit' => '/urus/'.$t.'/event-occurrences/'.$graph['occurrence']->getKey().'/edit',
        '/event-sessions' => '/urus/'.$t.'/event-sessions',
        '/event-sessions/create' => '/urus/'.$t.'/event-sessions/create',
        '/event-sessions/view' => '/urus/'.$t.'/event-sessions/'.$graph['session']->getKey(),
        '/event-sessions/edit' => '/urus/'.$t.'/event-sessions/'.$graph['session']->getKey().'/edit',
        '/event-registrations' => '/urus/'.$t.'/event-registrations',
        '/event-registrations/view' => '/urus/'.$t.'/event-registrations/'.$graph['registration']->getKey(),
        '/event-registration-participants' => '/urus/'.$t.'/event-registration-participants',
        '/event-registration-participants/view' => '/urus/'.$t.'/event-registration-participants/'.$graph['participant']->getKey(),
        '/event-attendances' => '/urus/'.$t.'/event-attendances',
        '/event-attendances/view' => '/urus/'.$t.'/event-attendances/'.$graph['attendance']->getKey(),
        '/event-change-logs' => '/urus/'.$t.'/event-change-logs',
        '/event-change-logs/view' => '/urus/'.$t.'/event-change-logs/'.$graph['change_log']->getKey(),
        '/events/approvals' => '/urus/'.$t.'/events/approvals',
        '/events/check-in' => '/urus/'.$t.'/events/check-in',
        '/contribution-requests' => '/urus/'.$t.'/contribution-requests',
        '/contribution-requests/view' => '/urus/'.$t.'/contribution-requests/'.$contribution->getKey(),
        '/institutions' => '/urus/'.$t.'/institutions',
        '/institutions/view' => '/urus/'.$t.'/institutions/'.$institution->getKey(),
        '/institutions/edit' => '/urus/'.$t.'/institutions/'.$institution->getKey().'/edit',
    ];

    foreach ($urls as $url) {
        $this->get($url)->assertSuccessful();
    }

    $this->get('/urus/'.$t.'/workspace')->assertNotFound();

    $this->get($urls['/dashboard'])
        ->assertSee('Events Needing Approval')
        ->assertSee('Alpha Pending Approval')
        ->assertDontSee('Omega Pending Approval');

    $this->get($urls['/events'])
        ->assertSee('Alpha Institution Event')
        ->assertSee('Alpha Pending Approval')
        ->assertDontSee('Omega Outside Event')
        ->assertDontSee('Omega Pending Approval');

    $this->get($urls['/events/'.$event->getKey()])
        ->assertSee('Alpha Institution Event')
        ->assertDontSee('Omega Outside Event');

    $this->get($urls['/events/'.$event->getKey().'/edit'])
        ->assertSee('Primary organizer')
        ->assertSee('Alpha Institution Event')
        ->assertDontSee('From Template');

    $this->get($urls['/events/create'])
        ->assertSee('Primary organizer')
        ->assertDontSee('From Template');

    $this->get($urls['/events/public-preview'])
        ->assertSee('Alpha Institution Event')
        ->assertDontSee('Omega Outside Event');

    $this->get($urls['/event-occurrences'])
        ->assertSee('Alpha Occurrence')
        ->assertDontSee('Omega Occurrence');

    $this->get($urls['/event-sessions'])
        ->assertSee('Alpha Session')
        ->assertDontSee('Omega Session');

    $this->get($urls['/event-registrations'])
        ->assertSee($graph['registration']->registration_no)
        ->assertDontSee($outsideGraph['registration']->registration_no);

    $this->get($urls['/event-registration-participants'])
        ->assertSee('Alpha Participant')
        ->assertDontSee('Omega Participant');

    $this->get($urls['/event-attendances'])
        ->assertSee('Alpha Institution Event')
        ->assertDontSee('Omega Outside Event');

    $this->get($urls['/event-change-logs'])
        ->assertSee('Alpha Institution Event')
        ->assertDontSee('Omega Outside Event');

    $this->get($urls['/events/approvals'])
        ->assertSee((string) $pending['submission']->getKey())
        ->assertDontSee((string) $outsidePending['submission']->getKey());

    $this->get($urls['/contribution-requests'])
        ->assertSee('Alpha Institution Event')
        ->assertDontSee('Omega Outside Event');

    $this->get($urls['/contribution-requests/view'])
        ->assertSee('Alpha Institution Event')
        ->assertDontSee('Omega Outside Event');

    $this->get($urls['/institutions'])
        ->assertSee('Alpha Institution')
        ->assertDontSee('Omega Institution');

    $this->get($urls['/institutions/view'])
        ->assertSee('Alpha Institution')
        ->assertDontSee('Omega Institution');

    $this->get($urls['/institutions/edit'])
        ->assertSee('Alpha Institution')
        ->assertDontSee('Omega Institution');

    expect($outsideContribution->exists)->toBeTrue();
});

it('renders every permitted person, organization, reference and direct event surface with boundaries', function (): void {
    $actor = User::factory()->create();
    $other = User::factory()->create();

    $person = Person::factory()->create(['name' => 'Person Speaker Workspace', 'status' => 'verified']);
    $outsidePerson = Person::factory()->create(['name' => 'Outside Speaker', 'status' => 'verified']);
    addTestMember($person, $actor, MemberRole::Owner);

    $reference = Reference::factory()->create(['title' => 'Reference Workspace', 'slug' => 'reference-workspace']);
    addTestMember($reference, $actor, MemberRole::Admin);

    $directEvent = Event::factory()->create(['title' => 'Direct Event Workspace', 'status' => 'approved', 'visibility' => 'public', 'published_at' => now()->subHour()]);
    addTestMember($directEvent, $actor, MemberRole::Owner);

    $organization = OwnerContext::withOwner(null, fn () => CreateOrganizationAction::make()->handle($actor, ['name' => 'Organization Workspace']));

    $personEvent = Event::factory()->create(['title' => 'Person Workspace Event', 'status' => 'approved', 'visibility' => 'public', 'institution_id' => null, 'published_at' => now()->subHour()]);
    OwnerContext::withOwner(null, fn () => $personEvent->setPrimaryOrganizer($person));
    $personGraph = urusViewsEventGraph($personEvent, 'Person');

    $organizationEvent = Event::factory()->create([
        'title' => 'Organization Workspace Event',
        'status' => 'approved',
        'visibility' => 'public',
        'institution_id' => null,
        'owner_type' => $organization->getMorphClass(),
        'owner_id' => (string) $organization->getKey(),
        'published_at' => now()->subHour(),
    ]);
    $organizationGraph = urusViewsEventGraph($organizationEvent, 'Organization');

    $outsideEvent = Event::factory()->create(['title' => 'Unrelated Workspace Event', 'status' => 'approved', 'visibility' => 'public', 'institution_id' => null, 'published_at' => now()->subHour()]);
    OwnerContext::withOwner(null, fn () => $outsideEvent->setPrimaryOrganizer($outsidePerson));

    $personPending = urusViewsPendingApproval($person, 'Person Pending Approval');
    $organizationPending = urusViewsPendingApproval($organization, 'Organization Pending Approval');
    $directPending = urusViewsPendingApproval($directEvent, 'Direct Event Pending');

    $personContribution = urusViewsContribution($personEvent, ContributionSubjectType::Event, $other);
    $organizationContribution = urusViewsContribution($organizationEvent, ContributionSubjectType::Event, $other);
    $referenceContribution = urusViewsContribution($reference, ContributionSubjectType::Reference, $other);
    $directContribution = urusViewsContribution($directEvent, ContributionSubjectType::Event, $other);

    $personTenant = (string) activateUrusTenant($person)->getKey();
    $this->actingAs($actor);

    foreach ([
        '/urus/'.$personTenant.'/dashboard',
        '/urus/'.$personTenant.'/events',
        '/urus/'.$personTenant.'/events/create',
        '/urus/'.$personTenant.'/events/'.$personEvent->getKey(),
        '/urus/'.$personTenant.'/events/'.$personEvent->getKey().'/edit',
        '/urus/'.$personTenant.'/events/public-preview/'.$personEvent->getKey(),
        '/urus/'.$personTenant.'/event-occurrences',
        '/urus/'.$personTenant.'/event-sessions',
        '/urus/'.$personTenant.'/event-registrations',
        '/urus/'.$personTenant.'/event-registration-participants',
        '/urus/'.$personTenant.'/event-attendances',
        '/urus/'.$personTenant.'/event-change-logs',
        '/urus/'.$personTenant.'/events/approvals',
        '/urus/'.$personTenant.'/events/check-in',
        '/urus/'.$personTenant.'/contribution-requests',
        '/urus/'.$personTenant.'/contribution-requests/'.$personContribution->getKey(),
        '/urus/'.$personTenant.'/persons',
        '/urus/'.$personTenant.'/persons/'.$person->getKey(),
        '/urus/'.$personTenant.'/persons/'.$person->getKey().'/edit',
    ] as $url) {
        $this->get($url)->assertSuccessful();
    }

    $this->get('/urus/'.$personTenant.'/dashboard')->assertSee('Person Pending Approval')->assertDontSee('Organization Pending Approval');
    $this->get('/urus/'.$personTenant.'/events')
        ->assertSee('Person Workspace Event')
        ->assertDontSee('Organization Workspace Event')
        ->assertDontSee('/urus/'.$personTenant.'/events/'.$directEvent->getKey(), false);
    $this->get('/urus/'.$personTenant.'/events/approvals')->assertSee((string) $personPending['submission']->getKey());
    $this->get('/urus/'.$personTenant.'/institutions')->assertForbidden();
    $this->get('/urus/'.$personTenant.'/references')->assertForbidden();
    $this->get('/urus/'.$personTenant.'/organization')->assertForbidden();
    $this->get('/urus/'.$personTenant.'/workspace')->assertNotFound();

    $organizationTenant = (string) activateUrusTenant($organization)->getKey();

    foreach ([
        '/urus/'.$organizationTenant.'/dashboard',
        '/urus/'.$organizationTenant.'/workspace',
        '/urus/'.$organizationTenant.'/organization',
        '/urus/'.$organizationTenant.'/organization/'.$organization->getKey(),
        '/urus/'.$organizationTenant.'/organization/'.$organization->getKey().'/edit',
        '/urus/'.$organizationTenant.'/events',
        '/urus/'.$organizationTenant.'/events/create',
        '/urus/'.$organizationTenant.'/events/'.$organizationEvent->getKey(),
        '/urus/'.$organizationTenant.'/events/'.$organizationEvent->getKey().'/edit',
        '/urus/'.$organizationTenant.'/events/public-preview/'.$organizationEvent->getKey(),
        '/urus/'.$organizationTenant.'/event-occurrences',
        '/urus/'.$organizationTenant.'/events/approvals',
        '/urus/'.$organizationTenant.'/events/check-in',
        '/urus/'.$organizationTenant.'/contribution-requests',
        '/urus/'.$organizationTenant.'/contribution-requests/'.$organizationContribution->getKey(),
    ] as $url) {
        $this->get($url)->assertSuccessful();
    }

    $this->get('/urus/'.$organizationTenant.'/workspace')->assertSee('Organization Workspace Event')->assertDontSee('Person Workspace Event')->assertDontSee('Unrelated Workspace Event');
    $this->get('/urus/'.$organizationTenant.'/events')->assertSee('Organization Workspace Event')->assertDontSee('Person Workspace Event');
    $this->get('/urus/'.$organizationTenant.'/events/approvals')->assertSee((string) $organizationPending['submission']->getKey());
    $this->get('/urus/'.$organizationTenant.'/institutions')->assertForbidden();
    $this->get('/urus/'.$organizationTenant.'/persons')->assertForbidden();
    $this->get('/urus/'.$organizationTenant.'/references')->assertForbidden();

    $referenceTenant = (string) activateUrusTenant($reference)->getKey();

    foreach ([
        '/urus/'.$referenceTenant.'/dashboard',
        '/urus/'.$referenceTenant.'/contribution-requests',
        '/urus/'.$referenceTenant.'/contribution-requests/'.$referenceContribution->getKey(),
        '/urus/'.$referenceTenant.'/references',
        '/urus/'.$referenceTenant.'/references/'.$reference->getRouteKey().'/edit',
    ] as $url) {
        $this->get($url)->assertSuccessful();
    }

    foreach ([
        '/urus/'.$referenceTenant.'/events',
        '/urus/'.$referenceTenant.'/event-occurrences',
        '/urus/'.$referenceTenant.'/events/approvals',
        '/urus/'.$referenceTenant.'/events/check-in',
        '/urus/'.$referenceTenant.'/institutions',
        '/urus/'.$referenceTenant.'/persons',
        '/urus/'.$referenceTenant.'/organization',
    ] as $url) {
        $this->get($url)->assertForbidden();
    }

    $this->get('/urus/'.$referenceTenant.'/workspace')->assertNotFound();
    $this->get('/urus/'.$referenceTenant.'/references')->assertSee('Reference Workspace');
    $this->get('/urus/'.$referenceTenant.'/references/'.$reference->getRouteKey().'/edit')->assertSee('Reference Workspace');

    $directTenant = (string) activateUrusTenant($directEvent)->getKey();

    foreach ([
        '/urus/'.$directTenant.'/dashboard',
        '/urus/'.$directTenant.'/events',
        '/urus/'.$directTenant.'/events/'.$directEvent->getKey(),
        '/urus/'.$directTenant.'/events/'.$directEvent->getKey().'/edit',
        '/urus/'.$directTenant.'/events/public-preview/'.$directEvent->getKey(),
        '/urus/'.$directTenant.'/event-occurrences',
        '/urus/'.$directTenant.'/events/check-in',
        '/urus/'.$directTenant.'/contribution-requests',
        '/urus/'.$directTenant.'/contribution-requests/'.$directContribution->getKey(),
    ] as $url) {
        $this->get($url)->assertSuccessful();
    }

    $this->get('/urus/'.$directTenant.'/events/create')->assertForbidden();
    $this->get('/urus/'.$directTenant.'/events/approvals')->assertForbidden();
    $this->get('/urus/'.$directTenant.'/events')->assertSee('Direct Event Workspace')->assertDontSee('Person Workspace Event');
    $this->get('/urus/'.$directTenant.'/dashboard')->assertDontSee('Direct Event Pending');
    $this->get('/urus/'.$directTenant.'/institutions')->assertForbidden();
    $this->get('/urus/'.$directTenant.'/persons')->assertForbidden();
    $this->get('/urus/'.$directTenant.'/references')->assertForbidden();
    $this->get('/urus/'.$directTenant.'/organization')->assertForbidden();
    $this->get('/urus/'.$directTenant.'/workspace')->assertNotFound();

    expect($personGraph['registration']->exists)->toBeTrue()
        ->and($organizationGraph['registration']->exists)->toBeTrue()
        ->and(EventApprovalRequest::query()->withoutGlobalScopes()->whereKey($directPending['request']->getKey())->exists())->toBeTrue();
});

it('rejects cross-workspace record urls across all urus resources', function (): void {
    $actor = User::factory()->create();
    $other = User::factory()->create();

    $institution = Institution::factory()->create(['name' => 'Institution A']);
    $outsideInstitution = Institution::factory()->create(['name' => 'Institution B']);
    addTestMember($institution, $actor, MemberRole::Owner);

    $outsidePerson = Person::factory()->create(['name' => 'Outside Person']);
    $outsideReference = Reference::factory()->create(['title' => 'Outside Reference', 'slug' => 'outside-reference']);
    $outsideOrganization = OwnerContext::withOwner(null, fn () => CreateOrganizationAction::make()->handle($other, ['name' => 'Outside Organization']));

    $outsideEvent = Event::factory()->create([
        'title' => 'Outside Event Record',
        'status' => 'approved',
        'visibility' => 'public',
        'institution_id' => (string) $outsideInstitution->getKey(),
        'published_at' => now()->subHour(),
    ]);
    OwnerContext::withOwner(null, fn () => $outsideEvent->setPrimaryOrganizer($outsideInstitution));
    $outsideGraph = urusViewsEventGraph($outsideEvent, 'Outside');
    $outsideContribution = urusViewsContribution($outsideEvent, ContributionSubjectType::Event, $other);

    $tenant = (string) activateUrusTenant($institution)->getKey();
    $this->actingAs($actor);

    $foreignUrls = [
        '/urus/'.$tenant.'/events/'.$outsideEvent->getKey(),
        '/urus/'.$tenant.'/events/'.$outsideEvent->getKey().'/edit',
        '/urus/'.$tenant.'/events/public-preview/'.$outsideEvent->getKey(),
        '/urus/'.$tenant.'/event-occurrences/'.$outsideGraph['occurrence']->getKey(),
        '/urus/'.$tenant.'/event-occurrences/'.$outsideGraph['occurrence']->getKey().'/edit',
        '/urus/'.$tenant.'/event-sessions/'.$outsideGraph['session']->getKey(),
        '/urus/'.$tenant.'/event-sessions/'.$outsideGraph['session']->getKey().'/edit',
        '/urus/'.$tenant.'/event-registrations/'.$outsideGraph['registration']->getKey(),
        '/urus/'.$tenant.'/event-registration-participants/'.$outsideGraph['participant']->getKey(),
        '/urus/'.$tenant.'/event-attendances/'.$outsideGraph['attendance']->getKey(),
        '/urus/'.$tenant.'/event-change-logs/'.$outsideGraph['change_log']->getKey(),
        '/urus/'.$tenant.'/contribution-requests/'.$outsideContribution->getKey(),
        '/urus/'.$tenant.'/institutions/'.$outsideInstitution->getKey(),
        '/urus/'.$tenant.'/institutions/'.$outsideInstitution->getKey().'/edit',
        '/urus/'.$tenant.'/persons/'.$outsidePerson->getKey(),
        '/urus/'.$tenant.'/persons/'.$outsidePerson->getKey().'/edit',
        '/urus/'.$tenant.'/references/'.$outsideReference->getRouteKey().'/edit',
        '/urus/'.$tenant.'/organization/'.$outsideOrganization->getKey(),
        '/urus/'.$tenant.'/organization/'.$outsideOrganization->getKey().'/edit',
        '/urus/institution-'.Str::uuid().'/events',
        '/urus/person-'.Str::uuid().'/dashboard',
        '/urus/not-a-tenant/events',
    ];

    foreach ($foreignUrls as $url) {
        $response = $this->get($url);
        expect($response->getStatusCode())->toBeIn([403, 404]);
    }

    $this->get('/urus/'.$tenant.'/events')->assertDontSee('Outside Event Record');
    $this->get('/urus/'.$tenant.'/event-occurrences')->assertDontSee('Outside Occurrence');
    $this->get('/urus/'.$tenant.'/contribution-requests')->assertDontSee('Outside Event Record');
    $this->get('/urus/'.$tenant.'/institutions')->assertDontSee('Institution B');
    expect(EventRegistrationParticipantResource::getEloquentQuery()->pluck('event_id')->unique()->all())
        ->not->toContain((string) $outsideEvent->getKey());
});

it('enforces role-scoped route access on every urus subject type', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $institutionEvent = Event::factory()->create([
        'title' => 'Matrix Institution Event',
        'status' => 'approved',
        'institution_id' => (string) $institution->getKey(),
    ]);
    OwnerContext::withOwner(null, fn () => $institutionEvent->setPrimaryOrganizer($institution));
    $institutionOccurrence = $institutionEvent->occurrences()->firstOrFail();

    $person = Person::factory()->create(['name' => 'Matrix Speaker', 'status' => 'verified']);
    $personEvent = Event::factory()->create(['title' => 'Matrix Person Event', 'status' => 'approved', 'institution_id' => null]);
    OwnerContext::withOwner(null, fn () => $personEvent->setPrimaryOrganizer($person));

    $reference = Reference::factory()->create(['title' => 'Matrix Reference', 'slug' => 'matrix-reference']);

    $directEvent = Event::factory()->create(['title' => 'Matrix Direct Event', 'status' => 'approved']);

    $organizationOwner = User::factory()->create();
    $organization = OwnerContext::withOwner(null, fn () => CreateOrganizationAction::make()->handle($organizationOwner, ['name' => 'Matrix Organization']));
    $organizationViewer = User::factory()->create();
    addTestMember($organization, $organizationViewer, MemberRole::Viewer);

    $cases = [
        'institution owner' => [$institution, MemberRole::Owner, 200, 200],
        'institution admin' => [$institution, MemberRole::Admin, 200, 200],
        'institution editor' => [$institution, MemberRole::Editor, 200, 403],
        'institution viewer' => [$institution, MemberRole::Viewer, 403, 403],
        'person owner' => [$person, MemberRole::Owner, 200, 200],
        'person admin' => [$person, MemberRole::Admin, 200, 200],
        'person editor' => [$person, MemberRole::Editor, 403, 403],
        'person viewer' => [$person, MemberRole::Viewer, 403, 403],
        'reference admin' => [$reference, MemberRole::Admin, 403, 403],
        'reference editor' => [$reference, MemberRole::Editor, 403, 403],
        'reference viewer' => [$reference, MemberRole::Viewer, 403, 403],
        'event admin' => [$directEvent, MemberRole::Admin, 403, 200],
        'event editor' => [$directEvent, MemberRole::Editor, 403, 403],
        'event viewer' => [$directEvent, MemberRole::Viewer, 403, 403],
    ];

    foreach ($cases as $label => [$subject, $role, $expectedCreate, $expectedEdit]) {
        Filament\Facades\Filament::setCurrentPanel(null);
        Filament\Facades\Filament::setTenant(null, isQuiet: true);

        $user = User::factory()->create();
        addTestMember($subject, $user, $role);
        $tenant = (string) activateUrusTenant($subject)->getKey();
        $this->actingAs($user);

        $eventId = match (true) {
            $subject instanceof Institution => $institutionEvent->getKey(),
            $subject instanceof Person => $personEvent->getKey(),
            $subject instanceof Event => $directEvent->getKey(),
            default => null,
        };

        $createStatus = $this->get('/urus/'.$tenant.'/events/create')->getStatusCode();
        expect($createStatus)->toBe($expectedCreate, $label.' create');

        if ($eventId !== null) {
            $editStatus = $this->get('/urus/'.$tenant.'/events/'.$eventId.'/edit')->getStatusCode();
            expect($editStatus)->toBe($expectedEdit, $label.' edit');
        }

        $approvalExpected = in_array($subject::class, [Institution::class, Person::class], true) && in_array($role, [MemberRole::Owner, MemberRole::Admin], true) ? 200 : 403;
        expect($this->get('/urus/'.$tenant.'/events/approvals')->getStatusCode())->toBe($approvalExpected, $label.' approvals');

        $checkInExpected = $subject instanceof Reference ? 403 : 200;
        expect($this->get('/urus/'.$tenant.'/events/check-in')->getStatusCode())->toBe($checkInExpected, $label.' check-in')
            ->and($this->get('/urus/'.$tenant.'/dashboard')->getStatusCode())->toBe(200, $label.' dashboard')
            ->and($this->get('/urus/'.$tenant.'/contribution-requests')->getStatusCode())->toBe(200, $label.' contributions');
    }

    $organizationTenant = (string) activateUrusTenant($organization)->getKey();

    $this->actingAs($organizationOwner);
    expect($this->get('/urus/'.$organizationTenant.'/events/create')->getStatusCode())->toBe(200)
        ->and($this->get('/urus/'.$organizationTenant.'/organization/'.$organization->getKey().'/edit')->getStatusCode())->toBe(200)
        ->and($this->get('/urus/'.$organizationTenant.'/workspace')->getStatusCode())->toBe(200)
        ->and($this->get('/urus/'.$organizationTenant.'/events/approvals')->getStatusCode())->toBe(200);

    $this->actingAs($organizationViewer);
    expect($this->get('/urus/'.$organizationTenant.'/events/create')->getStatusCode())->toBe(403)
        ->and($this->get('/urus/'.$organizationTenant.'/organization/'.$organization->getKey().'/edit')->getStatusCode())->toBe(403)
        ->and($this->get('/urus/'.$organizationTenant.'/workspace')->getStatusCode())->toBe(200)
        ->and($this->get('/urus/'.$organizationTenant.'/events/approvals')->getStatusCode())->toBe(403);
});
