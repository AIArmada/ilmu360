<?php

use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Persons\Enums\AffiliationType;
use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Enums\PersonNameType;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use AIArmada\Persons\Features\Titles\Models\Title;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SubmitInstitution;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SubmitPerson;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SuggestUpdate;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Filament\Forms\Components\FileUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

require_once __DIR__.'/../Support/ContributionPagesFixtures.php';

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('applies direct person affiliation edits for administrators from the suggest update page', function () {
    $user = User::factory()->create();
    $user->assignRole('admin');
    $currentInstitution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $secondaryInstitution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $newInstitution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $person->institutions()->detach();

    Affiliation::create([
        'affiliatable_type' => $person->getMorphClass(),
        'affiliatable_id' => $person->getKey(),
        'institution_id' => $currentInstitution->id,
        'affiliation_type' => AffiliationType::Member->value,
        'position' => 'Imam',
        'is_primary' => true,
    ]);
    Affiliation::create([
        'affiliatable_type' => $person->getMorphClass(),
        'affiliatable_id' => $person->getKey(),
        'institution_id' => $secondaryInstitution->id,
        'affiliation_type' => AffiliationType::Member->value,
        'position' => 'Advisor',
        'is_primary' => false,
    ]);

    assignPersonOwner($user, $person);
    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ])
        ->set('data.institutions', [[
            'institution_id' => $newInstitution->id,
            'position' => 'Mudir',
            'is_primary' => true,
        ], [
            'institution_id' => $secondaryInstitution->id,
            'position' => 'Advisor',
            'is_primary' => false,
        ]])
        ->call('submit')
        ->assertHasNoErrors();

    $person = $person->fresh('institutions');
    $newAffiliation = $person?->institutions->firstWhere('id', $newInstitution->id);
    $secondaryAffiliation = $person?->institutions->firstWhere('id', $secondaryInstitution->id);

    expect($person?->institutions->pluck('id')->all())->toContain($newInstitution->id, $secondaryInstitution->id)
        ->not->toContain($currentInstitution->id)
        ->and($newAffiliation)->not->toBeNull()
        ->and($newAffiliation?->pivot?->position)->toBe('Mudir')
        ->and($newAffiliation?->pivot?->is_primary)->toBeTruthy()
        ->and($secondaryAffiliation?->pivot?->is_primary)->toBeFalsy()
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('syncs person titles from the public update form without exposing alternate names', function () {
    $user = User::factory()->create();
    $user->assignRole('admin');
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $person->names()->delete();
    $person->titleAssignments()->delete();

    $person->names()->create([
        'name_type' => PersonNameType::Display,
        'full_name' => 'Nama Lama',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);
    $firstTitle = Title::query()->where('short_form', 'Syeikhul Maqari')->firstOrFail();
    $secondTitle = Title::query()->where('id', '!=', $firstTitle->getKey())->firstOrFail();
    $oldAssignment = $person->titleAssignments()->create([
        'title_id' => $firstTitle->getKey(),
        'status' => AssignmentStatus::Active,
    ]);

    assignPersonOwner($user, $person);

    Livewire::actingAs($user)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->assertSee(__('Alternative Names'))
        ->assertDontSee(__('Date Awarded'))
        ->assertDontSee(__('Date Expired'))
        ->assertSee(__('Titles'))
        ->set('data.title_ids', [$firstTitle->getKey(), $secondTitle->getKey()])
        ->call('submit')
        ->assertHasNoErrors();

    $person->refresh();

    expect($person->names()->pluck('full_name')->all())
        ->toBe(['Nama Lama'])
        ->and($person->titleAssignments()->count())->toBe(2)
        ->and($person->titleAssignments()->pluck('title_id')->all())
        ->toContain($firstTitle->getKey(), $secondTitle->getKey())
        ->and($person->titleAssignments()->findOrFail($oldAssignment->getKey())->status)
        ->toBe(AssignmentStatus::Active)
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('syncs person media collections when an administrator updates them publicly', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();
    $user->assignRole('admin');
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $person->addMedia(fakeGeneratedImageUpload('old-square.jpg'))
        ->toMediaCollection('square');
    $person->addMedia(fakeGeneratedImageUpload('old-gallery.jpg'))
        ->toMediaCollection('gallery');
    $oldSquareUuid = $person->getFirstMedia('square')?->uuid;
    $oldGalleryUuid = $person->getFirstMedia('gallery')?->uuid;

    assignPersonOwner($user, $person);

    Livewire::actingAs($user)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->fillForm([
            'square' => UploadedFile::fake()->image('new-square.jpg', 1000, 1000),
            'gallery' => [UploadedFile::fake()->image('new-gallery.jpg')],
        ])
        ->call('submit')
        ->assertHasNoErrors();

    $person = $person->fresh();

    expect($person->getMedia('square'))->toHaveCount(1)
        ->and($person->getFirstMedia('square')?->uuid)->not->toBe($oldSquareUuid)
        ->and($person->getMedia('gallery'))->toHaveCount(1)
        ->and($person->getFirstMedia('gallery')?->uuid)->not->toBe($oldGalleryUuid)
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('stages person media from owner contributors for review', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    assignPersonOwner($user, $person);

    Livewire::actingAs($user)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->fillForm([
            'square' => UploadedFile::fake()->image('public-square.jpg', 1000, 1000),
        ])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $person->getKey())->latest()->first();

    expect($request)->not->toBeNull()
        ->and($request->getMedia('pending_media'))->toHaveCount(1)
        ->and($person->fresh()->getMedia('square'))->toBeEmpty();
});

it('exposes Filament action handlers required by public contribution media uploads', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    assignInstitutionOwner($user, $institution);

    $this->actingAs($user);

    expect(method_exists(Livewire::test(SubmitInstitution::class)->instance(), 'mountAction'))->toBeTrue()
        ->and(method_exists(Livewire::test(SubmitPerson::class)->instance(), 'mountAction'))->toBeTrue()
        ->and(method_exists(Livewire::test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->slug,
        ])->instance(), 'mountAction'))->toBeTrue();
});

