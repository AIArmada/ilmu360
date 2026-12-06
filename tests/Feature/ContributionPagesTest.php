<?php

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use App\Features\Contributions\Actions\ApproveContributionRequestAction;
use App\Features\Contributions\Actions\RejectContributionRequestAction;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SubmitPerson;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SubmitReference;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SuggestUpdate;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Tabs;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__). '/Support/ContributionPagesFixtures.php';

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('renders the dedicated institution contribution page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $this->get(route('contributions.submit-institution'))
        ->assertOk()
        ->assertSee(__('Add a New Institution'))
        ->assertSee(__('Address'))
        ->assertSee(__('Donation Channels'))
        ->assertSee(__('Check the existing directory first'))
        ->assertSee(__('Before you submit, please check the existing institutions directory. If it already exists, submit an update instead of creating a new record.'))
        ->assertSee(__('Check Existing Institutions'))
        ->assertDontSee(__('View My Contributions'))
        ->assertDontSee(__('Need to add a speaker instead?'))
        ->assertDontSee(__('Submit Speaker'))
        ->assertDontSee(__('What happens next?'))
        ->assertDontSee(__('Submission Note'))
        ->assertDontSee('lg:grid-cols-2', false);
});

it('renders the institution contribution page with translated copy when the locale changes', function () {
    $user = User::factory()->create();

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('contributions.submit-institution'))
        ->assertOk()
        ->assertSee('Sumbangan Komuniti')
        ->assertSee('Tambah Institusi Baru')
        ->assertSee('Hantar rekod institusi baru untuk direktori ilmu360°.')
        ->assertDontSee('Tambah Institusi Baharu')
        ->assertDontSee('Penyemak akan menilainya sebelum diterbitkan.')
        ->assertSee('Profil Institusi')
        ->assertSee('Alamat')
        ->assertDontSee(__('Find the institution location'))
        ->assertSee(__('Find the institution on Google Maps'))
        ->assertDontSee(__('Search like a ride-hailing destination, pick the correct place, then confirm it on the map before submitting.'))
        ->assertSee('rekod baru')
        ->assertDontSee('rekod pendua')
        ->assertSee('Semak Institusi Sedia Ada')
        ->assertDontSee('Apa yang berlaku seterusnya?')
        ->assertDontSee('Lihat Sumbangan Saya');
});

it('renders the dedicated reference contribution page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $this->get(route('contributions.submit-reference'))
        ->assertOk()
        ->assertSee(__('Add a New Reference'))
        ->assertSee(__('Check the existing references directory first'))
        ->assertSee(__('Check Existing References'))
        ->assertSee(__('Submit Reference'));

    $this->get(route('contributions.submission-success', ['subjectType' => 'rujukan']))
        ->assertOk()
        ->assertSee(__('Thank you for suggesting a reference.'));
});

it('stores a new reference submission from the dedicated reference page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test(SubmitReference::class)
        ->fillForm([
            'title' => 'Kitab Ujian Rujukan',
            'type' => 'book',
            'record_kind' => 'work',
            'publication_year' => 2024,
            'publisher' => 'Penerbit Ujian',
            'description' => 'Rujukan ujian untuk aliran sumbangan rujukan.',
        ])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('contributions.submission-success', [
            'subjectType' => ContributionSubjectType::Reference->publicRouteSegment(),
        ]));

    $reference = Reference::query()
        ->where('title', 'Kitab Ujian Rujukan')
        ->firstOrFail();

    $request = ContributionRequest::query()
        ->where('subject_type', ContributionSubjectType::Reference->value)
        ->where('entity_id', $reference->id)
        ->firstOrFail();

    expect($reference->status)->toBe('pending')
        ->and($reference->year)->toBe(2024)
        ->and($reference->publisher)->toBe('Penerbit Ujian')
        ->and($request->type)->toBe(ContributionRequestType::Create)
        ->and($request->status)->toBe(ContributionRequestStatus::Pending)
        ->and($request->proposer_id)->toBe($user->id);
});

