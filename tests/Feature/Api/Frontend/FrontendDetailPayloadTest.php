<?php

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use AIArmada\Contacting\Enums\SocialPlatform;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Persons\Enums\AffiliationType;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\EntryPoints\Http\VenueDirectoryController;
use App\Features\Places\Models\Venue;
use App\Features\References\EntryPoints\Http\ReferenceDirectoryController;
use App\Features\References\Models\Reference;
use App\Models\User;
use Database\Factories\EventKeyPersonFactory;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__, 3).'/Support/FrontendApiParityFixtures.php';

beforeEach(function () {
    fakePrayerTimesApi();
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        $this->seed(EventRoleSeeder::class);
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });
});

it('mirrors public detail media and public contact payloads', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $person->contactMethods()->create([
        'type' => ContactMethodType::Email->value,
        'purpose' => ContactPurpose::General->value,
        'value' => 'public-person@example.test',
        'is_public' => true,
    ]);
    $person->contactMethods()->create([
        'type' => ContactMethodType::Phone->value,
        'purpose' => ContactPurpose::General->value,
        'value' => '+6011222333',
        'is_public' => false,
    ]);
    $person->socialProfiles()->create([
        'platform' => SocialPlatform::Website->value,
        'purpose' => ContactPurpose::General->value,
        'url' => 'https://person.example.test',
    ]);
    $person->addMedia(fakeGeneratedImageUpload('person-avatar.jpg'))->toMediaCollection('avatar');
    $person->addMedia(fakeGeneratedImageUpload('person-square.jpg'))->toMediaCollection('square');

    $venue = Venue::factory()->create([
        'status' => 'verified',
    ]);
    $venue->contactMethods()->create([
        'type' => ContactMethodType::Phone->value,
        'purpose' => ContactPurpose::General->value,
        'value' => '+60312345678',
        'is_public' => true,
    ]);
    $venue->addMedia(fakeGeneratedImageUpload('venue-cover.jpg'))->toMediaCollection('cover');

    $reference = Reference::factory()->create([
        'status' => 'verified',
    ]);
    $reference->socialProfiles()->create([
        'platform' => SocialPlatform::Website->value,
        'purpose' => ContactPurpose::General->value,
        'url' => 'https://reference.example.test',
    ]);
    $reference->addMedia(fakeGeneratedImageUpload('reference-front-cover.jpg'))->toMediaCollection('front_cover');

    $personResponse = $this->getJson(route('api.client.persons.show', ['personKey' => $person->slug]))
        ->assertOk();
    $venueResponse = $this->getJson(route('api.client.venues.show', ['venueKey' => $venue->slug]))
        ->assertOk();
    $referenceResponse = $this->getJson(route('api.client.references.show', ['referenceKey' => $reference->slug]))
        ->assertOk();

    $personContactValues = collect($personResponse->json('data.person.contacts'))->pluck('value')->all();

    expect($personResponse->json('data.person.media.avatar_url'))->not->toBeEmpty()
        ->and($personResponse->json('data.person.media.main_url'))->toBe($person->public_main_url)
        ->and($personContactValues)->toContain('public-person@example.test')
        ->and($personContactValues)->not->toContain('+6011222333')
        ->and($personResponse->json('data.person.social_media.0.resolved_url'))->toBe('https://person.example.test')
        ->and($venueResponse->json('data.venue.media.cover_url'))->not->toBeEmpty()
        ->and($referenceResponse->json('data.reference.media.front_cover_url'))->not->toBeEmpty()
        ->and($referenceResponse->json('data.reference.social_media.0.resolved_url'))->toBe('https://reference.example.test');

    $personResponse->assertJsonMissingPath('data.person.media.cover_url');
});

