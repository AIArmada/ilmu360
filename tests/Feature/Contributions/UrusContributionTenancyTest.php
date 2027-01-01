<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use App\Features\Contributions\Api\ContributionRequestLifecycle;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\Pages\ListContributionRequests;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

it('scopes contribution requests to the selected workspace and review permissions', function (): void {
    $actor = User::factory()->create();
    $proposer = User::factory()->create();

    $institution = Institution::factory()->create(['name' => 'Contribution Alpha Institution', 'status' => 'verified']);
    $outsideInstitution = Institution::factory()->create(['name' => 'Contribution Outside Institution', 'status' => 'verified']);
    $person = Person::factory()->create(['name' => 'Contribution Alpha Speaker', 'status' => 'verified']);
    $reference = Reference::factory()->create(['title' => 'Contribution Alpha Reference', 'status' => 'verified']);
    addTestMember($institution, $actor, MemberRole::Owner);
    addTestMember($person, $actor, MemberRole::Admin);
    addTestMember($reference, $actor, MemberRole::Admin);

    $organization = OwnerContext::withOwner(null, fn () => CreateOrganizationAction::make()->handle($actor, ['name' => 'Contribution Alpha Organization']));

    $institutionEvent = Event::factory()->create(['title' => 'Contribution Alpha Event', 'status' => 'approved', 'institution_id' => (string) $institution->getKey()]);
    OwnerContext::withOwner(null, fn () => $institutionEvent->setPrimaryOrganizer($institution));
    $personEvent = Event::factory()->create(['title' => 'Contribution Speaker Event', 'status' => 'approved', 'institution_id' => null]);
    OwnerContext::withOwner(null, fn () => $personEvent->setPrimaryOrganizer($person));
    $organizationEvent = Event::factory()->create([
        'title' => 'Contribution Organization Event',
        'status' => 'approved',
        'owner_type' => $organization->getMorphClass(),
        'owner_id' => (string) $organization->getKey(),
    ]);
    $outsideEvent = Event::factory()->create([
        'title' => 'Contribution Outside Event',
        'status' => 'approved',
        'institution_id' => (string) $outsideInstitution->getKey(),
    ]);
    OwnerContext::withOwner(null, fn () => $outsideEvent->setPrimaryOrganizer($outsideInstitution));

    $directInstitution = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => (string) $institution->getKey(),
        'proposer_id' => $proposer->id,
        'proposed_data' => ['name' => 'Contribution Alpha Institution Updated'],
        'status' => ContributionRequestStatus::Pending,
    ]);
    $eventInstitution = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $institutionEvent->getMorphClass(),
        'entity_id' => (string) $institutionEvent->getKey(),
        'proposer_id' => $proposer->id,
        'proposed_data' => ['title' => 'Contribution Alpha Event Updated'],
        'status' => ContributionRequestStatus::Pending,
    ]);
    $directPerson = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Person,
        'entity_type' => $person->getMorphClass(),
        'entity_id' => (string) $person->getKey(),
        'proposer_id' => $proposer->id,
        'proposed_data' => ['name' => 'Contribution Alpha Speaker Updated'],
        'status' => ContributionRequestStatus::Pending,
    ]);
    $directReference = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Reference,
        'entity_type' => $reference->getMorphClass(),
        'entity_id' => (string) $reference->getKey(),
        'proposer_id' => $proposer->id,
        'proposed_data' => ['title' => 'Contribution Alpha Reference Updated'],
        'status' => ContributionRequestStatus::Pending,
    ]);
    $eventOrganization = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $organizationEvent->getMorphClass(),
        'entity_id' => (string) $organizationEvent->getKey(),
        'proposer_id' => $proposer->id,
        'proposed_data' => ['title' => 'Contribution Organization Event Updated'],
        'status' => ContributionRequestStatus::Pending,
    ]);
    $outsideContribution = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $outsideEvent->getMorphClass(),
        'entity_id' => (string) $outsideEvent->getKey(),
        'proposer_id' => $proposer->id,
        'proposed_data' => ['title' => 'Contribution Outside Event Updated'],
        'status' => ContributionRequestStatus::Pending,
    ]);
    $unattachedCreate = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => null,
        'entity_id' => null,
        'proposer_id' => $actor->id,
        'proposed_data' => ['name' => 'Unattached Urus Create Proposal'],
        'status' => ContributionRequestStatus::Pending,
    ]);

    $institutionTenant = activateUrusTenant($institution);
    $this->actingAs($actor);

    Livewire::actingAs($actor)
        ->test(ListContributionRequests::class)
        ->assertCanSeeTableRecords([$directInstitution, $eventInstitution])
        ->assertCanNotSeeTableRecords([$directPerson, $directReference, $eventOrganization, $outsideContribution, $unattachedCreate]);

    $this->get('/urus/'.$institutionTenant->getKey().'/contribution-requests/'.$directInstitution->getKey())
        ->assertSuccessful()
        ->assertSee('Contribution Alpha Institution');
    $this->get('/urus/'.$institutionTenant->getKey().'/contribution-requests/'.$outsideContribution->getKey())
        ->assertNotFound();

    $personTenant = activateUrusTenant($person);

    Livewire::actingAs($actor)
        ->test(ListContributionRequests::class)
        ->assertCanSeeTableRecords([$directPerson])
        ->assertCanNotSeeTableRecords([$directInstitution, $eventInstitution, $directReference, $outsideContribution, $unattachedCreate]);

    $organizationTenant = activateUrusTenant($organization);

    Livewire::actingAs($actor)
        ->test(ListContributionRequests::class)
        ->assertCanSeeTableRecords([$eventOrganization])
        ->assertCanNotSeeTableRecords([$directInstitution, $eventInstitution, $directPerson, $directReference, $outsideContribution, $unattachedCreate]);

    $referenceTenant = activateUrusTenant($reference);

    Livewire::actingAs($actor)
        ->test(ListContributionRequests::class)
        ->assertCanSeeTableRecords([$directReference])
        ->assertCanNotSeeTableRecords([$directInstitution, $eventInstitution, $directPerson, $eventOrganization, $outsideContribution, $unattachedCreate]);

    expect($personTenant)->not->toBeNull()
        ->and($organizationTenant)->not->toBeNull()
        ->and($referenceTenant)->not->toBeNull()
        ->and($unattachedCreate->exists)->toBeTrue();
});

