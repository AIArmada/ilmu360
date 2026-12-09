<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Actions\SavePrimaryAddressAction;
use App\Features\Discovery\Actions\ProcessDiscoveryProjectionOutboxAction;
use App\Features\Discovery\Models\DiscoveryProjectionOutboxEntry;
use App\Features\Discovery\Models\EventDiscoveryProjection;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Actions\SaveInstitutionAction;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Models\Venue;
use App\Models\User;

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