it('approves a pending reference creation request', function () {
    $proposer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $reference = Reference::factory()->pending()->create([
        'title' => 'Rujukan Menunggu Kelulusan',
    ]);
    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Reference,
        'entity_type' => $reference->getMorphClass(),
        'entity_id' => $reference->id,
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    app(ApproveContributionRequestAction::class)->handle($request, $reviewer);

    expect($reference->fresh()->status)->toBe('verified')
        ->and($request->fresh()->status)->toBe(ContributionRequestStatus::Approved);
});

it('rejects a pending reference creation request', function () {
    $proposer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $reference = Reference::factory()->pending()->create([
        'title' => 'Rujukan Ditolak',
    ]);
    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Reference,
        'entity_type' => $reference->getMorphClass(),
        'entity_id' => $reference->id,
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    app(RejectContributionRequestAction::class)->handle($request, $reviewer, 'incorrect_information');

    expect($reference->fresh()->status)->toBe('rejected')
        ->and($request->fresh()->status)->toBe(ContributionRequestStatus::Rejected);
});

it('rejects unauthorized direct contribution review mutations', function () {
    $proposer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reference = Reference::factory()->pending()->create();
    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Reference,
        'entity_type' => $reference->getMorphClass(),
        'entity_id' => $reference->id,
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    expect(fn () => app(ApproveContributionRequestAction::class)->handle($request, $reviewer))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(RejectContributionRequestAction::class)->handle($request, $reviewer, 'incorrect_information'))
        ->toThrow(AuthorizationException::class)
        ->and($request->fresh()->status)->toBe(ContributionRequestStatus::Pending)
        ->and($reference->fresh()->status)->toBe($reference->status);
});

it('renders the dedicated person contribution page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $this->get(route('contributions.submit-person'))
        ->assertOk()
        ->assertSee(__('Add a New Speaker'))
        ->assertSee(__('Address'))
        ->assertSee(__('Check the existing directory first'))
        ->assertSee(__('Before you submit, please check the existing speakers directory. If it already exists, submit an update instead of creating a new record.'))
        ->assertSee(__('Check Existing Speakers'))
        ->assertDontSee(__('View My Contributions'))
        ->assertDontSee(__('Need to add an institution too?'))
        ->assertDontSee(__('Submit Institution'))
        ->assertDontSee(__('Review flow'))
        ->assertDontSee(__('Submission Note'))
        ->assertDontSee('lg:grid-cols-2', false);
});

it('tracks submission progress as speaker fields are completed', function () {
    $component = Livewire::actingAs(User::factory()->create())
        ->test(SubmitPerson::class);

    expect($component->instance()->formProgress())->toBe(33);

    $component
        ->set('data.name', 'Ahmad Ali')
        ->set('data.family_name', 'Ali')
        ->set('data.gender', 'male')
        ->set('data.title_ids', ['00000000-0000-0000-0000-0000000000a1'])
        ->set('data.institutions', [['id' => null, 'institution_id' => '00000000-0000-0000-0000-0000000000b1', 'position' => 'Imam', 'is_primary' => true]])
        ->set('data.address.state_id', '00000000-0000-0000-0000-0000000000c1')
        ->set('data.address.city_id', '00000000-0000-0000-0000-0000000000d1')
        ->set('data.address.area_assignments', [
            'administrative_district' => '00000000-0000-0000-0000-0000000000e1',
            'administrative_subdivision' => null,
            'postal_locality' => null,
        ]);

    expect($component->instance()->formProgress())->toBe(100);
});

it('renders the person contribution page with translated copy when the locale changes', function () {
    $user = User::factory()->create();

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('contributions.submit-person'))
        ->assertOk()
        ->assertSee('Sumbangan Komuniti')
        ->assertSee('Tambah Penceramah Baru')
        ->assertSee('Hantar rekod penceramah baru untuk direktori ilmu360°.')
        ->assertDontSee('Tambah Penceramah Baharu')
        ->assertDontSee('Penyemak akan menilainya sebelum diterbitkan.')
        ->assertSee('Maklumat Utama')
        ->assertSee('Hubungi')
        ->assertSee('Semak direktori sedia ada dahulu')
        ->assertSee('Semak Penceramah Sedia Ada')
        ->assertSee('rekod baru')
        ->assertDontSee('Lihat Sumbangan Saya')
        ->assertDontSee('Add a New Person')
        ->assertDontSee('Education')
        ->assertDontSee('Contact Details');
});