it('approves and rejects reference contributions inside the selected workspace only', function (): void {
    $reviewer = User::factory()->create();
    $proposer = User::factory()->create();

    $reference = Reference::factory()->create(['title' => 'Reviewable Reference', 'status' => 'verified']);
    $outsideReference = Reference::factory()->create(['title' => 'Outside Reviewable Reference', 'status' => 'verified']);
    addTestMember($reference, $reviewer, MemberRole::Admin);
    addTestMember($outsideReference, $reviewer, MemberRole::Admin);

    $approve = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Reference,
        'entity_type' => $reference->getMorphClass(),
        'entity_id' => (string) $reference->getKey(),
        'proposer_id' => $proposer->id,
        'proposed_data' => ['title' => 'Approved Reference Title'],
        'original_data' => ['title' => 'Reviewable Reference'],
        'status' => ContributionRequestStatus::Pending,
    ]);
    $reject = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Reference,
        'entity_type' => $reference->getMorphClass(),
        'entity_id' => (string) $reference->getKey(),
        'proposer_id' => $proposer->id,
        'proposed_data' => ['title' => 'Rejected Reference Title'],
        'original_data' => ['title' => 'Approved Reference Title'],
        'status' => ContributionRequestStatus::Pending,
    ]);
    $outside = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Reference,
        'entity_type' => $outsideReference->getMorphClass(),
        'entity_id' => (string) $outsideReference->getKey(),
        'proposer_id' => $proposer->id,
        'proposed_data' => ['title' => 'Outside Reference Title Updated'],
        'original_data' => ['title' => 'Outside Reviewable Reference'],
        'status' => ContributionRequestStatus::Pending,
    ]);

    $tenant = activateUrusTenant($reference);
    $this->actingAs($reviewer);

    Livewire::actingAs($reviewer)
        ->test(ListContributionRequests::class)
        ->assertCanSeeTableRecords([$approve, $reject])
        ->assertCanNotSeeTableRecords([$outside])
        ->callTableAction('approve', $approve, ['reviewer_note' => 'Approved in workspace'])
        ->assertHasNoActionErrors();

    expect($approve->fresh()->status)->toBe(ContributionRequestStatus::Approved)
        ->and(Reference::query()->findOrFail($reference->getKey())->title)->toBe('Approved Reference Title');

    Livewire::actingAs($reviewer)
        ->test(ListContributionRequests::class)
        ->callTableAction('reject', $reject, [
            'reason_code' => 'incorrect_information',
            'reviewer_note' => 'Rejected in workspace',
        ])
        ->assertHasNoActionErrors();

    expect($reject->fresh()->status)->toBe(ContributionRequestStatus::Rejected)
        ->and($outside->fresh()->status)->toBe(ContributionRequestStatus::Pending)
        ->and(fn () => app(ContributionRequestLifecycle::class)->approve((string) $outside->getKey(), (string) $reviewer->getKey()))->toThrow(AuthorizationException::class);

    $this->get('/urus/'.$tenant->getKey().'/contribution-requests/'.$outside->getKey())
        ->assertNotFound();

    expect(DB::table('contribution_requests')->where('id', (string) $outside->getKey())->value('status'))->toBe('pending');
});