it('serializes venue and reference detail payloads with core metadata for mobile clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();

    $venue = Venue::factory()->create([
        'name' => 'Dewan DTO API',
        'description' => 'Venue detail serializer coverage',
        'status' => 'verified',
    ]);
    $venue->contactMethods()->create([
        'type' => ContactMethodType::Phone->value,
        'purpose' => ContactPurpose::General->value,
        'value' => '+60399887766',
        'is_public' => true,
    ]);
    $venue->socialProfiles()->create([
        'platform' => SocialPlatform::Website->value,
        'purpose' => ContactPurpose::General->value,
        'url' => 'https://venue.example.test',
    ]);
    $venue->addMedia(fakeGeneratedImageUpload('venue-dto-cover.jpg', 1600, 900))->toMediaCollection('cover');

    $dtoAuthor = Person::factory()->create([
        'name' => 'Penulis API',
        'status' => 'verified',
    ]);

    $reference = Reference::factory()->withAuthors([(string) $dtoAuthor->getKey()])->create([
        'title' => 'Rujukan DTO API',
        'type' => 'book',
        'publisher' => 'Penerbit API',
        'year' => 2024,
        'description' => 'Reference detail serializer coverage',
        'status' => 'verified',
    ]);
    $reference->socialProfiles()->create([
        'platform' => SocialPlatform::Website->value,
        'purpose' => ContactPurpose::General->value,
        'url' => 'https://reference-dto.example.test',
    ]);
    $reference->addMedia(fakeGeneratedImageUpload('reference-front.jpg', 1200, 1600))->toMediaCollection('front_cover');
    $reference->addMedia(fakeGeneratedImageUpload('reference-back.jpg', 1200, 1600))->toMediaCollection('back_cover');

    $user->follow($reference);

    $detailVenue = $venue->fresh(['media', 'contactMethods', 'socialProfiles']);
    $detailReference = $reference->fresh(['media', 'socialProfiles']);

    expect($detailVenue)->not->toBeNull()
        ->and($detailReference)->not->toBeNull();

    $venueItem = Closure::bind(
        fn (): array => $this->venueDetailData($detailVenue),
        app(VenueDirectoryController::class),
        VenueDirectoryController::class,
    )();

    $referenceItem = Closure::bind(
        fn (): array => $this->referenceDetailData($detailReference, $user),
        app(ReferenceDirectoryController::class),
        ReferenceDirectoryController::class,
    )();

    expect(data_get($venueItem, 'name'))->toBe('Dewan DTO API')
        ->and(data_get($venueItem, 'status'))->toBe('verified')
        ->and(data_get($venueItem, 'status'))->toBeIn(['verified', 'pending'])
        ->and(data_get($venueItem, 'media.cover_url'))->toBeString()->not->toBe('')
        ->and(data_get($venueItem, 'contacts.0.value'))->toBe('+60399887766')
        ->and(data_get($venueItem, 'social_media.0.resolved_url'))->toBe('https://venue.example.test')
        ->and(data_get($referenceItem, 'title'))->toBe('Rujukan DTO API')
        ->and(data_get($referenceItem, 'authors.0.name'))->toBe('Penulis API')
        ->and(data_get($referenceItem, 'author_ids'))->toBe([(string) $dtoAuthor->getKey()])
        ->and(data_get($referenceItem, 'publication_year'))->toBe('2024')
        ->and(data_get($referenceItem, 'is_following'))->toBeTrue()
        ->and(data_get($referenceItem, 'media.front_cover_url'))->toBeString()->not->toBe('')
        ->and(data_get($referenceItem, 'media.back_cover_url'))->toBeString()->not->toBe('')
        ->and(data_get($referenceItem, 'social_media.0.resolved_url'))->toBe('https://reference-dto.example.test');
});

it('serializes series detail payloads with follow and media metadata for mobile clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();

    $series = Series::factory()->create([
        'title' => 'Siri DTO API',
        'description' => 'Series detail serializer coverage',
        'visibility' => 'public',
        'status' => 'active',
    ]);

    $series->addMedia(fakeGeneratedImageUpload('series-cover.jpg', 1600, 900))->toMediaCollection('cover');

    $user->follow($series);

    Sanctum::actingAs($user);

    $response = $this->getJson(route('api.client.series.show', ['series' => $series->slug]))
        ->assertOk();

    expect($response->json('data.series.title'))->toBe('Siri DTO API')
        ->and($response->json('data.series.visibility'))->toBe('public')
        ->and($response->json('data.series.is_following'))->toBeTrue()
        ->and($response->json('data.series.media.cover_url'))->toBeString()->not->toBe('')
        ->and($response->json('data.upcoming_total'))->toBe(0)
        ->and($response->json('data.past_total'))->toBe(0);
});