it('applies direct institution edits for administrators from the suggest update page', function () {
    $user = User::factory()->create();
    $user->assignRole('admin');
    $institution = Institution::factory()->create([
        'name' => 'Masjid Lama',
        'status' => 'verified',
    ]);
    giveContributionPagesInstitutionMapsPlace($institution);
    withGlobalOwnerContext(fn () => $institution->contactMethods()->delete());

    assignInstitutionOwner($user, $institution);
    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => 'institution',
        'subjectId' => $institution->slug,
    ])
        ->set('data.name', 'Masjid Baru')
        ->call('submit')
        ->assertHasNoErrors();

    expect($institution->fresh()->name)->toBe('Masjid Baru')
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('applies direct institution edits when an existing phone contact is present on the suggest update page', function () {
    $user = User::factory()->create();
    $user->assignRole('admin');
    $institution = Institution::factory()->create([
        'name' => 'Masjid Lama',
        'status' => 'verified',
    ]);
    giveContributionPagesInstitutionMapsPlace($institution);
    withGlobalOwnerContext(function () use ($institution): void {
        $institution->contactMethods()->delete();
        $institution->contactMethods()->create([
            'type' => ContactMethodType::Phone->value,
            'purpose' => ContactPurpose::General->value,
            'value' => '+60112223344',
            'is_public' => true,
        ]);
    });

    assignInstitutionOwner($user, $institution);
    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => 'institution',
        'subjectId' => $institution->slug,
    ])
        ->set('data.name', 'Masjid Baru')
        ->call('submit')
        ->assertHasNoErrors();

    expect($institution->fresh()->name)->toBe('Masjid Baru')
        ->and(withGlobalOwnerContext(fn () => $institution->fresh()->contactMethods()->where('type', ContactMethodType::Phone->value)->value('value')))
        ->toBe('+60112223344')
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('applies direct institution address edits for administrators from the suggest update page', function () {
    $user = User::factory()->create();
    $user->assignRole('admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    giveContributionPagesInstitutionMapsPlace($institution);
    withGlobalOwnerContext(fn () => $institution->contactMethods()->delete());

    assignInstitutionOwner($user, $institution);
    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => 'institution',
        'subjectId' => $institution->slug,
    ])
        ->set('data.address.line1', 'No. 21, Jalan Disemak')
        ->call('submit')
        ->assertHasNoErrors();

    expect($institution->fresh()->primaryAddress()?->line1)->toBe('No. 21, Jalan Disemak')
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('applies direct institution cover edits for administrators from the suggest update page', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();
    $user->assignRole('admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    giveContributionPagesInstitutionMapsPlace($institution);

    assignInstitutionOwner($user, $institution);
    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ])
        ->fillForm([
            'cover' => UploadedFile::fake()->image('institution-cover.jpg', 1600, 900),
        ])
        ->call('submit')
        ->assertHasNoErrors();

    expect($institution->fresh()->getMedia('cover'))->toHaveCount(1)
        ->and($institution->fresh()->getFirstMedia('cover'))->not->toBeNull()
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('applies direct institution gallery edits for administrators from the suggest update page', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();
    $user->assignRole('admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    giveContributionPagesInstitutionMapsPlace($institution);

    assignInstitutionOwner($user, $institution);
    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ])
        ->fillForm([
            'gallery' => [UploadedFile::fake()->image('institution-gallery.jpg', 1600, 900)],
        ])
        ->call('submit')
        ->assertHasNoErrors();

    expect($institution->fresh()->getMedia('gallery'))->toHaveCount(1)
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('requires replacement and preserves the original date when an administrator proposes a new day', function () {
    config(['events.features.owner.enabled' => false]);
    $user = User::factory()->create();
    $user->assignRole('admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Sensitif',
        'status' => 'approved',
        'published_at' => now()->subMinute(),
        'delivery_mode' => EventFormat::InPerson,
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'starts_at' => now()->addDays(4)->setTime(20, 0),
        'ends_at' => now()->addDays(4)->setTime(21, 0),
    ]);
    $originalStart = $event->fresh()->starts_at;
    $event->setPrimaryOrganizer($institution);
    $languageId = languageId('ms');
    $event->syncLanguages([$languageId]);

    assignInstitutionOwner($user, $institution);
    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ])
        ->set('data.event_date', now()->addDays(8)->toDateString())
        ->set('data.prayer_time', EventPrayerTime::LainWaktu->value)
        ->set('data.custom_time', '20:00')
        ->set('data.end_time', '21:00')
        ->assertSet('data.language_ids', [$languageId])
        ->set('data.domain_tags', [submitEventTerm('domain')->getKey()])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('changeReviewDecision', 'replacement_required');

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and($event->fresh()->starts_at->equalTo($originalStart))->toBeTrue()
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('redirects replacement drafts to the scoped urus event editor', function () {
    config(['events.features.owner.enabled' => false]);
    $user = User::factory()->create();
    $user->assignRole('admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Sensitif Redirect',
        'status' => 'approved',
        'published_at' => now()->subMinute(),
        'delivery_mode' => EventFormat::InPerson,
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'starts_at' => now()->addDays(4)->setTime(20, 0),
        'ends_at' => now()->addDays(4)->setTime(21, 0),
    ]);
    $event->setPrimaryOrganizer($institution);
    $event->syncLanguages([languageId('ms')]);

    assignInstitutionOwner($user, $institution);
    $this->actingAs($user);

    $component = Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ])
        ->set('data.event_date', now()->addDays(8)->toDateString())
        ->set('data.prayer_time', EventPrayerTime::LainWaktu->value)
        ->set('data.custom_time', '20:00')
        ->set('data.end_time', '21:00')
        ->set('data.language_ids', [languageId('ms')])
        ->set('data.domain_tags', [submitEventTerm('domain')->getKey()])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('changeReviewDecision', 'replacement_required');

    $component->call('createReplacementDraft');

    $replacement = App\Features\Events\Models\EventReplacementDraft::query()
        ->where('source_event_id', (string) $event->getKey())
        ->sole();
    $tenant = urusTenantForSubject($institution);

    $component->assertRedirect(App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource::getUrl('edit', [
        'record' => (string) $replacement->draft_event_id,
    ], panel: 'urus', tenant: $tenant));

    expect(Route::has('dashboard.events.edit'))->toBeFalse();
});

