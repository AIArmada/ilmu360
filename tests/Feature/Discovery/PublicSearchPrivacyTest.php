<?php

declare(strict_types=1);

use AIArmada\Events\Data\FacilityAvailability;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\Events\Features\Venues\Models\VenueFacility;
use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Enums\TitleUsagePosition;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use AIArmada\Persons\Features\Titles\Models\TitleCategory;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Api\Enums\InstitutionVenueRole;
use App\Features\Institutions\Api\InstitutionVenueLinks;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Platform\Search\Typesense\DiscoveryDocumentProvider;
use App\Platform\Search\Typesense\DiscoverySurface;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<string, mixed>  $payload
 */
function publicSearchPrivacyRevision(DiscoverySurface $surface, array $payload): string
{
    $provider = app(DiscoveryDocumentProvider::class);

    return $provider->revisionOf($provider->normalize($payload, $surface));
}

it('excludes private involvements and rejected persons from the event searchable payload', function (): void {
    withGlobalOwnerContext(function (): void {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $publicSpeaker = Person::factory()->create([
            'name' => 'Public Speaker',
            'status' => 'verified',
        ]);
        $privateSpeaker = Person::factory()->create([
            'name' => 'Private Speaker',
            'status' => 'verified',
        ]);
        $rejectedSpeaker = Person::factory()->create([
            'name' => 'Rejected Speaker',
            'status' => 'rejected',
        ]);
        $privatePic = Person::factory()->create([
            'name' => 'Private Pic',
            'status' => 'verified',
        ]);

        $event->keyPeople()->create([
            'involveable_type' => 'person',
            'involveable_id' => $publicSpeaker->getKey(),
            'role_code' => EventKeyPersonRole::Speaker->value,
            'visibility' => 'public',
            'status' => 'active',
        ]);
        $event->keyPeople()->create([
            'involveable_type' => 'person',
            'involveable_id' => $privateSpeaker->getKey(),
            'role_code' => EventKeyPersonRole::Speaker->value,
            'visibility' => 'private',
            'status' => 'active',
        ]);
        $event->keyPeople()->create([
            'involveable_type' => 'person',
            'involveable_id' => $rejectedSpeaker->getKey(),
            'role_code' => EventKeyPersonRole::Speaker->value,
            'visibility' => 'public',
            'status' => 'active',
        ]);
        $event->keyPeople()->create([
            'involveable_type' => 'person',
            'involveable_id' => $privatePic->getKey(),
            'role_code' => EventKeyPersonRole::PersonInCharge->value,
            'visibility' => 'private',
            'status' => 'active',
        ]);
        $event->keyPeople()->create([
            'role_code' => EventKeyPersonRole::PersonInCharge->value,
            'display_name' => 'Public Free Text Pic',
            'visibility' => 'public',
            'status' => 'active',
        ]);

        $payload = $event->fresh()->toSearchableArray();

        expect($payload['person_names'])->toContain('Public Speaker')
            ->and($payload['person_names'])->not->toContain('Private Speaker')
            ->and($payload['person_names'])->not->toContain('Rejected Speaker')
            ->and($payload['person_ids'])->toContain((string) $publicSpeaker->getKey())
            ->and($payload['person_ids'])->not->toContain((string) $privateSpeaker->getKey())
            ->and($payload['person_ids'])->not->toContain((string) $rejectedSpeaker->getKey())
            ->and($payload['key_person_person_ids'])->not->toContain((string) $privatePic->getKey())
            ->and($payload['person_in_charge_ids'])->not->toContain((string) $privatePic->getKey())
            ->and($payload['person_in_charge_names'])->toContain('Public Free Text Pic')
            ->and($payload['person_in_charge_names'])->not->toContain('Private Pic');

        $revisionBefore = publicSearchPrivacyRevision(DiscoverySurface::Events, $payload);

        $publicSpeaker->update(['status' => 'rejected']);

        $revokedPayload = $event->fresh()->toSearchableArray();

        expect($revokedPayload['person_names'])->not->toContain('Public Speaker')
            ->and($revokedPayload['person_ids'])->not->toContain((string) $publicSpeaker->getKey())
            ->and(publicSearchPrivacyRevision(DiscoverySurface::Events, $revokedPayload))->not->toBe($revisionBefore);
    });
});