it('uses Malay labels and contextual guidance throughout the speaker form', function () {
    app()->setLocale('ms');

    $component = Livewire::actingAs(User::factory()->create())
        ->test(SubmitPerson::class)
        ->assertFormFieldExists('name', function (Field $field): bool {
            expect($field->getLabel())->toBe('Nama Penceramah');

            return true;
        })
        ->assertFormFieldExists('family_name', function (Field $field): bool {
            expect($field->getLabel())->toBe('Nama Bapa / Keluarga');

            return true;
        })
        ->assertFormFieldExists('middle_name', function (Field $field): bool {
            expect($field->getLabel())->toBe('Nama tengah');

            return true;
        })
        ->assertFormFieldExists('title_ids', function (Field $field): bool {
            expect($field->getLabel())->toBe('Gelaran');

            return true;
        })
        ->assertFormFieldExists('names', function (Repeater $field): bool {
            expect($field->getLabel())->toBe('Nama alternatif')
                ->and($field->getAddActionLabel())->toBe('Tambah nama');

            return true;
        })
        ->assertFormFieldExists('institutions', function (Repeater $field): bool {
            expect($field->getLabel())->toBe('Institusi')
                ->and($field->getAddActionLabel())->toBe('Tambah institusi');

            return true;
        })
        ->assertFormFieldExists('address.country_id', function (Field $field): bool {
            expect($field->getLabel())->toBe('Negara');

            return true;
        })
        ->assertFormFieldExists('contactMethods', function (Repeater $field): bool {
            expect($field->getLabel())->toBe('Maklumat Perhubungan')
                ->and($field->getAddActionLabel())->toBe('Tambah maklumat perhubungan');

            return true;
        })
        ->assertFormFieldExists('social_media', function (Repeater $field): bool {
            expect($field->getLabel())->toBe('Media Sosial')
                ->and($field->getAddActionLabel())->toBe('Tambah Media Sosial');

            return true;
        })
        ->assertDontSee('Nama keluarga yang digunakan untuk susunan abjad.');
});

it('uses the corrected Malay labels and guidance on speaker and institution update forms', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    assignPersonOwner($user, $person);

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]))
        ->assertOk()
        ->assertSee('Nama Penceramah')
        ->assertSee('Gunakan nama sebenar')
        ->assertSee('Nama Bapa / Keluarga')
        ->assertDontSee('Nama keluarga yang digunakan untuk susunan abjad.')
        ->assertSee('Foto avatar')
        ->assertSee('Gunakan foto profil segi empat yang jelas untuk avatar utama, sekurang-kurangnya 400x400 piksel.');

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ]))
        ->assertOk()
        ->assertSee('Nama Institusi')
        ->assertSee('Gunakan nama rasmi institusi.')
        ->assertSee('Nama alternatif')
        ->assertSee('Tambah nama')
        ->assertSee('Kongsi penerangan ringkas tentang institusi ini.');
});

it('requires a country for a new speaker contribution', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(SubmitPerson::class)
        ->assertFormFieldExists('address.country_id', function (Select $field): bool {
            expect($field->isRequired())->toBeTrue();

            return true;
        })
        ->set('data.name', 'Speaker Country Required')
        ->set('data.gender', 'male')
        ->set('data.address.country_id', null)
        ->call('submit')
        ->assertHasErrors(['data.address.country_id']);
});

it('requires a country when updating a speaker who already has one', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create(['status' => 'verified']);
    $country = ensureTestMalaysiaCountry();

    syncPrimaryAddressForTest($person, ['country_id' => (string) $country->getKey()]);

    Livewire::actingAs($user)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->assertSet('data.address.country_id', (string) $country->getKey())
        ->set('data.address.country_id')
        ->call('submit')
        ->assertHasErrors(['data.address.country_id' => 'required']);
});

