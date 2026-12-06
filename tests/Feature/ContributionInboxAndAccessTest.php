<?php

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Livewire\Pages\Index as ContributionsIndex;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SubmitInstitution;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SubmitPerson;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SubmitReference;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SuggestUpdate;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Contributions\Services\ContributionEntityStateService;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Features\Reports\EntryPoints\Livewire\Pages\Reports\Create as CreateReportPage;
use App\Features\Reports\Models\Report;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__). '/Support/ContributionPagesFixtures.php';

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('renders contribution requests and event submissions without approval controls', function () {
    app()->setLocale('ms');

    $user = User::factory()->create();
    $requestInstitution = Institution::factory()->create([
        'name' => 'Masjid Al-Huda',
        'status' => 'verified',
    ]);
    $eventInstitution = Institution::factory()->create([
        'name' => 'Masjid Al-Ihsan',
        'status' => 'verified',
    ]);
    $ownedEventInstitution = Institution::factory()->create([
        'name' => 'Masjid Ahli',
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'name' => 'Ustaz Ahmad',
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->create([
        'title' => 'Rujukan Majlis Ilmu',
        'status' => 'verified',
    ]);
    $createRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => null,
        'entity_id' => null,
        'proposer_id' => $user->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'name' => 'Masjid Al-Huda Baharu',
        ],
        'proposer_note' => 'Please add this institution.',
    ]);
    $updateRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $requestInstitution->getMorphClass(),
        'entity_id' => $requestInstitution->id,
        'proposer_id' => $user->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'name' => 'Masjid Al-Huda Baharu',
        ],
        'original_data' => [
            'name' => 'Masjid Al-Huda',
        ],
        'proposer_note' => 'Please update the institution name.',
    ]);
    $event = Event::factory()->for($eventInstitution)->create([
        'title' => 'Majlis Ilmu Tracker',
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $ownedEvent = Event::factory()->for($ownedEventInstitution)->create([
        'title' => 'Majlis Institusi Sendiri',
        'status' => 'pending',
        'visibility' => 'public',
    ]);

    $event->persons()->syncWithoutDetaching([$person->id]);
    $event->references()->syncWithoutDetaching([$reference->id]);

    $occurrence = withGlobalOwnerContext(fn (): EventOccurrence => EventOccurrence::query()->create([
        'event_id' => $event->getKey(),
        'title' => 'Siri 1: Majlis Ilmu Tracker',
        'slug' => 'siri-1-majlis-ilmu-tracker',
        'starts_at' => now()->addWeek()->setTime(20, 0),
        'ends_at' => now()->addWeek()->setTime(22, 0),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'published',
        'visibility' => 'public',
        'delivery_mode' => 'physical',
    ]));

    EventSubmission::factory()->for($event)->for($user, 'submitter')->create([
        'event_occurrence_id' => $occurrence->getKey(),
    ]);
    EventSubmission::factory()->for($ownedEvent)->for($user, 'submitter')->create([
    ]);

    assignInstitutionOwner($user, $ownedEventInstitution);

    $reportInstitution = Institution::factory()->create([
        'name' => 'Masjid Lapor',
        'status' => 'verified',
    ]);

    Report::factory()->create([
        'reporter_id' => $user->id,
        'entity_type' => $reportInstitution->getMorphClass(),
        'entity_id' => $reportInstitution->id,
        'status' => 'open',
        'category' => 'wrong_info',
        'description' => 'The contact details are outdated.',
    ]);

    $this->actingAs($user);

    $component = Livewire::test(ContributionsIndex::class)
        ->assertSee('data-active-tab="overview"', false)
        ->assertSee(__('Event'))
        ->assertSee(__('Institution'))
        ->assertSee(__('Speaker'))
        ->assertSee(__('Claim Management'))
        ->assertSee(__('App Feedback'))
        ->assertDontSee(__('Pending Approvals'))
        ->assertDontSee(__('Approve'))
        ->assertDontSee(__('Reject'));

    $component->call('selectTab', 'directory')
        ->assertSee(__('New Directory Records'))
        ->assertSee($createRequest->proposed_data['name'])
        ->assertSee($createRequest->proposer_note);

    $component->call('selectTab', 'updates')
        ->assertSee(__('Update Suggestions'))
        ->assertSee($updateRequest->entity->name)
        ->assertSee($updateRequest->proposed_data['name'])
        ->assertSee($updateRequest->original_data['name']);

    $component->call('selectTab', 'events')
        ->assertSee(__('Event Submissions'))
        ->assertSee(__('Occurrence'))
        ->assertSee($occurrence->title)
        ->assertSeeInOrder([$occurrence->title, $event->title])
        ->assertSee('Published')
        ->assertSee(route('events.occurrence', [$event, $occurrence->slug]), false)
        ->assertDontSee('href="'.route('events.show', $event).'"', false)
        ->assertDontSee($ownedEvent->title)
        ->assertDontSee(route('events.show', $ownedEvent), false)
        ->assertSee(__('Institution: :name', ['name' => $eventInstitution->display_name]))
        ->assertSee(__('Speakers: :names', ['names' => $person->formatted_name]))
        ->assertSee(__('References: :names', ['names' => $reference->title]));

    $component->call('selectTab', 'reports')
        ->assertSee(__('Report Submissions'))
        ->assertSeeInOrder([__('Institution'), $reportInstitution->name, __('Wrong information')]);
});