it('gates institution and venue eligibility in the event searchable payload', function (): void {
    withGlobalOwnerContext(function (): void {
        $institution = Institution::factory()->create([
            'name' => 'Visible Institution',
            'status' => 'verified',
        ]);
        $venue = Venue::factory()->create([
            'name' => 'Visible Venue',
            'status' => 'verified',
            'visibility' => 'public',
        ]);
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'institution_id' => $institution->getKey(),
            'default_venue_id' => $venue->getKey(),
        ]);

        $payload = $event->fresh()->toSearchableArray();

        expect($payload['institution_id'])->toBe((string) $institution->getKey())
            ->and($payload['institution_name'])->toBe('Visible Institution')
            ->and($payload['venue_id'])->toBe((string) $venue->getKey())
            ->and($payload['venue_name'])->toBe('Visible Venue');

        $revisionBefore = publicSearchPrivacyRevision(DiscoverySurface::Events, $payload);

        $institution->update(['status' => 'rejected']);

        $institutionRevokedPayload = $event->fresh()->toSearchableArray();

        expect($institutionRevokedPayload['institution_id'])->toBeNull()
            ->and($institutionRevokedPayload['institution_name'])->toBe('')
            ->and(publicSearchPrivacyRevision(DiscoverySurface::Events, $institutionRevokedPayload))->not->toBe($revisionBefore);

        $venue->update(['visibility' => 'private']);

        $venueRevokedPayload = $event->fresh()->toSearchableArray();

        expect($venueRevokedPayload['venue_id'])->toBeNull()
            ->and($venueRevokedPayload['venue_name'])->toBe('')
            ->and(publicSearchPrivacyRevision(DiscoverySurface::Events, $venueRevokedPayload))
            ->not->toBe(publicSearchPrivacyRevision(DiscoverySurface::Events, $institutionRevokedPayload));
    });
});

it('suppresses institution geography when the institution is not publicly visible', function (): void {
    withGlobalOwnerContext(function (): void {
        $country = ensureTestMalaysiaCountry();
        $institution = Institution::factory()->create([
            'name' => 'Rejected Institution',
            'status' => 'rejected',
        ]);

        syncPrimaryAddressForTest($institution, [
            'country_id' => (string) $country->getKey(),
            'country_code' => 'MY',
            'state' => 'Selangor',
            'city' => 'Shah Alam',
            'postcode' => '40100',
        ]);

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'institution_id' => $institution->getKey(),
            'default_venue_id' => null,
        ]);

        $payload = $event->fresh()->toSearchableArray();

        expect($payload['institution_id'])->toBeNull()
            ->and($payload['country_code'])->toBeNull()
            ->and($payload['state'])->toBeNull()
            ->and($payload['city'])->toBeNull()
            ->and($payload['postcode'])->toBeNull();
    });
});

it('removes revoked references from the event searchable payload', function (): void {
    withGlobalOwnerContext(function (): void {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]);
        $reference = Reference::factory()->create([
            'status' => 'verified',
            'published_at' => now(),
        ]);

        $event->references()->attach($reference->getKey());

        $payload = $event->fresh()->toSearchableArray();

        expect($payload['reference_ids'])->toContain((string) $reference->getKey());

        $revisionBefore = publicSearchPrivacyRevision(DiscoverySurface::Events, $payload);

        $reference->update(['status' => 'rejected']);

        $revokedPayload = $event->fresh()->toSearchableArray();

        expect($revokedPayload['reference_ids'])->not->toContain((string) $reference->getKey())
            ->and(publicSearchPrivacyRevision(DiscoverySurface::Events, $revokedPayload))->not->toBe($revisionBefore);
    });
});

