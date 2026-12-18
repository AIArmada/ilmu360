<?php

use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Models\Event;
use App\Features\Events\States\EventStatus\Approved;
use App\Features\Events\States\EventStatus\Cancelled;
use App\Features\Events\States\EventStatus\Draft;
use App\Features\Events\States\EventStatus\Pending;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Models\User;
use App\Platform\Language\Models\Language;
use Database\Seeders\ModerationReviewSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

it('active scope filters public visible statuses (approved, pending, cancelled)', function () {
    withGlobalOwnerContext(function (): void {
        $approvedEvent = Event::factory()->create([
            'status' => Approved::class,
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $pendingEvent = Event::factory()->create([
            'status' => Pending::class,
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $cancelledEvent = Event::factory()->create([
            'status' => Cancelled::class,
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $draftEvent = Event::factory()->create([
            'status' => Draft::class,
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $privateEvent = Event::factory()->create([
            'status' => Approved::class,
            'visibility' => 'private',
            'published_at' => now(),
        ]);

        $deactivatedEvent = Event::factory()->create([
            'status' => Approved::class,
            'visibility' => 'public',
            'published_at' => null,
        ]);

        Event::query()->whereKey($deactivatedEvent->id)->update(['published_at' => null]);

        $results = Event::active()->get();

        expect($results->pluck('id')->toArray())->toContain($approvedEvent->id)
            ->and($results->pluck('id')->toArray())->toContain($pendingEvent->id)
            ->and($results->pluck('id')->toArray())->toContain($cancelledEvent->id)
            ->and($results->pluck('id')->toArray())->not->toContain($draftEvent->id)
            ->and($results->pluck('id')->toArray())->not->toContain($privateEvent->id)
            ->and($results->pluck('id')->toArray())->not->toContain($deactivatedEvent->id);
    });
});

it('searchable payload includes status and product-native address geography fields', function () {
    withGlobalOwnerContext(function (): void {
        $geo = createTestPackageGeography('Selangor', 'Petaling', 'Shah Alam');

        $venue = Venue::factory()->create();
        syncPrimaryAddressForTest($venue, [
            ...$geo['address'],
            'country_code' => 'MY',
            'state' => 'Selangor',
            'city' => 'Shah Alam',
        ]);

        $event = Event::factory()->for($venue)->create([
            'status' => Approved::class,
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $payload = $event->fresh()->toSearchableArray();

        expect($payload)
            ->toHaveKey('status')
            ->and($payload)->toHaveKey('country_code', 'MY')
            ->and($payload)->toHaveKey('state', 'Selangor')
            ->and($payload)->toHaveKey('city', 'Shah Alam')
            ->and($payload['state_id'])->toBe((string) $geo['state']->getKey())
            ->and($payload['administrative_district'])->toBe((string) $geo['district']->getKey())
            ->and($payload['administrative_subdivision'])->toBe((string) $geo['subdistrict']->getKey());
    });
});

it('indexes the persisted age groups and native occurrence state', function (): void {
    withGlobalOwnerContext(function (): void {
        $event = Event::factory()->create([
            'status' => Approved::class,
            'visibility' => 'public',
            'published_at' => now(),
            'age_group' => [EventAgeGroup::Adults->value, EventAgeGroup::Youth->value],
        ])->fresh();

        $payload = $event->toSearchableArray();

        expect($event->age_group)->toBe([EventAgeGroup::Adults->value, EventAgeGroup::Youth->value])
            ->and($event->primaryOccurrence)->not->toBeNull()
            ->and($payload['age_group'])->toBe([EventAgeGroup::Adults->value, EventAgeGroup::Youth->value])
            ->and($payload['occurrence_status'])->toBe((string) $event->primaryOccurrence->status)
            ->not->toBe('');
    });
});

it('seeds moderation reviews from the native event state rather than a string comparison', function (): void {
    withGlobalOwnerContext(function (): void {
        User::factory()->create();

        $approved = Event::factory()->create(['status' => 'approved']);
        $rejected = Event::factory()->create(['status' => 'rejected']);
        $pending = Event::factory()->create(['status' => 'pending']);

        $this->seed(ModerationReviewSeeder::class);

        $reviews = DB::table('moderation_actions')
            ->whereIn('actionable_id', [$approved->getKey(), $rejected->getKey(), $pending->getKey()])
            ->pluck('type', 'actionable_id');

        expect($reviews->get($approved->getKey()))->toBe('approve')
            ->and($reviews->get($rejected->getKey()))->toBe('reject')
            ->and($reviews->get($pending->getKey()))->toBe('changes_requested');
    });
});

it('searchable payload includes the institution location ID for filtering', function () {
    withGlobalOwnerContext(function (): void {
        $institution = Institution::factory()->create();
        $event = Event::factory()->create(['institution_id' => $institution->getKey()]);

        expect($event->fresh()->toSearchableArray())
            ->toHaveKey('institution_id', (string) $institution->getKey());
    });

    it('uses the package venue column and does not add a duplicate venue_id column to events', function () {
        expect(Schema::hasColumn('events', 'institution_id'))->toBeTrue()
            ->and(Schema::hasColumn('events', 'default_venue_id'))->toBeTrue()
            ->and(Schema::hasColumn('events', 'venue_id'))->toBeFalse();
    });

    it('resolves prayer coordinates from an institution-owned event location', function () {
        withGlobalOwnerContext(function (): void {
            $institution = Institution::factory()->create();
            syncPrimaryAddressForTest($institution, [
                'latitude' => 3.1390,
                'longitude' => 101.6869,
            ]);

            $event = Event::factory()->create([
                'institution_id' => $institution->getKey(),
                'default_venue_id' => null,
            ]);

            expect($event->fresh()->prayer_coordinates)->toBe([
                'lat' => 3.139,
                'lng' => 101.6869,
            ]);
        });
    });
});

it('typesense facets the institution location ID', function () {
    $fields = config('scout.typesense.model-settings.'.Event::class.'.collection-schema.fields');

    expect(collect($fields)->firstWhere('name', 'institution_id'))
        ->toBe([
            'name' => 'institution_id',
            'type' => 'string',
            'optional' => true,
            'facet' => true,
        ]);
});

it('keeps the Typesense event schema aligned with searchable filters', function () {
    $fields = collect(config('scout.typesense.model-settings.'.Event::class.'.collection-schema.fields'))
        ->keyBy('name');

    expect($fields->get('event_format'))->toMatchArray([
        'name' => 'event_format',
        'type' => 'string',
        'facet' => true,
    ])
        ->and($fields->get('gender'))->toMatchArray([
            'name' => 'gender',
            'type' => 'string',
            'facet' => true,
        ])
        ->and($fields->get('children_allowed'))->toMatchArray([
            'name' => 'children_allowed',
            'type' => 'bool',
            'facet' => true,
        ])
        ->and($fields->get('venue_id'))->toMatchArray([
            'name' => 'venue_id',
            'type' => 'string',
            'facet' => true,
        ]);
});

it('searchable payload uses canonical language_codes', function () {
    withGlobalOwnerContext(function (): void {
        $malay = Language::query()->firstOrCreate(
            ['code' => 'ms'],
            ['name' => 'Malay', 'native' => 'Bahasa Melayu', 'dir' => 'ltr'],
        );

        $english = Language::query()->firstOrCreate(
            ['code' => 'en'],
            ['name' => 'English', 'native' => 'English', 'dir' => 'ltr'],
        );

        $event = Event::factory()->create([
            'status' => Approved::class,
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $event->syncLanguages([$malay->getKey(), $english->getKey()]);

        $payload = $event->fresh()->toSearchableArray();

        expect($payload['language_codes'])->toBe(['ms', 'en'])
            ->and($payload)->not->toHaveKey('language');
    });
});

it('deduplicates key person roles in the searchable payload', function () {
    withGlobalOwnerContext(function (): void {
        $event = Event::factory()->create([
            'status' => Approved::class,
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $moderator = Person::factory()->create();
        $imam = Person::factory()->create();
        $personInCharge = Person::factory()->create([
            'name' => 'Ustaz Searchable PIC',
            'searchable_name' => 'ustaz searchable pic',
        ]);

        $event->keyPeople()->create([
            'status' => 'active',
            'visibility' => 'public',
            'involveable_type' => 'person',
            'involveable_id' => $moderator->getKey(),
            'role_code' => EventKeyPersonRole::Moderator->value,
            'display_name' => $moderator->name,
        ]);

        $event->keyPeople()->create([
            'status' => 'active',
            'visibility' => 'public',
            'involveable_type' => 'person',
            'involveable_id' => $moderator->getKey(),
            'role_code' => EventKeyPersonRole::Moderator->value,
            'display_name' => $moderator->name,
        ]);

        $event->keyPeople()->create([
            'status' => 'active',
            'visibility' => 'public',
            'involveable_type' => 'person',
            'involveable_id' => $imam->getKey(),
            'role_code' => EventKeyPersonRole::Imam->value,
            'display_name' => $imam->name,
        ]);

        $event->keyPeople()->create([
            'status' => 'active',
            'visibility' => 'public',
            'involveable_type' => 'person',
            'involveable_id' => $personInCharge->getKey(),
            'role_code' => EventKeyPersonRole::PersonInCharge->value,
            'display_name' => $personInCharge->name,
        ]);

        $event->keyPeople()->create([
            'status' => 'active',
            'visibility' => 'public',
            'role_code' => EventKeyPersonRole::PersonInCharge->value,
            'display_name' => 'Encik Free Text PIC',
        ]);

        $payload = $event->fresh()->toSearchableArray();

        expect($payload['key_person_roles'])->toBe([
            EventKeyPersonRole::Moderator->value,
            EventKeyPersonRole::Imam->value,
            EventKeyPersonRole::PersonInCharge->value,
        ])->and($payload['key_person_person_ids'])->toBe([
            (string) $moderator->getKey(),
            (string) $imam->getKey(),
            (string) $personInCharge->getKey(),
        ])->and($payload['person_in_charge_ids'])->toBe([
            (string) $personInCharge->getKey(),
        ])->and($payload['person_in_charge_names'])
            ->toContain('ustaz searchable pic')
            ->toContain('Encik Free Text PIC');
    });
});

it('keeps every public event container discoverable and searchable', function () {
    withGlobalOwnerContext(function (): void {
        $event = Event::factory()->create([
            'status' => Approved::class,
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $discoverableIds = Event::discoverable()->pluck('id')->all();
        $activeIds = Event::active()->pluck('id')->all();

        expect($discoverableIds)->toContain($event->id)
            ->and($activeIds)->toContain($event->id)
            ->and($event->fresh()->shouldBeSearchable())->toBeTrue();
    });
});

it('resolves the public change badge without touching occurrences', function () {
    withGlobalOwnerContext(function (): void {
        $event = Event::factory()->create([
            'status' => Approved::class,
            'visibility' => 'public',
            'published_at' => now(),
        ]);

        $event->occurrences()->firstOrFail()->update(['status' => 'postponed']);

        DB::enableQueryLog();

        $label = $event->fresh()->public_change_badge_label;

        $occurrenceQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'event_occurrences'))
            ->count();

        expect($label)->toBeNull()
            ->and($occurrenceQueries)->toBe(0);
    });
});