it('includes the selected country in the speaker progress calculation', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('contributions.submit-person'))
        ->assertOk()
        ->assertSee("'address',", false)
        ->assertSee('this.isFilled(currentAddress.country_id)', false);
});

it('shows person affiliation fields on the dedicated create and update forms', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    Livewire::test(SubmitPerson::class)
        ->assertFormFieldVisible('institutions')
        ->set('data.institutions', [[
            'institution_id' => $institution->id,
            'position' => 'Mudir',
            'is_primary' => true,
        ]]);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ])
        ->assertFormFieldVisible('institutions')
        ->set('data.institutions', [[
            'institution_id' => $institution->id,
            'position' => 'Mudir',
            'is_primary' => true,
        ]]);
});

it('stores person affiliations from the dedicated person contribution page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    Livewire::test(SubmitPerson::class)
        ->fillForm([
            'name' => 'Ustaz Pautan Institusi',
            'gender' => 'male',
            'institutions' => [[
                'institution_id' => $institution->id,
                'position' => 'Mudir',
                'is_primary' => true,
            ]],
        ])
        ->call('submit')
        ->assertHasNoErrors();

    $person = Person::query()
        ->with('institutions')
        ->where('name', 'Ustaz Pautan Institusi')
        ->firstOrFail();

    $affiliatedInstitution = $person->institutions->firstWhere('id', $institution->id);

    expect($person->status)->toBe('pending')
        ->and($affiliatedInstitution)->not->toBeNull()
        ->and($affiliatedInstitution?->pivot?->position)->toBe('Mudir')
        ->and($affiliatedInstitution?->pivot?->is_primary)->toBeTruthy();
});

it('renders the institution contribution submission success page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $this->withSession(['contribution_submission_name' => 'Masjid Al-Huda'])
        ->get(route('contributions.submission-success', ['subjectType' => ContributionSubjectType::Institution->publicRouteSegment()]))
        ->assertOk()
        ->assertSee('Masjid Al-Huda')
        ->assertSee(__('Thank you for submitting a new institution.'))
        ->assertSee(__('Jejaki sumbangan anda dan statusnya.'))
        ->assertDontSee('We appreciate you taking the time to grow the ilmu360° directory. Our team will review your submission carefully.')
        ->assertDontSee(__('We will notify you once your submission has been approved or rejected.'))
        ->assertDontSee(__('What happens next?'))
        ->assertSee(__('Explore Institutions'))
        ->assertSee(__('Browse Events'))
        ->assertSee(__('My Contributions'));
});

it('renders the person contribution submission success page', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $this->withSession(['contribution_submission_name' => 'Ustaz Cadangan Baru'])
        ->get(route('contributions.submission-success', ['subjectType' => ContributionSubjectType::Person->publicRouteSegment()]))
        ->assertOk()
        ->assertSee('Ustaz Cadangan Baru')
        ->assertSee(__('Thank you for submitting a new speaker.'))
        ->assertSee(__('Jejaki sumbangan anda dan statusnya.'))
        ->assertDontSee('We appreciate you taking the time to grow the ilmu360° directory. Our team will review your submission carefully.')
        ->assertDontSee(__('We will notify you once your submission has been approved or rejected.'))
        ->assertDontSee(__('What happens next?'))
        ->assertDontSee('Apa yang berlaku seterusnya?')
        ->assertSee(__('Explore Speakers'))
        ->assertSee(__('Browse Events'))
        ->assertSee(__('My Contributions'));
});

it('renders the institution contribution submission success page with translated copy when the locale changes', function () {
    $user = User::factory()->create();

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('contributions.submission-success', ['subjectType' => ContributionSubjectType::Institution->publicRouteSegment()]))
        ->assertOk()
        ->assertSee(__('Thank you for submitting a new institution.'))
        ->assertSee('Jejaki sumbangan anda dan statusnya.')
        ->assertDontSee('Kami menghargai masa anda untuk membantu mengembangkan direktori ilmu360°. Pasukan kami akan menyemak sumbangan anda dengan teliti.')
        ->assertDontSee('Kami akan memaklumkan anda sebaik sahaja sumbangan anda diluluskan atau ditolak.')
        ->assertDontSee('Apa yang berlaku seterusnya?')
        ->assertSee('Terokai Institusi')
        ->assertSee('Lihat Majlis')
        ->assertSee('Sumbangan Saya');
});

