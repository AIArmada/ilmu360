<?php

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use App\Features\Contributions\Actions\ApproveContributionRequestAction;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SuggestUpdate;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Features\Reports\EntryPoints\Livewire\Pages\Reports\Create as CreateReportPage;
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

it('does not treat unchanged person update forms as changes when current address data exists', function () {
    $owner = User::factory()->create();
    $owner->assignRole('admin');
    $country = ensureTestMalaysiaCountry();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    withGlobalOwnerContext(function () use ($person): void {
        $person->contactMethods()->delete();
        $person->contactMethods()->create([
            'type' => ContactMethodType::Email->value,
            'purpose' => ContactPurpose::General->value,
            'value' => 'person@example.test',
            'is_public' => true,
        ]);
        $person->contactMethods()->create([
            'type' => ContactMethodType::Phone->value,
            'purpose' => ContactPurpose::General->value,
            'value' => '+1-878-669-9223',
            'is_public' => true,
        ]);
    });

    syncPrimaryAddressForTest($person, [
        'country_id' => (string) $country->getKey(),
        'line1' => 'Alamat Warisan',
        'google_maps_url' => 'https://maps.google.com/?q=3.1390,101.6869',
    ]);

    assignPersonOwner($owner, $person);

    Livewire::actingAs($owner)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->call('submit')
        ->assertHasErrors('data');

    expect($person->fresh('addresses')?->primaryAddress()?->line1)->toBe('Alamat Warisan')
        ->and($person->fresh('addresses')?->primaryAddress()?->google_maps_url)->toBe('https://maps.google.com/?q=3.1390,101.6869');
});

it('resolves institution slugs on the report page without uuid casting errors', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    Livewire::test(CreateReportPage::class, [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ])->assertSet('subjectType', 'institution');
});

it('shows the reported institution clearly on the public report page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Kompleks Islam Senawang',
        'status' => 'verified',
    ]);
    $selectedInstitutionLabel = __('Selected :subject', ['subject' => strtolower(__('Institution'))]);
    $viewInstitutionLabel = __('View this :subject', ['subject' => strtolower(__('Institution'))]);

    $this->actingAs($user);

    $this->get(route('reports.create', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ]))
        ->assertOk()
        ->assertSeeText($selectedInstitutionLabel)
        ->assertSeeText($institution->name)
        ->assertSeeText($viewInstitutionLabel);
});

it('shows the reported person clearly on the public report page', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'name' => 'Amina binti Rashid',
        'status' => 'verified',
    ]);
    $selectedPersonLabel = __('Selected :subject', ['subject' => strtolower(__('Speaker'))]);
    $viewPersonLabel = __('View this :subject', ['subject' => strtolower(__('Speaker'))]);

    $this->actingAs($user);

    $this->get(route('reports.create', [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]))
        ->assertOk()
        ->assertSeeText($selectedPersonLabel)
        ->assertSeeText($person->formatted_name)
        ->assertSeeText($viewPersonLabel);
});

it('shows the reported person profile image when available', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'name' => 'Zaharuddin Abdul Rahman',
        'status' => 'verified',
    ]);
    $person->addMedia(fakeGeneratedImageUpload('zaharuddin.jpg', 1200, 1200))
        ->toMediaCollection('profile');

    $this->actingAs($user);

    $this->get(route('reports.create', [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]))
        ->assertOk()
        ->assertSee('src="'.$person->fresh()->public_main_url.'"', false)
        ->assertSee('alt="Gambar profil '.$person->formatted_name.'"', false);
});

it('shows the reported event clearly on the public report page', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'title' => 'Kelas Daurah Tafsir Ibnu Kathir',
        'status' => 'approved',
    ]);
    $selectedEventLabel = __('Selected :subject', ['subject' => strtolower(__('Event'))]);
    $viewEventLabel = __('View this :subject', ['subject' => strtolower(__('Event'))]);

    $this->actingAs($user);

    $this->get(route('reports.create', [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ]))
        ->assertOk()
        ->assertSeeText($selectedEventLabel)
        ->assertSeeText($event->title)
        ->assertSeeText($viewEventLabel);
});

it('renders translated report copy on mobile without the moderation notes block', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Kompleks Islam Senawang',
        'status' => 'verified',
    ]);

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('reports.create', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ]))
        ->assertOk()
        ->assertSeeText('Keselamatan & Kepercayaan')
        ->assertSeeText('Lapor Rekod')
        ->assertSeeText('Rekod dipilih: institusi')
        ->assertSeeText('Laporkan institusi ini')
        ->assertSeeText('Jenis Isu')
        ->assertSeeText('Tambah konteks jika isu tidak jelas.')
        ->assertSeeText('Lihat institusi ini')
        ->assertSeeText('Hantar Laporan')
        ->assertDontSee('Moderation notes')
        ->assertDontSee('Reports are reviewed, not auto-hidden')
        ->assertDontSee('Duplicate reports are limited')
        ->assertDontSee('lg:grid-cols-[1.1fr_0.9fr]');
});

