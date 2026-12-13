<?php

use AIArmada\Events\Features\Catalog\Models\EventInvolvement;
use AIArmada\Events\Features\Catalog\Models\EventRole;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Venues\Models\VenueSpaceType;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use Database\Seeders\AdvancedEventSeeder;
use Database\Seeders\AIArmada\FoundationSeeder;
use Database\Seeders\EventSeeder;

it('seeds package occurrences sessions roles and prayer expressions', function (): void {
    $this->seed(FoundationSeeder::class);

    Institution::factory()->create(['status' => 'verified']);
    Person::factory()->count(3)->create(['status' => 'verified']);

    $this->seed(AdvancedEventSeeder::class);

    $event = Event::query()
        ->where('title', 'Program Ramadan: Tadabbur & Qiyam')
        ->latest('created_at')
        ->firstOrFail();

    $occurrence = $event->occurrences()->first();
    $session = $occurrence?->sessions()->first();

    expect($occurrence)->not->toBeNull()
        ->and($session)->not->toBeNull();

    if ($occurrence === null || $session === null) {
        return;
    }

    $involvement = EventInvolvement::query()
        ->where('event_session_id', $session->id)
        ->where('role_code', EventKeyPersonRole::Speaker->value)
        ->first();
    $expression = EventTimeExpression::query()
        ->where('event_session_id', $session->id)
        ->where('anchor_type', 'prayer')
        ->first();

    expect(EventRole::query()->whereKey($involvement?->event_role_id)->value('code'))
        ->toBe(EventKeyPersonRole::Speaker->value)
        ->and($involvement?->event_occurrence_id)->toBe($occurrence->id)
        ->and($involvement?->event_session_id)->toBe($session->id)
        ->and($expression?->event_occurrence_id)->toBe($occurrence->id)
        ->and($expression?->event_session_id)->toBe($session->id)
        ->and($expression?->display_label)->toBe('Selepas Tarawih');

    $location = $event->fresh()->load('primaryLocation.venueSpace')->primaryLocation;

    expect($location)->not->toBeNull()
        ->and($location?->venue_space_id)->not->toBeNull()
        ->and($location?->venueSpace?->name)->toBe('Dewan Utama')
        ->and($location?->venueSpace?->venue_id)->toBeNull()
        ->and($location?->space_name_snapshot)->toBe('Dewan Utama')
        ->and((string) $location?->venue_space_type_id)
        ->toBe((string) VenueSpaceType::query()->where('code', 'hall')->value('id'))
        ->and($event->institution_id)->not->toBeNull();

    $space = Space::query()->find($location?->venue_space_id);

    expect($space?->institutions()->whereKey($event->institution_id)->exists())->toBeTrue();
});

it('seeds venue-owned events with a venue-owned venue space', function (): void {
    $venue = Venue::factory()->create(['status' => 'verified']);
    $event = Event::factory()->create([
        'institution_id' => null,
        'default_venue_id' => $venue->getKey(),
        'delivery_mode' => 'in_person',
    ]);

    $seeder = new class extends EventSeeder
    {
        public function syncVenueLocation(Event $event, Venue $venue): void
        {
            $this->syncSeededEventLocation($event, venue: $venue);
        }
    };

    $seeder->syncVenueLocation($event, $venue);

    $location = $event->fresh()->load('primaryLocation.venueSpace')->primaryLocation;

    expect($location)->not->toBeNull()
        ->and($location?->venue_id)->toBe($venue->getKey())
        ->and($location?->venue_space_id)->not->toBeNull()
        ->and($location?->venueSpace?->venue_id)->toBe($venue->getKey());
});

it('does not create duplicate advanced event fixtures or sessions on reseeding', function (): void {
    $this->seed(FoundationSeeder::class);
    Institution::factory()->create(['status' => 'verified']);
    Person::factory()->count(3)->create(['status' => 'verified']);

    $this->seed(AdvancedEventSeeder::class);
    $events = Event::query()->orderBy('id')->pluck('id')->all();
    $sessions = EventInvolvement::query()->whereNotNull('event_session_id')->count();

    $this->seed(AdvancedEventSeeder::class);

    expect(Event::query()->orderBy('id')->pluck('id')->all())->toBe($events)
        ->and(EventInvolvement::query()->whereNotNull('event_session_id')->count())->toBe($sessions);
});

it('rejects advanced event seeding when a required event role is missing', function (): void {
    $this->seed(FoundationSeeder::class);
    EventRole::query()->where('code', EventKeyPersonRole::Moderator->value)->delete();
    Person::factory()->count(2)->create(['status' => 'verified']);

    expect(fn () => $this->seed(AdvancedEventSeeder::class))
        ->toThrow(RuntimeException::class, 'Advanced event seed requires the event role catalog.')
        ->and(Event::query()->count())->toBe(0)
        ->and(EventInvolvement::query()->count())->toBe(0);
});