it('falls back to the parent event when a submission has no occurrence', function () {
    app()->setLocale('ms');

    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Tanpa Tarikh',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
    ]);

    EventSubmission::factory()->for($event)->for($user, 'submitter')->create();

    $this->actingAs($user);

    Livewire::withQueryParams(['tab' => 'events'])
        ->test(ContributionsIndex::class)
        ->assertSee('Majlis Tanpa Tarikh')
        ->assertSee(route('events.show', $event), false);
});

it('restores the active contributions tab from the query string', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::withQueryParams(['tab' => 'reports'])
        ->test(ContributionsIndex::class)
        ->assertSet('activeTab', 'reports');

    Livewire::withQueryParams(['tab' => 'unknown'])
        ->test(ContributionsIndex::class)
        ->assertSet('activeTab', 'overview');

    $this->get(route('contributions.index', ['tab' => 'reports']))
        ->assertOk()
        ->assertSee('data-active-tab="reports"', false);

    $this->get(route('contributions.index', ['tab' => 'unknown']))
        ->assertOk()
        ->assertSee('data-active-tab="overview"', false);
});

it('formats institution membership claim options with the location hierarchy', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Masjid Payung',
        'status' => 'verified',
    ]);
    $geo = createTestPackageGeography('Selangor', 'Petaling', 'Shah Alam');

    syncPrimaryAddressForTest($institution, $geo['address']);

    $this->actingAs($user);

    $component = Livewire::actingAs($user)->test(ContributionsIndex::class);
    $component->call('selectTab', 'membership');
    $component->set('claimSubjectType', 'institution');
    $component->set('claimSearch', 'Payung');

    $results = $component->instance()->claimSearchResults;
    $match = collect($results)->firstWhere('identifier', (string) $institution->getKey());

    expect($match)->not->toBeNull()
        ->and($match['label'])->toBe('Masjid Payung')
        ->and($match['subtitle'])->toBe('Shah Alam, Petaling, Selangor');

    $component->call('selectClaimRecord', (string) $institution->getKey(), 'Masjid Payung')
        ->assertSee('Masjid Payung')
        ->assertSet('selectedClaimIdentifier', (string) $institution->getKey());
});

it('paginates contribution status sections when the lists grow', function () {
    $user = User::factory()->create();
    $requestInstitution = Institution::factory()->create([
        'name' => 'Masjid Al-Huda',
        'status' => 'verified',
    ]);
    $eventInstitution = Institution::factory()->create([
        'name' => 'Masjid Al-Ihsan',
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($eventInstitution)->create([
        'title' => 'Majlis Ilmu Paginate',
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $reportInstitution = Institution::factory()->create([
        'name' => 'Masjid Lapor Paginate',
        'status' => 'verified',
    ]);

    ContributionRequest::factory()->count(9)->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => null,
        'entity_id' => null,
        'proposer_id' => $user->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'name' => 'Masjid Al-Huda Baharu',
        ],
    ]);

    ContributionRequest::factory()->count(9)->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $requestInstitution->getMorphClass(),
        'entity_id' => $requestInstitution->id,
        'proposer_id' => $user->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'name' => 'Masjid Al-Huda Baharu',
        ],
        'original_data' => [
            'name' => 'Masjid Al-Huda',
        ],
    ]);

    EventSubmission::factory()->count(9)->for($event)->for($user, 'submitter')->create();

    Report::factory()->count(9)->create([
        'reporter_id' => $user->id,
        'entity_type' => $reportInstitution->getMorphClass(),
        'entity_id' => $reportInstitution->id,
        'status' => 'open',
        'category' => 'wrong_info',
    ]);

    $this->actingAs($user);

    $component = Livewire::test(ContributionsIndex::class)->instance();

    expect($component->submittedEvents->hasPages())->toBeTrue()
        ->and($component->directorySubmissions->hasPages())->toBeTrue()
        ->and($component->updateRequests->hasPages())->toBeTrue()
        ->and($component->myReports->hasPages())->toBeTrue();
});