it('gates venue facilities and linked institutions in the venue searchable payload', function (): void {
    withGlobalOwnerContext(function (): void {
        $venue = Venue::factory()->create([
            'name' => 'Facility Venue',
            'status' => 'verified',
            'visibility' => 'public',
        ]);
        $publicType = FacilityType::create([
            'code' => 'privacy_parking',
            'name' => 'Privacy Parking',
            'is_active' => true,
        ]);
        $privateType = FacilityType::create([
            'code' => 'privacy_private',
            'name' => 'Privacy Private Facility',
            'is_active' => true,
        ]);
        $inactiveType = FacilityType::create([
            'code' => 'privacy_inactive',
            'name' => 'Privacy Inactive Facility',
            'is_active' => false,
        ]);

        VenueFacility::create([
            'venue_id' => $venue->getKey(),
            'facility_type_id' => $publicType->getKey(),
            'availability' => FacilityAvailability::Available,
            'visibility' => 'public',
        ]);
        VenueFacility::create([
            'venue_id' => $venue->getKey(),
            'facility_type_id' => $privateType->getKey(),
            'availability' => FacilityAvailability::Available,
            'visibility' => 'private',
        ]);
        VenueFacility::create([
            'venue_id' => $venue->getKey(),
            'facility_type_id' => $inactiveType->getKey(),
            'availability' => FacilityAvailability::Available,
            'visibility' => 'public',
        ]);

        $institution = Institution::factory()->create([
            'name' => 'Linked Institution',
            'status' => 'verified',
        ]);
        app(InstitutionVenueLinks::class)->add(
            (string) $institution->getKey(),
            (string) $venue->getKey(),
            InstitutionVenueRole::Operated,
            true,
        );

        $payload = $venue->fresh()->toSearchableArray();

        expect($payload['facility_names'])->toContain('Privacy Parking')
            ->and($payload['facility_names'])->not->toContain('Privacy Private Facility')
            ->and($payload['facility_names'])->not->toContain('Privacy Inactive Facility')
            ->and($payload['institution_names'])->toContain('Linked Institution');

        $revisionBefore = publicSearchPrivacyRevision(DiscoverySurface::Venues, $payload);

        $institution->update(['status' => 'rejected']);

        $revokedPayload = $venue->fresh()->toSearchableArray();

        expect($revokedPayload['institution_names'])->not->toContain('Linked Institution')
            ->and(publicSearchPrivacyRevision(DiscoverySurface::Venues, $revokedPayload))->not->toBe($revisionBefore);
    });
});

it('excludes rejected authors and unpublished parents from the reference searchable payload', function (): void {
    withGlobalOwnerContext(function (): void {
        $author = Person::factory()->create([
            'name' => 'Visible Author',
            'status' => 'verified',
        ]);
        $work = Reference::factory()->withAuthors([(string) $author->getKey()])->create([
            'title' => 'Privacy Work',
            'status' => 'verified',
            'published_at' => now(),
        ]);
        $part = Reference::factory()->part()->create([
            'title' => 'Privacy Work Part',
            'parent_id' => $work->getKey(),
            'status' => 'verified',
            'published_at' => now(),
        ]);

        $partPayload = $part->fresh()->toSearchableArray();

        expect($partPayload['authors'])->toContain('Visible Author')
            ->and($partPayload['parent_id'])->toBe((string) $work->getKey());

        $revisionBefore = publicSearchPrivacyRevision(DiscoverySurface::References, $partPayload);

        $author->update(['status' => 'rejected']);

        $authorRevokedPayload = $part->fresh()->toSearchableArray();

        expect($authorRevokedPayload['authors'])->not->toContain('Visible Author')
            ->and($authorRevokedPayload['search_text'])->not->toContain('Visible Author')
            ->and(publicSearchPrivacyRevision(DiscoverySurface::References, $authorRevokedPayload))->not->toBe($revisionBefore);

        $work->update(['status' => 'rejected', 'published_at' => null]);

        $parentRevokedPayload = $part->fresh()->toSearchableArray();

        expect($parentRevokedPayload['parent_id'])->toBeNull()
            ->and($parentRevokedPayload['authors'])->toBe([]);
    });
});

it('drops revoked title assignments from the person searchable payload', function (): void {
    withGlobalOwnerContext(function (): void {
        $person = Person::factory()->create([
            'name' => 'Titled Person',
            'status' => 'verified',
        ]);
        $category = TitleCategory::query()->firstOrCreate(
            ['code' => 'privacy_title'],
            ['name' => 'Privacy Title'],
        );
        $title = Title::query()->create([
            'category_id' => $category->getKey(),
            'name' => 'Datuk Privasi',
            'short_form' => 'DatukPriv',
            'usage_position' => TitleUsagePosition::BeforeName,
            'sort_order' => 1,
        ]);
        $assignment = TitleAssignment::query()->create([
            'titleable_type' => $person->getMorphClass(),
            'titleable_id' => $person->getKey(),
            'title_id' => $title->getKey(),
            'status' => AssignmentStatus::Active,
        ]);

        $payload = $person->fresh()->toSearchableArray();

        expect($payload['formatted_name'])->toContain('DatukPriv');

        $revisionBefore = publicSearchPrivacyRevision(DiscoverySurface::Persons, $payload);

        $assignment->update(['status' => AssignmentStatus::Revoked]);

        $revokedPayload = $person->fresh()->toSearchableArray();

        expect($revokedPayload['formatted_name'])->not->toContain('DatukPriv')
            ->and($revokedPayload['search_text'])->not->toContain('DatukPriv')
            ->and(publicSearchPrivacyRevision(DiscoverySurface::Persons, $revokedPayload))->not->toBe($revisionBefore);
    });
});