it('redirects uuid-based reference contribution and report pages to the canonical slug url', function () {
    $user = User::factory()->create();
    $reference = Reference::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    $this->get("/sumbangan/rujukan/{$reference->id}/kemas-kini")
        ->assertRedirect(route('contributions.suggest-update', [
            'subjectType' => ContributionSubjectType::Reference->publicRouteSegment(),
            'subjectId' => $reference->slug,
        ]));

    $this->get("/lapor/rujukan/{$reference->id}")
        ->assertRedirect(route('reports.create', [
            'subjectType' => ContributionSubjectType::Reference->publicRouteSegment(),
            'subjectId' => $reference->slug,
        ]));
});

it('captures only changed fields in a non-owner person update request', function (bool $hasState, bool $changeState) {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
        'middle_name' => null,
    ]);
    $geography = createTestPackageGeography();
    $stateId = (string) $geography['state']->getKey();
    $address = Address::query()->create([
        'country_id' => $geography['country']->getKey(),
        'state_id' => $hasState ? $stateId : null,
    ]);
    $person->attachAddress($address, type: 'primary', isPrimary: true);

    $this->actingAs($user);

    $component = Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->refresh()->slug,
    ])
        ->assertSet('data.address.country_id', $address->country_id)
        ->assertSet('data.address.state_id', $hasState ? $stateId : null)
        ->set('data.middle_name', 'Hasan')
        ->set('data.proposer_note', 'Betulkan nama tengah');

    if ($changeState) {
        $component->set('data.address.state_id', $stateId);
    }

    $component
        ->call('submit')
        ->assertHasNoErrors();

    $request = ContributionRequest::query()
        ->where('subject_type', ContributionSubjectType::Person->value)
        ->where('entity_id', $person->getKey())
        ->sole();

    expect($request->type)->toBe(ContributionRequestType::Update)
        ->and($request->status)->toBe(ContributionRequestStatus::Pending)
        ->and($request->proposer_note)->toBe('Betulkan nama tengah')
        ->and(array_keys($request->proposed_data))->toEqualCanonicalizing($changeState ? ['middle_name', 'address'] : ['middle_name'])
        ->and($request->proposed_data['middle_name'])->toBe('Hasan')
        ->and(data_get($request->proposed_data, 'address.state_id'))->toBe($changeState ? $stateId : null);
})->with([
    'unchanged country-only address' => [false, false],
    'unchanged state' => [true, false],
    'state added' => [false, true],
]);

it('keeps unchanged social links out of reference suggestions and saves label edits', function (string $platform, string $field, string $value, bool $editLabel): void {
    $proposer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $reference = Reference::factory()->create(['status' => 'verified']);

    withGlobalOwnerContext(fn () => $reference->socialProfiles()->create([
        'platform' => $platform,
        'label' => 'Official link',
        $field => $value,
        'is_primary' => true,
        'is_public' => false,
    ]));

    $form = Livewire::actingAs($proposer)->test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Reference->publicRouteSegment(),
        'subjectId' => $reference->slug,
    ]);
    $row = array_key_first($form->get('data.social_media'));
    $form->assertSet("data.social_media.{$row}.label", 'Official link');

    if ($editLabel) {
        $form->set("data.social_media.{$row}.label", 'Updated label');
    } else {
        $form->set('data.description', 'Corrected description.');
    }

    $form->call('submit')->assertHasNoErrors();

    $request = ContributionRequest::query()->where('entity_id', $reference->getKey())->sole();
    expect(array_keys($request->proposed_data))->toBe([$editLabel ? 'social_media' : 'description']);

    app(ApproveContributionRequestAction::class)->handle($request, $reviewer);

    $profile = withGlobalOwnerContext(fn () => $reference->socialProfiles()->sole());
    expect($profile->label)->toBe($editLabel ? 'Updated label' : 'Official link')
        ->and($profile->getAttribute($field))->toBe($value);
})->with([
    'unchanged handle' => ['facebook', 'handle', 'reference-page', false],
    'unchanged URL' => ['website', 'url', 'https://example.org/reference', false],
    'edited label' => ['facebook', 'handle', 'reference-page', true],
]);