it('mirrors the public person page payload for app clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $countryId = ensureFrontendApiMalaysiaCountryExists();
    $bioText = str_repeat('Biodata person aplikasi ini panjang dan terperinci. ', 20);

    $person = Person::factory()->create([
        'status' => 'verified',
        'gender' => 'male',
        'bio' => [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'content' => [[
                    'type' => 'text',
                    'text' => $bioText,
                ]],
            ]],
        ],
    ]);
    $person->addMedia(fakeGeneratedImageUpload('person-avatar.jpg'))->toMediaCollection('avatar');
    $person->addMedia(fakeGeneratedImageUpload('person-square.jpg'))->toMediaCollection('square');
    $person->addMedia(fakeGeneratedImageUpload('person-gallery-1.jpg'))->toMediaCollection('gallery');
    $person->addMedia(fakeGeneratedImageUpload('person-gallery-2.jpg'))->toMediaCollection('gallery');

    $country = AddressCountry::query()->findOrFail($countryId);
    $personGeo = createTestPackageGeography('Pahang', 'Temerloh', 'Temerloh', country: $country);

    syncPrimaryAddressForTest($person, $personGeo['address']);

    $institution = Institution::factory()->create([
        'name' => 'Madrasah API',
        'status' => 'verified',
    ]);
    $institution->addMedia(fakeGeneratedImageUpload('institution-cover.jpg'))->toMediaCollection('cover');
    Affiliation::withoutEvents(function () use ($person, $institution) {
        Affiliation::create([
            'affiliatable_type' => $person->getMorphClass(),
            'affiliatable_id' => $person->getKey(),
            'institution_id' => $institution->getKey(),
            'affiliation_type' => AffiliationType::Employee->value,
            'position' => 'Mudarris',
            'is_primary' => true,
        ]);
    });

    $venue = Venue::factory()->create([
        'name' => 'Dewan Seri API',
        'status' => 'verified',
    ]);
    $venueSubdistrict = createTestAddressArea('Mentakab', 3, parent: $personGeo['district'], country: $country);
    syncPrimaryAddressForTest($venue, [
        ...$personGeo['address'],
        'area_assignments' => [
            ...$personGeo['address']['area_assignments'],
            'administrative_subdivision' => (string) $venueSubdistrict->getKey(),
        ],
        'city' => 'Mentakab',
    ]);

    $bookReference = Reference::factory()->create([
        'title' => 'Kitab API',
        'type' => 'book',
        'status' => 'verified',
    ]);

    $upcomingEvent = Event::factory()->prayerRelative()->create([
        'title' => 'Majlis API Akan Datang',
        'status' => 'pending',
        'visibility' => 'public',
        'delivery_mode' => 'hybrid',
        'institution_id' => $institution->id,
        'default_venue_id' => $venue->id,
        'starts_at' => now()->addDays(3)->setTime(19, 30),
        'ends_at' => now()->addDays(3)->setTime(21, 0),
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
    ]);
    $upcomingEvent->eventReferences()->create([
        'referenceable_type' => 'reference',
        'referenceable_id' => $bookReference->id,
        'reference_type' => 'book',
        'visibility' => 'public',
        'sort_order' => 1,
    ]);
    EventKeyPersonFactory::new()->create([
        'event_id' => $upcomingEvent->id,
        'involveable_id' => $person->id,
        'role_code' => EventKeyPersonRole::Speaker->value,
    ]);

    $pastEvent = Event::factory()->create([
        'title' => 'Majlis API Lepas',
        'status' => 'approved',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'institution_id' => $institution->id,
        'default_venue_id' => $venue->id,
        'starts_at' => now()->subDays(2)->setTime(20, 0),
        'ends_at' => now()->subDays(2)->setTime(22, 0),
        'event_category_ids' => [eventCategoryId('forum_diskusi')],
    ]);
    EventKeyPersonFactory::new()->create([
        'event_id' => $pastEvent->id,
        'involveable_id' => $person->id,
        'role_code' => EventKeyPersonRole::Speaker->value,
    ]);

    $otherRoleEvent = Event::factory()->create([
        'title' => 'Forum API Moderator',
        'status' => 'approved',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'institution_id' => $institution->id,
        'default_venue_id' => $venue->id,
        'starts_at' => now()->addWeek()->setTime(20, 0),
        'ends_at' => now()->addWeek()->setTime(22, 0),
        'event_category_ids' => [eventCategoryId('forum_diskusi')],
    ]);

    EventKeyPerson::factory()->create([
        'event_id' => $otherRoleEvent->id,
        'involveable_type' => 'person',
        'involveable_id' => $person->id,
        'role_code' => EventKeyPersonRole::Moderator->value,
        'visibility' => 'public',
        'sort_order' => 1,
    ]);

    $response = $this->withUnencryptedCookie('user_timezone', 'Asia/Kuala_Lumpur')
        ->getJson(route('api.client.persons.show', ['personKey' => $person->slug]))
        ->assertOk();

    $personInstitution = $response->json('data.person.institutions.0');

    expect($response->json('data.person.gender'))->toBe('male')
        ->and($response->json('data.person.address.country_id'))->toBe($countryId)
        ->and($response->json('data.person.country.iso2'))->toBe('MY')
        ->and($response->json('data.person.country.key'))->toBe('malaysia')
        ->and($response->json('data.person.location'))->toBe('Temerloh, Pahang')
        ->and(data_get($response->json('data.person.bio'), 'content.0.content.0.text'))->toBe($bioText)
        ->and($response->json('data.person.media.avatar_url'))->not->toBeEmpty()
        ->and($response->json('data.person.media.share_image_url'))->not->toBeEmpty()
        ->and($response->json('data.person.gallery'))->toHaveCount(2)
        ->and($response->json('data.person.institutions.0.name'))->toBe('Madrasah API')
        ->and($response->json('data.person.institutions.0.position'))->toBe('Mudarris')
        ->and($response->json('data.person.institutions.0.is_primary'))->toBeTrue()
        ->and($response->json('data.person.institutions.0.public_image_url'))->not->toBeEmpty()
        ->and(is_array($personInstitution) ? $personInstitution : [])->not->toHaveKey('chip_image_url')
        ->and($response->json('data.upcoming_events.0.reference_study_subtitle'))->toBe('Kitab API')
        ->and($response->json('data.upcoming_events.0.event_categories.0.name'))->toBe('Kuliah / Ceramah')
        ->and($response->json('data.upcoming_events.0.event_format'))->toBe('hybrid')
        ->and($response->json('data.upcoming_events.0.event_format_label'))->toBe(\App\Features\Events\Api\EventFormatPresenter::label(EventFormat::Hybrid))
        ->and($response->json('data.upcoming_events.0.timing_display'))->not->toBeEmpty()
        ->and($response->json('data.upcoming_events.0.location'))->toBe('Dewan Seri API, Mentakab, Temerloh, Pahang')
        ->and($response->json('data.upcoming_events.0.is_remote'))->toBeTrue()
        ->and($response->json('data.upcoming_events.0.is_pending'))->toBeTrue()
        ->and($response->json('data.upcoming_events.0.is_cancelled'))->toBeFalse()
        ->and($response->json('data.upcoming_events.0.institution.public_image_url'))->toBe($institution->public_image_url)
        ->and(count($response->json('data.upcoming_events')))->toBe(2)
        ->and($response->json('data.upcoming_total'))->toBe(2)
        ->and(count($response->json('data.past_events')))->toBe(1)
        ->and($response->json('data.past_total'))->toBe(1)
        ->and(count($response->json('data.other_role_upcoming_participations')))->toBe(1)
        ->and($response->json('data.other_role_upcoming_total'))->toBe(1)
        ->and($response->json('data.other_role_past_participations'))->toBeEmpty()
        ->and($response->json('data.other_role_past_total'))->toBe(0)
        ->and($response->json('data.other_role_upcoming_participations.0.role'))->toBe('moderator')
        ->and($response->json('data.other_role_upcoming_participations.0.role_label'))->toBe(EventKeyPersonRole::Moderator->getLabel())
        ->and($response->json('data.other_role_upcoming_participations.0.event.title'))->toBe('Forum API Moderator');

    $response->assertJsonMissingPath('data.person.bio_html')
        ->assertJsonMissingPath('data.person.bio_text')
        ->assertJsonMissingPath('data.person.bio_excerpt')
        ->assertJsonMissingPath('data.person.should_collapse_bio');
});

it('allows following and unfollowing a person through the frontend api', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    Sanctum::actingAs($user);

    $this->postJson(route('api.client.follows.store', ['type' => 'person', 'subject' => $person->slug]))
        ->assertCreated()
        ->assertJsonPath('data.is_following', true);

    expect($user->fresh()->isFollowing($person))->toBeTrue();

    $this->deleteJson(route('api.client.follows.destroy', ['type' => 'person', 'subject' => $person->slug]))
        ->assertOk()
        ->assertJsonPath('data.is_following', false);

    expect($user->fresh()->isFollowing($person))->toBeFalse();
});