it('renders the person contribution submission success page with translated copy when the locale changes', function () {
    $user = User::factory()->create();

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('contributions.submission-success', ['subjectType' => ContributionSubjectType::Person->publicRouteSegment()]))
        ->assertOk()
        ->assertSee('Terima kasih kerana menghantar penceramah baru.')
        ->assertSee('Jejaki sumbangan anda dan statusnya.')
        ->assertDontSee('Apa yang berlaku seterusnya?')
        ->assertDontSee('What happens next?')
        ->assertSee('Terokai Penceramah')
        ->assertSee('Lihat Majlis')
        ->assertSee('Sumbangan Saya');
});

it('keeps reviewer context fields on update suggestion pages', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', ['subjectType' => 'institusi', 'subjectId' => $institution->slug]))
        ->assertOk()
        ->assertSee(__('Explain the change'))
        ->assertSee(__('Optional: add context that helps maintainers review your update faster.'));
});

it('uses organized person form tabs on the public person update page', function () {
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
        ->assertSee(__('Maklumat Utama'))
        ->assertSee(__('Maklumat Tambahan'))
        ->assertSee(__('Afiliasi'))
        ->assertSee(__('Media'))
        ->assertSee(__('Lokasi'))
        ->assertSee(__('Hubungan'))
        ->assertDontSee(__('Pendidikan'));
});

it('keeps person update tab content aligned with its labels', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $component = Livewire::actingAs($user)->test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]);

    $tabs = $component->instance()->getForm('form')->getComponents()[0];

    expect($tabs)->toBeInstanceOf(Tabs::class);

    $tabsByLabel = collect($tabs->getChildComponents())
        ->keyBy(fn (object $tab): string => (string) $tab->getLabel());

    $sectionLabels = static fn (object $tab): array => collect($tab->getChildComponents())
        ->map(fn (object $section): string => (string) $section->getHeading())
        ->all();

    expect($sectionLabels($tabsByLabel->get(__('Afiliasi'))))
        ->toContain(__('Institusi Berafiliasi'))
        ->and($sectionLabels($tabsByLabel->get(__('Lokasi'))))
        ->toContain(__('Address'));
});

it('uses the update form tab structure for new person contributions', function () {
    $user = User::factory()->create();

    $component = Livewire::actingAs($user)->test(SubmitPerson::class);

    $tabs = $component->instance()->getForm('form')->getComponents()[0];

    expect($tabs)->toBeInstanceOf(Tabs::class);

    $tabsByLabel = collect($tabs->getChildComponents())
        ->keyBy(fn (object $tab): string => (string) $tab->getLabel());

    $sectionLabels = static fn (object $tab): array => collect($tab->getChildComponents())
        ->map(fn (object $section): string => (string) $section->getHeading())
        ->all();

    expect($sectionLabels($tabsByLabel->get(__('Maklumat Utama'))))
        ->toContain(__('Maklumat Utama'))
        ->and($sectionLabels($tabsByLabel->get(__('Maklumat Tambahan'))))
        ->toContain(__('Maklumat Tambahan'))
        ->and($sectionLabels($tabsByLabel->get(__('Afiliasi'))))
        ->toContain(__('Institusi Berafiliasi'))
        ->and($sectionLabels($tabsByLabel->get(__('Lokasi'))))
        ->toContain(__('Address'))
        ->and($sectionLabels($tabsByLabel->get(__('Hubungan'))))
        ->toContain(__('Contact'))
        ->toContain(__('Social Media'))
        ->and($sectionLabels($tabsByLabel->get(__('Media'))))
        ->toContain(__('Profile Photo & Media'));
});