it('shows the richer event update controls for maintainers', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Dengan Media',
        'status' => 'approved',
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'institution_id' => $institution->id,
        'starts_at' => now()->addDays(4)->setTime(20, 0),
    ]);
    $event->setPrimaryOrganizer($institution);

    assignInstitutionOwner($user, $institution);

    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ])
        ->assertFormFieldVisible('event_date')
        ->assertFormFieldVisible('prayer_time')
        ->assertFormFieldVisible('primary_organizer_institution_id')
        ->assertFormFieldVisible('cover')
        ->assertFormFieldVisible('poster')
        ->assertFormFieldVisible('gallery');
});

it('enforces the public submission aspect ratios on the event update page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Dengan Nisbah Media',
        'status' => 'approved',
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'institution_id' => $institution->id,
        'starts_at' => now()->addDays(4)->setTime(20, 0),
    ]);
    $event->setPrimaryOrganizer($institution);

    assignInstitutionOwner($user, $institution);

    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ])
        ->assertFormFieldExists('cover', function (FileUpload $upload): bool {
            $aspectRatioOptions = array_keys($upload->getImageEditorAspectRatioOptionsForJs());

            expect($upload->getImageAspectRatio())
                ->toBe('16:9')
                ->and($aspectRatioOptions)
                ->toContain('16:9')
                ->toHaveCount(2);

            return true;
        })
        ->assertFormFieldExists('poster', function (FileUpload $upload): bool {
            $aspectRatioOptions = array_keys($upload->getImageEditorAspectRatioOptionsForJs());

            expect($upload->getImageAspectRatio())
                ->toBe('3:4')
                ->and($aspectRatioOptions)
                ->toContain('3:4')
                ->toHaveCount(2);

            return true;
        })
        ->fillForm([
            'cover' => UploadedFile::fake()->image('square-cover.jpg', 400, 400),
            'poster' => UploadedFile::fake()->image('square-poster.jpg', 400, 400),
        ])
        ->call('submit')
        ->assertHasErrors(['data.cover', 'data.poster']);
});