it('never indexes an event whose schedules are all private', function (): void {
    withGlobalOwnerContext(function (): void {
        $privateStartsAt = now()->addDays(2)->startOfSecond();
        $privateEndsAt = $privateStartsAt->copy()->addHours(3);

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => $privateStartsAt,
            'ends_at' => $privateEndsAt,
            'timing_mode' => 'absolute',
        ]);

        $event->occurrences()->update([
            'status' => 'postponed',
            'visibility' => 'private',
        ]);

        $fresh = $event->fresh();

        expect($fresh->shouldBeSearchable())->toBeFalse()
            ->and(app(DiscoveryDocumentProvider::class)->documentFor($fresh))->toBeNull()
            ->and(Event::makeAllSearchableQuery()->whereKey($event->getKey())->exists())->toBeFalse();

        $payload = $fresh->toSearchableArray();

        expect($payload['starts_at'])->toBe(0)
            ->and($payload['ends_at'])->toBeNull()
            ->and($payload['occurrence_status'])->toBeNull()
            ->and($payload['has_end_time'])->toBeFalse()
            ->and(json_encode($payload, JSON_THROW_ON_ERROR))->not->toContain((string) $privateStartsAt->timestamp)
            ->and(json_encode($payload, JSON_THROW_ON_ERROR))->not->toContain((string) $privateEndsAt->timestamp);
    });
});

it('projects only the public schedule when an event mixes public and private occurrences', function (): void {
    withGlobalOwnerContext(function (): void {
        $privateStartsAt = now()->addDays(1)->startOfSecond();
        $privateEndsAt = $privateStartsAt->copy()->addHours(2);
        $publicStartsAt = now()->addDays(4)->startOfSecond();

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => $privateStartsAt,
            'ends_at' => $privateEndsAt,
            'timing_mode' => 'absolute',
        ]);

        $event->occurrences()->update([
            'status' => 'postponed',
            'visibility' => 'private',
        ]);

        $event->occurrences()->create([
            'title' => 'Privacy Public Occurrence',
            'slug' => 'privacy-public-occurrence',
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => 'scheduled',
            'visibility' => 'public',
            'starts_at' => $publicStartsAt,
            'ends_at' => null,
        ]);

        $fresh = $event->fresh();
        $payload = $fresh->toSearchableArray();

        expect($fresh->shouldBeSearchable())->toBeTrue()
            ->and($payload['starts_at'])->toBe($publicStartsAt->timestamp)
            ->and($payload['ends_at'])->toBe($publicStartsAt->timestamp)
            ->and($payload['occurrence_status'])->toBe('scheduled')
            ->and($payload['has_end_time'])->toBeFalse()
            ->and(json_encode($payload, JSON_THROW_ON_ERROR))->not->toContain((string) $privateStartsAt->timestamp)
            ->and(json_encode($payload, JSON_THROW_ON_ERROR))->not->toContain((string) $privateEndsAt->timestamp);
    });
});

