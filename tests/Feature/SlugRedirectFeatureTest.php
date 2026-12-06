<?php

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\CommerceSupport\Contracts\SlugRedirectRecorder;
use AIArmada\CommerceSupport\Features\SlugRedirects\Models\SlugRedirect;
use AIArmada\CommerceSupport\Persistence\CanonicalSlug;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use App\Features\Events\Actions\Authoring\GenerateEventSlugAction;
use App\Features\Events\Actions\Authoring\SyncEventKeyPeopleAction;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Actions\GenerateInstitutionSlugAction;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Api\PersonWorkflow;
use App\Features\Persons\Models\Person;
use App\Features\Places\Actions\Venues\GenerateVenueSlugAction;
use App\Features\Places\EntryPoints\Filament\Forms\VenueFormSchema;
use App\Features\Places\Models\Venue;
use App\Features\References\Api\ReferenceWorkflow;
use App\Features\References\Models\Reference;
use App\Features\SlugRedirects\Api\SlugRedirectAdministration;
use App\Features\SlugRedirects\EntryPoints\Filament\Resources\SlugRedirects\Pages\CreateSlugRedirect;
use App\Features\SlugRedirects\EntryPoints\Filament\Resources\SlugRedirects\Pages\EditSlugRedirect;
use App\Features\SlugRedirects\EntryPoints\Filament\Resources\SlugRedirects\Pages\ListSlugRedirects;
use App\Features\SlugRedirects\EntryPoints\Filament\Resources\SlugRedirects\Schemas\SlugRedirectForm;
use App\Features\SlugRedirects\EntryPoints\Filament\Resources\SlugRedirects\SlugRedirectResource;
use App\Features\SlugRedirects\Policies\SlugRedirectPolicy;
use App\Models\User;
use App\Platform\Admin\FilamentResourceRegistry;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

it('registers public slug route binders during app boot', function () {
    foreach (['event', 'institution', 'person', 'venue', 'reference'] as $parameter) {
        expect(app('router')->getBindingCallback($parameter))
            ->not->toBeNull();
    }

    expect(app(FilamentResourceRegistry::class)->all())
        ->toContain(SlugRedirectResource::class)
        ->and(Gate::getPolicyFor(SlugRedirect::class))
        ->toBeInstanceOf(SlugRedirectPolicy::class);
});