it('uses the canonical 1:1 square ratio on the public speaker form', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(SubmitPerson::class)
        ->assertFormFieldExists('square', function (FileUpload $upload): bool {
            expect($upload->getImageAspectRatio())->toBe('1:1');

            return true;
        })
        ->assertFormFieldDoesNotExist('cover');
});

it('renders the submit-style waktu field on the event update page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Ada Waktu',
        'status' => 'approved',
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'institution_id' => $institution->id,
        'starts_at' => now()->addDays(3)->setTime(20, 0),
        'timing_mode' => TimingMode::Absolute->value,
    ]);
    $event->setPrimaryOrganizer($institution);

    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ]))
        ->assertOk()
        ->assertSee(__('Waktu'))
        ->assertSee(__('Masa Mula'))
        ->assertSee(__('Jenis Penganjur'));
});

it('prefills submit-style organizer and location fields on the event update page', function () {
    $user = User::factory()->create();
    $organizerInstitution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $venue = Venue::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->create([
        'title' => 'Majlis Dengan Lokasi Venue',
        'status' => 'approved',
        'delivery_mode' => EventFormat::InPerson,
        'institution_id' => null,
        'default_venue_id' => $venue->id,
        'starts_at' => now()->addDays(4)->setTime(20, 0),
    ]);
    $event->setPrimaryOrganizer($organizerInstitution);

    assignInstitutionOwner($user, $organizerInstitution);

    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ])
        ->assertSet('data.primary_organizer_id', $organizerInstitution->id)
        ->assertSet('data.primary_organizer_kind', 'institution')
        ->assertSet('data.primary_organizer_institution_id', $organizerInstitution->id)
        ->assertSet('data.location_same_as_institution', false)
        ->assertSet('data.location_type', 'venue')
        ->assertSet('data.location_venue_id', $venue->id);
});