it('removes the event from discovery and changes revision when its public schedule is revoked', function (): void {
    withGlobalOwnerContext(function (): void {
        $publicStartsAt = now()->addDays(2)->startOfSecond();
        $publicEndsAt = $publicStartsAt->copy()->addHours(3);

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
            'starts_at' => $publicStartsAt,
            'ends_at' => $publicEndsAt,
            'timing_mode' => 'absolute',
        ]);

        $payload = $event->fresh()->toSearchableArray();

        expect($event->fresh()->shouldBeSearchable())->toBeTrue()
            ->and($payload['starts_at'])->toBe($publicStartsAt->timestamp)
            ->and($payload['ends_at'])->toBe($publicEndsAt->timestamp)
            ->and($payload['occurrence_status'])->toBe('scheduled')
            ->and($payload['has_end_time'])->toBeTrue()
            ->and(app(DiscoveryDocumentProvider::class)->documentFor($event->fresh()))->not->toBeNull()
            ->and(Event::makeAllSearchableQuery()->whereKey($event->getKey())->exists())->toBeTrue();

        $revisionBefore = publicSearchPrivacyRevision(DiscoverySurface::Events, $payload);

        $event->occurrences()->update(['visibility' => 'private']);

        $revokedPayload = $event->fresh()->toSearchableArray();

        expect($event->fresh()->shouldBeSearchable())->toBeFalse()
            ->and($revokedPayload['starts_at'])->toBe(0)
            ->and($revokedPayload['ends_at'])->toBeNull()
            ->and($revokedPayload['occurrence_status'])->toBeNull()
            ->and($revokedPayload['has_end_time'])->toBeFalse()
            ->and(app(DiscoveryDocumentProvider::class)->documentFor($event->fresh()))->toBeNull()
            ->and(Event::makeAllSearchableQuery()->whereKey($event->getKey())->exists())->toBeFalse()
            ->and(publicSearchPrivacyRevision(DiscoverySurface::Events, $revokedPayload))->not->toBe($revisionBefore);
    });
});

it('projects only public grouped occurrences into the event searchable payload', function (): void {
    withGlobalOwnerContext(function (): void {
        $publicStartsAt = now()->addDays(1)->startOfSecond();
        $publicEndsAt = $publicStartsAt->copy()->addHours(2);
        $privateEndsAt = now()->addDays(5)->startOfSecond()->addHours(9);

        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => null,
            'timing_mode' => 'absolute',
            'metadata' => ['public_submission_group' => ['key' => 'privacy-grouped-mixed']],
        ]);

        $publicOccurrence = $event->occurrences()->create([
            'title' => 'Privacy Grouped Public',
            'slug' => 'privacy-grouped-public',
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => 'scheduled',
            'visibility' => 'public',
            'starts_at' => $publicStartsAt,
            'ends_at' => $publicEndsAt,
        ]);
        $event->occurrences()->create([
            'title' => 'Privacy Grouped Private',
            'slug' => 'privacy-grouped-private',
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => 'postponed',
            'visibility' => 'private',
            'starts_at' => now()->addDays(5)->startOfSecond(),
            'ends_at' => $privateEndsAt,
        ]);

        $payload = $event->fresh()->toSearchableArray();

        expect($event->fresh()->shouldBeSearchable())->toBeTrue()
            ->and($payload['starts_at'])->toBe($publicStartsAt->timestamp)
            ->and($payload['ends_at'])->toBe($publicEndsAt->timestamp)
            ->and($payload['occurrence_status'])->toBe('scheduled')
            ->and($payload['has_end_time'])->toBeTrue()
            ->and(json_encode($payload, JSON_THROW_ON_ERROR))->not->toContain((string) $privateEndsAt->timestamp);

        $revisionBefore = publicSearchPrivacyRevision(DiscoverySurface::Events, $payload);

        $event->occurrences()->whereKey($publicOccurrence->getKey())->update(['visibility' => 'private']);

        $revokedPayload = $event->fresh()->toSearchableArray();

        expect($event->fresh()->shouldBeSearchable())->toBeFalse()
            ->and($revokedPayload['starts_at'])->toBe(0)
            ->and($revokedPayload['ends_at'])->toBeNull()
            ->and($revokedPayload['occurrence_status'])->toBeNull()
            ->and($revokedPayload['has_end_time'])->toBeFalse()
            ->and(publicSearchPrivacyRevision(DiscoverySurface::Events, $revokedPayload))->not->toBe($revisionBefore);
    });
});

it('does not query occurrences per event during batch searchable preparation', function (): void {
    withGlobalOwnerContext(function (): void {
        $eventIds = [];

        foreach ([1, 2, 3] as $index) {
            $startsAt = now()->addDays($index + 1)->startOfSecond();

            $eventIds[] = (string) Event::factory()->create([
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->copy()->addHours(2),
                'timing_mode' => 'absolute',
            ])->getKey();
        }

        $models = Event::query()->whereKey($eventIds)->get();
        $models->first()->makeSearchableUsing($models);

        DB::enableQueryLog();

        foreach ($models as $model) {
            $model->shouldBeSearchable();
            $model->toSearchableArray();
        }

        $occurrenceQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'event_occurrences'))
            ->count();

        DB::disableQueryLog();

        expect($occurrenceQueries)->toBe(0);
    });
});