it('creates an institution slug redirect only after the old public path has been visited', function () {
    $proposer = User::factory()->create();
    $geography = createSlugRedirectGeography();

    $institution = createContributionInstitution([
        'name' => 'Masjid Lama',
        'type' => 'masjid',
        'address' => slugRedirectAddressPayload($geography),
    ], $proposer);

    $oldPath = route('institutions.show', $institution, false);
    $oldSlug = $institution->slug;
    recordVisitedPath($oldPath);

    $institution->update([
        'name' => 'Masjid Baru',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    app(GenerateInstitutionSlugAction::class)->syncInstitutionSlugsForName('Masjid Baru');

    $redirect = SlugRedirect::query()->where('source_path', $oldPath)->firstOrFail();

    expect($redirect->source_slug)->toBe($oldSlug)
        ->and($redirect->source_path)->toBe($oldPath)
        ->and($redirect->destination_slug)->toBe($institution->fresh()->slug)
        ->and($redirect->destination_path)->toBe(route('institutions.show', $institution->fresh(), false));
});

it('creates a person slug redirect when a visited slug changes', function () {
    $proposer = User::factory()->create();
    $country = createSlugRedirectCountry();

    $person = createContributionPerson([
        'name' => 'Ustaz Lama',
        'gender' => 'male',
        'country_id' => (string) $country->getKey(),
    ], $proposer);

    $oldPath = route('persons.show', $person, false);
    $oldSlug = $person->slug;
    recordVisitedPath($oldPath);

    $person->update([
        'name' => 'Ustaz Baru',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    app(PersonWorkflow::class)->syncSlugsForName('Ustaz Baru');

    $redirect = SlugRedirect::query()->where('source_path', $oldPath)->firstOrFail();

    expect($redirect->source_slug)->toBe($oldSlug)
        ->and($redirect->source_path)->toBe($oldPath)
        ->and($redirect->destination_slug)->toBe($person->fresh()->slug)
        ->and($redirect->destination_path)->toBe(route('persons.show', $person->fresh(), false));
});

it('creates a reference slug redirect when a visited title slug changes', function () {
    $reference = Reference::query()->create([
        'title' => 'Kitab Lama',
        'type' => 'book',
        'status' => 'verified',
    ]);

    $oldPath = route('references.show', $reference, false);
    $oldSlug = $reference->slug;
    recordVisitedPath($oldPath);

    $reference->update([
        'title' => 'Kitab Baru',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    app(ReferenceWorkflow::class)->syncSlugsForTitle('Kitab Baru');

    $redirect = SlugRedirect::query()->where('source_path', $oldPath)->firstOrFail();

    expect($redirect->source_slug)->toBe($oldSlug)
        ->and($redirect->source_path)->toBe($oldPath)
        ->and($redirect->destination_slug)->toBe($reference->fresh()->slug)
        ->and($redirect->destination_path)->toBe(route('references.show', $reference->fresh(), false));
});

it('persists canonical slug changes through the shared slug synchronizer', function () {
    $reference = Reference::query()->create([
        'title' => 'Kitab Sinkron Lama',
        'type' => 'book',
        'status' => 'verified',
    ]);

    $oldPath = route('references.show', $reference, false);
    recordVisitedPath($oldPath);

    $didChange = CanonicalSlug::persist($reference, 'kitab-sinkron-baru', app(SlugRedirectRecorder::class));

    $reference->refresh();
    $redirect = SlugRedirect::query()->where('source_path', $oldPath)->firstOrFail();

    expect($didChange)->toBeTrue()
        ->and($reference->slug)->toBe('kitab-sinkron-baru')
        ->and($redirect->source_slug)->toBe('kitab-sinkron-lama')
        ->and($redirect->destination_slug)->toBe('kitab-sinkron-baru')
        ->and($redirect->destination_path)->toBe(route('references.show', $reference, false));
});

it('creates an event slug redirect when a visited dated slug changes', function () {
    $event = createSlugRedirectEvent(
        id: '00000000-0000-0000-0000-000000000071',
        title: 'Majlis Lama',
        slug: 'majlis-lama-12-4-26',
        startsAt: Carbon::parse('2026-04-12 20:00:00', 'Asia/Kuala_Lumpur')->utc(),
    );

    $oldPath = route('events.show', $event, false);
    $oldSlug = $event->slug;
    recordVisitedPath($oldPath);

    $event->update([
        'title' => 'Majlis Baru',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    app(GenerateEventSlugAction::class)->syncEventSlugsForTitle('Majlis Baru');

    $redirect = SlugRedirect::query()->where('source_path', $oldPath)->firstOrFail();

    expect($redirect->source_slug)->toBe($oldSlug)
        ->and($redirect->source_path)->toBe($oldPath)
        ->and($redirect->destination_slug)->toBe($event->fresh()->slug)
        ->and($redirect->destination_path)->toBe(route('events.show', $event->fresh(), false));
});

it('creates an event slug redirect even when the old slug was never visited', function () {
    $event = createSlugRedirectEvent(
        id: '00000000-0000-0000-0000-000000000074',
        title: 'Majlis Tanpa Lawatan',
        slug: 'majlis-tanpa-lawatan-12-4-26',
        startsAt: Carbon::parse('2026-04-12 20:00:00', 'Asia/Kuala_Lumpur')->utc(),
    );

    $oldPath = route('events.show', $event, false);
    $oldSlug = $event->slug;

    $event->update([
        'title' => 'Majlis Tanpa Lawatan Baru',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    app(GenerateEventSlugAction::class)->syncEventSlugsForTitle('Majlis Tanpa Lawatan Baru');

    $redirect = SlugRedirect::query()->where('source_path', $oldPath)->firstOrFail();

    expect($oldSlug)->not->toBe($event->fresh()->slug)
        ->and($redirect->source_slug)->toBe($oldSlug)
        ->and($redirect->destination_slug)->toBe($event->fresh()->slug)
        ->and($redirect->destination_path)->toBe(route('events.show', $event->fresh(), false));

    $this->get($oldPath)
        ->assertStatus(301)
        ->assertRedirect(route('events.show', $event->fresh()));

    $redirect->refresh();

    expect($redirect->redirect_count)->toBe(1)
        ->and($redirect->last_redirected_at)->not->toBeNull();
});

it('redirects old event slugs when a related person slug changes', function () {
    $this->seed(EventRoleSeeder::class);

    $person = Person::factory()->create([
        'name' => 'Habib Umar',
        'slug' => 'habib-umar',
        'status' => 'verified',
    ]);

    $event = createSlugRedirectEvent(
        id: '00000000-0000-0000-0000-000000000072',
        title: 'Majlis Penceramah Lama',
        slug: 'majlis-penceramah-lama-habib-umar-12-4-26',
        startsAt: Carbon::parse('2026-04-12 20:00:00', 'Asia/Kuala_Lumpur')->utc(),
    );

    app(SyncEventKeyPeopleAction::class)->syncEvent($event, [$person->id]);

    $oldPath = route('events.show', $event->fresh(), false);
    recordVisitedPath($oldPath);

    $person->update([
        'name' => 'Habib Umar Abdullah',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    app(PersonWorkflow::class)->syncSlugsForName('Habib Umar Abdullah');
    app(GenerateEventSlugAction::class)->syncEventSlugsForPersonName('Habib Umar Abdullah');

    $redirect = SlugRedirect::query()->where('source_path', $oldPath)->firstOrFail();

    expect($redirect->source_path)->toBe($oldPath)
        ->and($redirect->destination_path)->toBe(route('events.show', $event->fresh(), false));

    $this->get($oldPath)
        ->assertRedirect(route('events.show', $event->fresh()));
});

it('redirects old event slugs when only the organizer person changes', function () {
    $expectedSuffix = Carbon::parse('2026-04-12', 'Asia/Kuala_Lumpur')->format('j-n-y');

    $person = Person::factory()->create([
        'name' => 'Habib Umar',
        'slug' => 'habib-umar',
        'status' => 'verified',
    ]);

    $event = createSlugRedirectEvent(
        id: '00000000-0000-0000-0000-000000000073',
        title: 'Majlis Organizer Tukar',
        slug: 'majlis-organizer-tukar-12-4-26',
        startsAt: Carbon::parse('2026-04-12 20:00:00', 'Asia/Kuala_Lumpur')->utc(),
    );

    $oldPath = route('events.show', $event, false);
    recordVisitedPath($oldPath);

    $event->refresh();
    OwnerContext::withOwner(null, function () use ($event, $person): void {
        $event->setPrimaryOrganizer($person);
        app(GenerateEventSlugAction::class)->syncEventSlugsForTitle($event->title);
    });

    $redirect = SlugRedirect::query()->where('source_path', $oldPath)->firstOrFail();

    expect($event->fresh()?->slug)->toBe(sprintf(
        'majlis-organizer-tukar-%s-%s',
        $person->fresh()?->slug,
        $expectedSuffix,
    ))
        ->and($redirect->source_path)->toBe($oldPath)
        ->and($redirect->destination_path)->toBe(route('events.show', $event->fresh(), false));

    $this->get($oldPath)
        ->assertRedirect(route('events.show', $event->fresh()));
});

it('does not create redirect rows for unvisited slug changes', function () {
    $proposer = User::factory()->create();
    $geography = createSlugRedirectGeography();

    $institution = createContributionInstitution([
        'name' => 'Masjid Tidak Dilawat',
        'type' => 'masjid',
        'address' => slugRedirectAddressPayload($geography),
    ], $proposer);

    $oldPath = route('institutions.show', $institution, false);
    $oldSlug = $institution->slug;

    $institution->update([
        'name' => 'Masjid Tidak Dilawat Baru',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    // Sync changes slug but does NOT create redirect (no visit recorded for non-Event)
    app(GenerateInstitutionSlugAction::class)->syncInstitutionSlugsForName('Masjid Tidak Dilawat Baru');

    expect($oldSlug)->not->toBe($institution->fresh()->slug)
        ->and(SlugRedirect::query()->where('source_path', $oldPath)->exists())->toBeFalse();

    $this->get($oldPath)
        ->assertNotFound();
});

it('creates a venue slug redirect when a visited geographic slug changes', function () {
    $geography = createSlugRedirectGeography();

    $venueId = VenueFormSchema::createOptionUsing([
        'name' => 'Dewan Lama',
        'type' => 'dewan',
        'address' => slugRedirectAddressPayload($geography),
    ]);

    $venue = Venue::query()->findOrFail($venueId);

    $oldPath = route('venues.show', $venue, false);
    $oldSlug = $venue->slug;
    recordVisitedPath($oldPath);

    $venue->update([
        'name' => 'Dewan Baru',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    app(GenerateVenueSlugAction::class)->syncVenueSlugsForName('Dewan Baru');

    $redirect = SlugRedirect::query()->where('source_path', $oldPath)->firstOrFail();

    expect($redirect->source_slug)->toBe($oldSlug)
        ->and($redirect->source_path)->toBe($oldPath)
        ->and($redirect->destination_slug)->toBe($venue->fresh()->slug)
        ->and($redirect->destination_path)->toBe(route('venues.show', $venue->fresh(), false));
});

it('redirects old venue slugs to the current canonical public url', function () {
    $geography = createSlugRedirectGeography();

    $venueId = VenueFormSchema::createOptionUsing([
        'name' => 'Dewan Laluan Lama',
        'type' => 'dewan',
        'address' => slugRedirectAddressPayload($geography),
    ]);

    $venue = Venue::query()->findOrFail($venueId);

    $oldPath = route('venues.show', $venue, false);
    recordVisitedPath($oldPath);

    $venue->update([
        'name' => 'Dewan Laluan Baru',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    app(GenerateVenueSlugAction::class)->syncVenueSlugsForName('Dewan Laluan Baru');

    $this->get($oldPath)
        ->assertRedirect(route('venues.show', $venue->fresh()));
});

it('redirects old institution slugs to the current canonical public url', function () {
    $proposer = User::factory()->create();
    $geography = createSlugRedirectGeography();

    $institution = createContributionInstitution([
        'name' => 'Masjid Laluan Lama',
        'type' => 'masjid',
        'address' => slugRedirectAddressPayload($geography),
    ], $proposer);

    $oldPath = route('institutions.show', $institution, false);
    recordVisitedPath($oldPath);

    $institution->update([
        'name' => 'Masjid Laluan Baru',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    app(GenerateInstitutionSlugAction::class)->syncInstitutionSlugsForName('Masjid Laluan Baru');

    $this->get($oldPath)
        ->assertRedirect(route('institutions.show', $institution->fresh()));
});

it('shows slug redirects in the admin resource table', function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $proposer = User::factory()->create();
    $geography = createSlugRedirectGeography();

    $institution = createContributionInstitution([
        'name' => 'Masjid Admin Lama',
        'type' => 'masjid',
        'address' => slugRedirectAddressPayload($geography),
    ], $proposer);

    $oldPath = route('institutions.show', $institution, false);
    recordVisitedPath($oldPath);

    $institution->update([
        'name' => 'Masjid Admin Baru',
    ]);

    // afterCommit observer never fires: RefreshDatabase rolls back
    app(GenerateInstitutionSlugAction::class)->syncInstitutionSlugsForName('Masjid Admin Baru');

    $redirect = SlugRedirect::query()->where('source_path', $oldPath)->firstOrFail();

    Livewire::actingAs($administrator)
        ->test(ListSlugRedirects::class)
        ->assertCanSeeTableRecords([$redirect])
        ->assertSee($redirect->source_path)
        ->assertSee($redirect->destination_path);
});

it('allows administrators to create slug redirects in the admin resource', function () {
    $administrator = slugRedirectAdministrator();
    $proposer = User::factory()->create();
    $geography = createSlugRedirectGeography();

    $institution = createContributionInstitution([
        'name' => 'Masjid CRUD Baru',
        'type' => 'masjid',
        'address' => slugRedirectAddressPayload($geography),
    ], $proposer);

    Livewire::actingAs($administrator)
        ->test(CreateSlugRedirect::class)
        ->fillForm([
            'redirectable_type' => 'institution',
            'redirectable_id' => (string) $institution->getKey(),
            'source_slug' => 'masjid-crud-lama-shah-alam-petaling-selangor-my',
            'redirect_count' => 0,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $redirect = SlugRedirect::query()
        ->where('source_path', '/institusi/masjid-crud-lama-shah-alam-petaling-selangor-my')
        ->firstOrFail();

    expect($redirect->redirectable_type)->toBe('institution')
        ->and($redirect->redirectable_id)->toBe((string) $institution->getKey())
        ->and($redirect->source_slug)->toBe('masjid-crud-lama-shah-alam-petaling-selangor-my')
        ->and($redirect->source_path)->toBe('/institusi/masjid-crud-lama-shah-alam-petaling-selangor-my')
        ->and($redirect->destination_slug)->toBe($institution->slug)
        ->and($redirect->destination_path)->toBe(route('institutions.show', $institution, false));
});

it('allows administrators to edit slug redirects without changing usage metrics', function () {
    $administrator = slugRedirectAdministrator();
    $proposer = User::factory()->create();
    $geography = createSlugRedirectGeography();

    $institution = createContributionInstitution([
        'name' => 'Masjid CRUD Edit',
        'type' => 'masjid',
        'address' => slugRedirectAddressPayload($geography),
    ], $proposer);

    $firstVisitedAt = Carbon::parse('2026-01-15 12:00:00', 'UTC');
    $lastRedirectedAt = Carbon::parse('2026-02-18 09:30:00', 'UTC');

    $redirect = SlugRedirect::query()->forceCreate([
        'redirectable_type' => $institution->getMorphClass(),
        'redirectable_id' => (string) $institution->getKey(),
        'source_slug' => 'masjid-crud-asal-shah-alam-petaling-selangor-my',
        'source_path' => '/institusi/masjid-crud-asal-shah-alam-petaling-selangor-my',
        'destination_slug' => $institution->slug,
        'destination_path' => route('institutions.show', $institution, false),
        'first_visited_at' => $firstVisitedAt,
        'last_redirected_at' => $lastRedirectedAt,
        'redirect_count' => 1,
    ]);

    Livewire::actingAs($administrator)
        ->test(EditSlugRedirect::class, ['record' => $redirect->getKey()])
        ->fillForm([
            'redirectable_type' => 'institution',
            'redirectable_id' => (string) $institution->getKey(),
            'source_slug' => 'masjid-crud-kemaskini-shah-alam-petaling-selangor-my',
            'redirect_count' => 7,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $redirect->refresh();

    expect($redirect->source_slug)->toBe('masjid-crud-kemaskini-shah-alam-petaling-selangor-my')
        ->and($redirect->source_path)->toBe('/institusi/masjid-crud-kemaskini-shah-alam-petaling-selangor-my')
        ->and($redirect->redirect_count)->toBe(1)
        ->and($redirect->first_visited_at?->toDateTimeString())->toBe($firstVisitedAt->toDateTimeString())
        ->and($redirect->last_redirected_at?->toDateTimeString())->toBe($lastRedirectedAt->toDateTimeString())
        ->and($redirect->destination_slug)->toBe($institution->slug)
        ->and($redirect->destination_path)->toBe(route('institutions.show', $institution, false));
});

it('allows administrators to delete slug redirects in the admin resource', function () {
    $administrator = slugRedirectAdministrator();
    $proposer = User::factory()->create();
    $geography = createSlugRedirectGeography();

    $institution = createContributionInstitution([
        'name' => 'Masjid CRUD Padam',
        'type' => 'masjid',
        'address' => slugRedirectAddressPayload($geography),
    ], $proposer);

    $redirect = SlugRedirect::query()->forceCreate([
        'redirectable_type' => $institution->getMorphClass(),
        'redirectable_id' => (string) $institution->getKey(),
        'source_slug' => 'masjid-crud-padam-shah-alam-petaling-selangor-my',
        'source_path' => '/institusi/masjid-crud-padam-shah-alam-petaling-selangor-my',
        'destination_slug' => $institution->slug,
        'destination_path' => route('institutions.show', $institution, false),
        'redirect_count' => 0,
    ]);

    Livewire::actingAs($administrator)
        ->test(ListSlugRedirects::class)
        ->callTableAction('delete', $redirect->getKey())
        ->assertHasNoTableActionErrors();

    expect(SlugRedirect::query()->find($redirect->getKey()))->toBeNull();
});

it('searches and labels every registered slug subject type', function (): void {
    $institution = Institution::factory()->create([
        'name' => 'Masjid Semua Jenis',
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'name' => 'Ustazah Semua Jenis',
        'status' => 'verified',
    ]);
    $event = createSlugRedirectEvent(
        id: '00000000-0000-0000-0000-000000000072',
        title: 'Kuliah Semua Jenis',
        slug: 'kuliah-semua-jenis-13-4-26',
        startsAt: Carbon::parse('2026-04-13 20:00:00', 'Asia/Kuala_Lumpur')->utc(),
    );
    $reference = Reference::query()->create([
        'title' => 'Kitab Semua Jenis',
        'type' => 'book',
        'status' => 'verified',
    ]);
    $geography = createSlugRedirectGeography();
    $venueId = VenueFormSchema::createOptionUsing([
        'name' => 'Dewan Semua Jenis',
        'type' => 'dewan',
        'address' => slugRedirectAddressPayload($geography),
    ]);
    $venue = Venue::query()->findOrFail($venueId);

    $cases = [
        ['institution', 'Masjid Semua', $institution->getKey(), $institution->name],
        ['person', 'Ustazah Semua', $person->getKey(), $person->formatted_name],
        ['event', 'Kuliah Semua', $event->getKey(), $event->title],
        ['reference', 'Kitab Semua', $reference->getKey(), $reference->title],
        ['venue', 'Dewan Semua', $venue->getKey(), $venue->name],
    ];

    foreach ($cases as [$type, $term, $id, $label]) {
        $results = SlugRedirectForm::redirectableSearchResults($type, $term);

        expect($results)->toHaveKey((string) $id);

        $record = match ($type) {
            'institution' => Institution::query()->findOrFail($id),
            'person' => Person::query()->findOrFail($id),
            'event' => Event::query()->findOrFail($id),
            'reference' => Reference::query()->findOrFail($id),
            default => Venue::query()->findOrFail($id),
        };

        expect(SlugRedirectForm::redirectableOptionLabel($type, $id))
            ->toBe($label.' ('.$record->slug.')');
    }
});

function createSlugRedirectCountry(
    string $countryName = 'Malaysia',
    string $countryIso2 = 'MY',
    string $countryIso3 = 'MYS',
    int|string|null $countryId = null,
    string $phoneCode = '60',
): AddressCountry {
    $country = $countryId !== null
        ? AddressCountry::query()->find((string) $countryId)
        : null;

    if ($country instanceof AddressCountry) {
        return $country;
    }

    $country = AddressCountry::query()->where('iso2', strtoupper($countryIso2))->first();

    if ($country instanceof AddressCountry) {
        return $country;
    }

    $country = new AddressCountry;
    $country->forceFill([
        'name' => $countryName,
        'iso2' => $countryIso2,
        'iso3' => $countryIso3,
        'phone_code' => $phoneCode,
        'region' => 'Asia',
        'subregion' => 'South-Eastern Asia',
    ]);

    if ($countryId !== null) {
        $country->forceFill([
            'id' => (string) $countryId,
        ]);
    }

    $country->save();

    return $country;
}

function slugRedirectAdministrator(): User
{
    test()->seed(RoleSeeder::class);
    test()->seed(PermissionSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    return $administrator;
}

/**
 * @return array{country: AddressCountry, state: State, district: AddressArea, subdistrict: AddressArea}
 */
function createSlugRedirectGeography(): array
{
    $geo = createTestPackageGeography('Selangor', 'Petaling', 'Shah Alam');

    return [
        'country' => $geo['country'],
        'state' => $geo['state'],
        'district' => $geo['district'],
        'subdistrict' => $geo['subdistrict'],
    ];
}

/**
 * @param  array{country: AddressCountry, state: State, district: AddressArea, subdistrict: AddressArea}  $geography
 * @return array<string, mixed>
 */
function slugRedirectAddressPayload(array $geography): array
{
    return [
        'country_id' => (string) $geography['country']->getKey(),
        'state_id' => (string) $geography['state']->getKey(),
        'country_code' => (string) $geography['country']->iso2,
        'area_assignments' => [
            'administrative_district' => (string) $geography['district']->getKey(),
            'administrative_subdivision' => (string) $geography['subdistrict']->getKey(),
        ],
    ];
}

function recordVisitedPath(string $path): void
{
    $trackedProperty = TrackedProperty::query()
        ->withoutOwnerScope()
        ->whereNull('owner_type')
        ->whereNull('owner_id')
        ->where('slug', (string) config('signals.integrations.browser.tracked_property.slug', 'ilmu360'))
        ->first();

    expect($trackedProperty)->not->toBeNull();

    SignalEvent::query()
        ->withoutOwnerScope()
        ->create([
            'tracked_property_id' => (string) $trackedProperty?->getKey(),
            'occurred_at' => now(),
            'event_name' => (string) config('signals.defaults.page_view_event_name', 'page_view'),
            'event_category' => 'page_view',
            'path' => $path,
            'url' => url($path),
            'currency' => 'MYR',
            'revenue_minor' => 0,
        ]);
}

function createSlugRedirectEvent(string $id, string $title, string $slug, Carbon $startsAt): Event
{
    return Event::factory()->create([
        'id' => $id,
        'title' => $title,
        'slug' => $slug,
        'starts_at' => $startsAt,
        'timezone' => 'Asia/Kuala_Lumpur',
        'event_category_ids' => [eventCategoryId('lain_lain')],
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'children_allowed' => true,
        'delivery_mode' => 'in_person',
        'visibility' => 'public',
        'status' => 'approved',
    ]);
}

it('deletes distinct existing redirects even when requested redirects are missing or malformed', function (): void {
    $institution = Institution::factory()->create();
    $ids = [];

    foreach (['old-one', 'old-two', 'untouched'] as $slug) {
        $ids[] = (string) SlugRedirect::query()->forceCreate([
            'redirectable_type' => $institution->getMorphClass(),
            'redirectable_id' => (string) $institution->getKey(),
            'source_slug' => $slug,
            'source_path' => '/institusi/'.$slug,
            'destination_slug' => $institution->slug,
            'destination_path' => route('institutions.show', $institution, false),
            'redirect_count' => 0,
        ])->getKey();
    }

    $deleted = app(SlugRedirectAdministration::class)->deleteMany([
        $ids[0],
        (string) Illuminate\Support\Str::uuid(),
        'invalid-uuid',
        $ids[1],
        $ids[0],
    ]);

    expect($deleted)->toBe(2)
        ->and(SlugRedirect::query()->whereKey([$ids[0], $ids[1]])->exists())->toBeFalse()
        ->and(SlugRedirect::query()->whereKey($ids[2])->exists())->toBeTrue();
});

it('records redirect usage through one atomic update without loading the model', function (): void {
    $reference = Reference::factory()->create();
    $redirect = SlugRedirect::query()->forceCreate([
        'redirectable_type' => $reference->getMorphClass(),
        'redirectable_id' => $reference->getKey(),
        'source_slug' => 'previous-reference',
        'source_path' => '/references/previous-reference',
        'destination_slug' => $reference->slug,
        'destination_path' => route('references.show', $reference, false),
        'redirect_count' => 7,
    ]);

    $connection = $redirect->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        app(App\Features\SlugRedirects\Api\SlugRedirectCommands::class)->markUsed((string) $redirect->getKey());
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    expect($queries)->toHaveCount(1)
        ->and(strtolower($queries[0]['query']))->toStartWith('update')
        ->and($redirect->fresh()->redirect_count)->toBe(8)
        ->and($redirect->fresh()->last_redirected_at)->not->toBeNull();
});

it('rejects malformed redirect subjects and overlong slugs at the administration boundary', function (): void {
    $reference = Reference::query()->create([
        'title' => 'Redirect validation subject',
        'type' => 'book',
        'status' => 'verified',
    ]);
    $administration = app(SlugRedirectAdministration::class);
    $count = SlugRedirect::query()->count();

    expect(fn () => $administration->create('reference', 'not-a-uuid', 'old-slug'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $administration->create('reference', (string) $reference->getKey(), str_repeat('a', 256)))
        ->toThrow(ValidationException::class)
        ->and(SlugRedirect::query()->count())->toBe($count)
        ->and(SlugRedirectForm::redirectableOptionLabel('reference', 'not-a-uuid'))->toBeNull()
        ->and(SlugRedirectForm::redirectableOptionLabel('reference', [(string) $reference->getKey()]))->toBeNull();
});

it('rejects malformed single redirect mutation identifiers before database queries', function (): void {
    $commands = app(SlugRedirectAdministration::class);

    expect(fn () => $commands->delete('invalid'))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class)
        ->and(fn () => $commands->update('invalid', 'institution', null, 'old-slug'))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);

    app(App\Features\SlugRedirects\Api\SlugRedirectCommands::class)->purge('institution', 'invalid');

    expect(app(App\Features\SlugRedirects\Actions\RecordSlugRedirectAction::class)->handle('institution', 'invalid', 'new-slug', 'old-slug'))->toBeFalse();
});

it('ignores malformed redirect usage identifiers without querying the database', function (): void {
    $connection = (new SlugRedirect)->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        app(App\Features\SlugRedirects\Api\SlugRedirectCommands::class)->markUsed('invalid');
        expect($connection->getQueryLog())->toBeEmpty();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});

it('rejects vetoed administrative slug redirect creation', function (): void {
    $reference = Reference::query()->create([
        'title' => 'Redirect persistence subject',
        'type' => 'book',
        'status' => 'verified',
    ]);
    $count = SlugRedirect::query()->count();
    Illuminate\Support\Facades\Event::listen('eloquent.creating: '.SlugRedirect::class, static fn (SlugRedirect $redirect): ?bool => $redirect->source_slug === 'vetoed-old-slug' ? false : null);

    expect(fn () => app(SlugRedirectAdministration::class)->create('reference', (string) $reference->getKey(), 'vetoed-old-slug'))
        ->toThrow(RuntimeException::class, 'Slug redirect creation was cancelled.')
        ->and(SlugRedirect::query()->count())->toBe($count);
});

it('indexes destination and enforces exact source uniqueness using PostgreSQL hash access', function (): void {
    $redirect = new SlugRedirect;
    $indexes = collect($redirect->getConnection()->getSchemaBuilder()->getIndexes($redirect->getTable()));

    $constraint = $redirect->getConnection()->selectOne("SELECT contype FROM pg_constraint WHERE conrelid = ?::regclass AND conname = ?", [$redirect->getTable(), 'slug_redirects_source_path_excl']);

    expect($indexes->contains(static fn (array $index): bool => $index['columns'] === ['destination_path'] && $index['type'] === 'hash'))->toBeTrue()
        ->and($indexes->contains(static fn (array $index): bool => $index['columns'] === ['source_path'] && $index['type'] === 'hash'))->toBeTrue()
        ->and($constraint->contype)->toBe('x');
});