it('checks contribution ownership against the explicit workspace member and refreshes pending reviews on submission', function (): void {
    $reviewer = User::factory()->create();
    $proposer = User::factory()->create();
    $reference = Reference::factory()->create(['status' => 'verified']);
    addTestMember($reference, $reviewer, MemberRole::Admin);

    $this->actingAs($reviewer);
    activateUrusTenant($reference);
    $access = app(App\Features\Contributions\Api\ContributionReviewAccess::class);
    expect($access->pendingRequestIds($reviewer->id))->toBeEmpty();

    $id = app(ContributionRequestLifecycle::class)->submitUpdate(
        $reference->getMorphClass(),
        $reference->getKey(),
        $proposer->getKey(),
        ['title' => 'New reference title'],
    );

    $request = ContributionRequest::query()->findOrFail($id);
    expect($access->pendingRequestIds($reviewer->id))->toBe([$id])
        ->and($proposer->can('view', $request))->toBeFalse()
        ->and($reviewer->can('review', $request))->toBeTrue();
});

it('matches person workspace contribution review sql with organizer-only event publishing', function (): void {
    $reviewer = User::factory()->create();
    $proposer = User::factory()->create();
    $person = Person::factory()->create(['name' => 'Review Parity Speaker', 'status' => 'verified']);
    addTestMember($person, $reviewer, MemberRole::Admin);

    $direct = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Person,
        'entity_type' => $person->getMorphClass(),
        'entity_id' => (string) $person->getKey(),
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    $organizerEvent = Event::factory()->create([
        'title' => 'Review Parity Organizer Event',
        'status' => 'approved',
        'visibility' => 'public',
    ]);
    OwnerContext::withOwner(null, fn () => $organizerEvent->setPrimaryOrganizer($person));
    $organizerContribution = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $organizerEvent->getMorphClass(),
        'entity_id' => (string) $organizerEvent->getKey(),
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    $speakerEvent = Event::factory()->create([
        'title' => 'Review Parity Speaker Event',
        'status' => 'approved',
        'visibility' => 'public',
    ]);
    OwnerContext::withOwner(null, fn () => $speakerEvent->persons()->attach((string) $person->getKey(), ['sort_order' => 1]));
    $speakerContribution = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $speakerEvent->getMorphClass(),
        'entity_id' => (string) $speakerEvent->getKey(),
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    activateUrusTenant($person);
    $this->actingAs($reviewer);
    $access = app(App\Features\Contributions\Api\ContributionReviewAccess::class);

    expect($access->pendingRequestIds((string) $reviewer->getKey()))
        ->toEqualCanonicalizing([(string) $direct->getKey(), (string) $organizerContribution->getKey()])
        ->and($access->pendingRequestCount((string) $reviewer->getKey()))->toBe(2)
        ->and($reviewer->can('review', $direct))->toBeTrue()
        ->and($reviewer->can('review', $organizerContribution))->toBeTrue()
        ->and($reviewer->can('review', $speakerContribution))->toBeFalse();
});
