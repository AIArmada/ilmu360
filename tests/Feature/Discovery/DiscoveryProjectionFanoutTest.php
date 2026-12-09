<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Actions\SavePrimaryAddressAction;
use App\Features\Discovery\Actions\ProcessDiscoveryProjectionOutboxAction;
use App\Features\Discovery\Models\DiscoveryProjectionOutboxEntry;
use App\Features\Discovery\Models\EventDiscoveryProjection;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Actions\DeleteInstitutionAction;
use App\Features\Institutions\Actions\SaveInstitutionAction;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Actions\DeletePersonAction;
use App\Features\Persons\Models\Person;
use App\Features\Places\Actions\Venues\DeleteVenueAction;
use App\Features\Places\Models\Venue;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('enqueues linked events when a venue address changes and rebuilds their projections', function (): void {
    $country = ensureTestMalaysiaCountry();
    $venue = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
    $address = syncPrimaryAddressForTest($venue, [
        'country_id' => (string) $country->getKey(),
        'line1' => '1 Jalan Fanout Asal',
    ]);

    $event = Event::factory()->create([
        'title' => 'Fanout Venue Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $event->syncLocation($venue->getKey());

    expect(DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->where('status', 'pending')->exists())->toBeFalse();

    app(SavePrimaryAddressAction::class)->save('venue', (string) $venue->getKey(), (string) $address->getKey(), [
        'country_id' => (string) $country->getKey(),
        'line1' => '1 Jalan Fanout Baharu',
    ], []);

    // Address subject syncs run after commit in production; drive the
    // effects contract directly inside the test transaction.
    app(App\Shared\Contracts\AddressChangeEffects::class)->apply([[
        'morph_type' => 'venue',
        'id' => (string) $venue->getKey(),
        'name' => (string) $venue->getAttribute('name'),
        'event_ids' => [(string) $event->getKey()],
    ]]);

    expect(DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->where('status', 'pending')->exists())->toBeTrue();

    app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

    expect(EventDiscoveryProjection::query()->whereKey($event->getKey())->exists())->toBeTrue()
        ->and(DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->where('status', 'completed')->exists())->toBeTrue();
});

it('enqueues linked events when an institution is renamed and rebuilds their projections', function (): void {
    $institution = Institution::factory()->create(['name' => 'Masjid Fanout Asal', 'status' => 'verified']);
    $event = Event::factory()->create([
        'title' => 'Fanout Institution Majlis',
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    expect(DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->exists())->toBeFalse();

    app(SaveInstitutionAction::class)->handle(
        ['name' => 'Masjid Fanout Baharu'],
        User::factory()->create(),
        $institution,
    );

    expect(DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->where('status', 'pending')->exists())->toBeTrue();

    app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

    expect((string) EventDiscoveryProjection::query()->whereKey($event->getKey())->value('institution_search_text'))->toBe('Masjid Fanout Baharu');
});

it('enqueues linked events when an institution is deleted and rebuilds their projections', function (): void {
    $institution = Institution::factory()->create(['name' => 'Masjid Fanout Padam', 'status' => 'verified']);
    $event = Event::factory()->create([
        'title' => 'Fanout Delete Institution Majlis',
        'institution_id' => $institution->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    app(DeleteInstitutionAction::class)->handle($institution);

    expect(DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->where('status', 'pending')->exists())->toBeTrue();

    app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

    expect((string) (EventDiscoveryProjection::query()->whereKey($event->getKey())->value('institution_search_text') ?? ''))->toBeEmpty();
});

it('enqueues linked events when a person is deleted and rebuilds their projections', function (): void {
    $person = Person::factory()->create(['status' => 'verified']);
    $event = Event::factory()->create([
        'title' => 'Fanout Delete Person Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    DB::table('event_involvements')->insert([
        'id' => (string) Str::uuid(),
        'event_id' => $event->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => $person->getKey(),
        'role_code' => 'speaker',
        'status' => 'active',
        'visibility' => 'public',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(App\Features\Discovery\Api\DiscoveryProjectionSync::class)->syncEvent((string) $event->getKey());

    expect(EventDiscoveryProjection::query()->whereKey($event->getKey())->value('speaker_person_ids'))->toContain((string) $person->getKey());

    app(DeletePersonAction::class)->handle($person);

    expect(DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->where('status', 'pending')->exists())->toBeTrue();

    app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

    expect(EventDiscoveryProjection::query()->whereKey($event->getKey())->value('speaker_person_ids'))->not->toContain((string) $person->getKey());
});

it('enqueues linked events when a venue is deleted and rebuilds their projections', function (): void {
    $country = ensureTestMalaysiaCountry();
    $venue = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
    syncPrimaryAddressForTest($venue, [
        'country_id' => (string) $country->getKey(),
        'line1' => '1 Jalan Fanout Padam',
    ]);

    $event = Event::factory()->create([
        'title' => 'Fanout Delete Venue Majlis',
        'default_venue_id' => $venue->getKey(),
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    expect((string) EventDiscoveryProjection::query()->whereKey($event->getKey())->value('country_id'))->toBe((string) $country->getKey());

    app(DeleteVenueAction::class)->handle($venue);

    expect(DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->where('status', 'pending')->exists())->toBeTrue();

    app(ProcessDiscoveryProjectionOutboxAction::class)->handle(10);

    expect(DiscoveryProjectionOutboxEntry::query()->where('event_id', $event->getKey())->where('status', 'completed')->exists())->toBeTrue();
});