it('lets proposers cancel their own pending requests from the contributions inbox', function () {
    $proposer = User::factory()->create();
    $request = ContributionRequest::factory()->create([
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    $this->actingAs($proposer);

    Livewire::test(ContributionsIndex::class)
        ->call('cancelContributionRequest', $request->id);

    expect($request->fresh()->status)->toBe(ContributionRequestStatus::Cancelled)
        ->and($request->fresh()->cancelled_at)->not->toBeNull();
});

it('stores reference reports from the public report page', function () {
    $user = User::factory()->create();
    $reference = Reference::factory()->create([
        'status' => 'verified',
    ]);
    $referenceRouteSegment = ContributionSubjectType::Reference->publicRouteSegment();

    $this->actingAs($user);

    Livewire::test(CreateReportPage::class, [
        'subjectType' => $referenceRouteSegment,
        'subjectId' => $reference->slug,
    ])
        ->set('data.category', 'fake_reference')
        ->set('data.description', 'This listing points to a fabricated title.')
        ->call('submit')
        ->assertRedirect(route('references.show', $reference));

    $this->assertDatabaseHas('reports', [
        'entity_type' => 'reference',
        'entity_id' => $reference->id,
        'report_type' => 'fake_reference',
    ]);

    expect(SignalEvent::query()->where('event_name', 'report.submitted')->exists())->toBeTrue();
});

it('redirects guests to login on canonical report and suggest update pages', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $institutionRouteSegment = ContributionSubjectType::Institution->publicRouteSegment();
    $personRouteSegment = ContributionSubjectType::Person->publicRouteSegment();

    $this->get(route('contributions.suggest-update', ['subjectType' => $institutionRouteSegment, 'subjectId' => $institution->slug]))
        ->assertRedirect(route('login'));

    $this->get(route('reports.create', ['subjectType' => $institutionRouteSegment, 'subjectId' => $institution->slug]))
        ->assertRedirect(route('login'));

    $this->get(route('contributions.suggest-update', ['subjectType' => $personRouteSegment, 'subjectId' => $person->slug]))
        ->assertRedirect(route('login'));

    $this->get(route('reports.create', ['subjectType' => $personRouteSegment, 'subjectId' => $person->slug]))
        ->assertRedirect(route('login'));
});

it('forbids users banned from directory feedback from opening update and report pages', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('feedback.blocked');
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', ['subjectType' => ContributionSubjectType::Person->publicRouteSegment(), 'subjectId' => $person->slug]))
        ->assertForbidden();

    $this->get(route('reports.create', ['subjectType' => ContributionSubjectType::Person->publicRouteSegment(), 'subjectId' => $person->slug]))
        ->assertForbidden();
});

it('forbids users banned from directory feedback from opening contribution create pages', function (string $pageClass, string $routeName) {
    $user = User::factory()->create();
    $user->givePermissionTo('feedback.blocked');

    $this->actingAs($user);

    $this->get(route($routeName))->assertForbidden();

    Livewire::actingAs($user)->test($pageClass)->assertForbidden();
})->with([
    'institution' => [SubmitInstitution::class, 'contributions.submit-institution'],
    'speaker' => [SubmitPerson::class, 'contributions.submit-person'],
    'reference' => [SubmitReference::class, 'contributions.submit-reference'],
]);

it('blocks contribution create submissions when the contributor is banned after opening the form', function (string $pageClass, string $routeName) {
    $user = User::factory()->create();

    $component = Livewire::actingAs($user)->test($pageClass);

    $user->givePermissionTo('feedback.blocked');

    $this->actingAs($user->fresh());

    $component->call('submit')->assertForbidden();

    expect(ContributionRequest::query()->count())->toBe(0);
})->with([
    'institution' => [SubmitInstitution::class, 'contributions.submit-institution'],
    'speaker' => [SubmitPerson::class, 'contributions.submit-person'],
    'reference' => [SubmitReference::class, 'contributions.submit-reference'],
]);

it('resolves person slugs on the update suggestion page without uuid casting errors', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ])->assertSet('subjectType', 'person');
});

it('hydrates the family name on the person update form', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'name' => 'Maszlee',
        'family_name' => 'Malik',
        'status' => 'verified',
    ]);

    Livewire::actingAs($user)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->assertSet('data.family_name', 'Malik');
});

it('hydrates primary and public flags for person contacts and social media', function () {
    $person = Person::factory()->create(['status' => 'verified']);

    withGlobalOwnerContext(function () use ($person): void {
        $person->contactMethods()->create([
            'type' => ContactMethodType::Email->value,
            'purpose' => ContactPurpose::General->value,
            'value' => 'speaker@example.test',
            'is_primary' => true,
            'is_public' => false,
        ]);
        $person->socialProfiles()->create([
            'platform' => 'facebook',
            'handle' => 'speaker',
            'is_primary' => true,
            'is_public' => false,
        ]);
    });

    $state = app(ContributionEntityStateService::class)->stateForEntity($person->fresh());

    $contact = collect($state['contactMethods'])->firstWhere('value', 'speaker@example.test');
    $social = collect($state['social_media'])->firstWhere('handle', 'speaker');

    expect($contact)->toMatchArray([
        'is_primary' => true,
        'is_public' => false,
    ])->and($social)->toMatchArray([
        'is_primary' => true,
        'is_public' => false,
    ]);
});

it('keeps person update suggestions on a region-only address form', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]))
        ->assertOk()
        ->assertSee(__('Address'))
        ->assertDontSee(__('Address Line 1'))
        ->assertDontSee(__('Address Line 2'))
        ->assertDontSee(__('Postcode'))
        ->assertDontSee(__('Google Maps URL'))
        ->assertDontSee(__('Waze URL'));
});