it('normalizes submit-style organizer and location changes on the event update page', function () {
    $this->seed(EventRoleSeeder::class);

    config(['events.features.owner.enabled' => false]);
    $user = User::factory()->create();
    $user->assignRole('admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $venue = Venue::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Tukar Penganjur',
        'status' => 'approved',
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'delivery_mode' => EventFormat::InPerson,
        'institution_id' => $institution->id,
        'default_venue_id' => null,
        'timing_mode' => TimingMode::Absolute,
        'prayer_reference' => null,
        'prayer_offset' => null,
        'prayer_display_text' => null,
        'starts_at' => CarbonImmutable::parse('2027-03-20 20:00:00', 'Asia/Kuala_Lumpur')->utc(),
        'ends_at' => CarbonImmutable::parse('2027-03-20 21:00:00', 'Asia/Kuala_Lumpur')->utc(),
    ]);
    $event->setPrimaryOrganizer($institution);

    assignInstitutionOwner($user, $institution);
    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ])
        ->set('data.primary_organizer_kind', 'person')
        ->set('data.primary_organizer_id', $person->id)
        ->set('data.primary_organizer_person_id', $person->id)
        ->set('data.location_same_as_institution', false)
        ->set('data.location_type', 'venue')
        ->set('data.location_venue_id', $venue->id)
        ->set('data.language_ids', [languageId('ms')])
        ->set('data.domain_tags', [submitEventTerm('domain')->getKey()])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('changeReviewDecision', 'replacement_required')
        ->assertSee(__('Change Review'));

    $involvement = $event->fresh()->primaryOrganizerInvolvement;
    $updatedEvent = $event->fresh();

    expect($involvement?->involveable_type)->toBe($institution->getMorphClass())
        ->and($involvement?->involveable_id)->toBe((string) $institution->getKey())
        ->and($updatedEvent?->institution_id)->toBe($institution->id)
        ->and($updatedEvent?->default_venue_id)->toBeNull()
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('removes the workflow explainer from the event update page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Komuniti',
        'status' => 'approved',
        'starts_at' => now()->addDays(3),
    ]);

    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ]))
        ->assertOk()
        ->assertDontSee(__('Structured change set'))
        ->assertDontSee(__('Owner or admin review'))
        ->assertDontSee(__('History is preserved'));
});

it('creates pending update requests for non-maintainer suggestions', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'description' => 'Old description',
        'status' => 'verified',
    ]);
    giveContributionPagesInstitutionMapsPlace($institution);
    withGlobalOwnerContext(fn () => $institution->contactMethods()->delete());

    $this->actingAs($user);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => 'institution',
        'subjectId' => $institution->slug,
    ])
        ->set('data.description', 'Updated community description')
        ->set('data.address.line1', 'No. 8, Jalan Baru')
        ->set('data.proposer_note', 'This institution recently expanded its programs.')
        ->call('submit')
        ->assertHasNoErrors();

    $request = ContributionRequest::query()->latest('created_at')->first();

    expect($request)->not->toBeNull()
        ->and($request?->type)->toBe(ContributionRequestType::Update)
        ->and($request?->entity_id)->toBe($institution->id)
        ->and($request?->status)->toBe(ContributionRequestStatus::Pending)
        ->and(trim(strip_tags((string) ($request?->proposed_data['description'] ?? ''))))->toBe('Updated community description')
        ->and(data_get($request?->proposed_data, 'address.line1'))->toBe('No. 8, Jalan Baru');
});

it('shows the pending request notice below the heading and hides update controls', function () {
    app()->setLocale('ms');

    $user = User::factory()->create();
    $proposer = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    ContributionRequest::factory()->create([
        'proposer_id' => $proposer->id,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    $this->actingAs($user);

    $component = Livewire::test(SuggestUpdate::class, [
        'subjectType' => 'institution',
        'subjectId' => $institution->slug,
    ]);

    $component
        ->assertSeeInOrder([
            __('Suggest an Update'),
            __('Pending Request'),
            __('A contribution request for this record is already pending. Please wait for it to be reviewed before submitting another.'),
        ])
        ->assertDontSee(__('Submit Update Request'))
        ->call('submit')
        ->assertHasErrors(['data']);

    expect(ContributionRequest::query()
        ->where('entity_type', $institution->getMorphClass())
        ->where('entity_id', $institution->getKey())
        ->count())->toBe(1);
});
