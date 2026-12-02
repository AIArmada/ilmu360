<?php

use AIArmada\Engagement\Features\Counters\Models\EngagementCounter;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3),
    ]);
});

it('allows an authenticated user to mark going for an event', function () {
    Sanctum::actingAs($this->user);

    $response = $this->putJson(route('api.events.going.update', $this->event));

    $response->assertCreated()
        ->assertJsonPath('message', 'Going recorded successfully.')
        ->assertJsonPath('data.is_going', true)
        ->assertJsonPath('data.going_count', 1)
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));

    $this->assertDatabaseHas((string) config('engagement.database.tables.responses'), [
        'responder_type' => $this->user->getMorphClass(),
        'responder_id' => $this->user->id,
        'respondable_type' => $this->event->getMorphClass(),
        'respondable_id' => $this->event->id,
        'response_type' => 'going',
    ]);
});

it('event me returns current going state for the authenticated user', function () {
    Sanctum::actingAs($this->user);

    $this->putJson(route('api.events.going.update', $this->event));
    $this->putJson(route('api.events.saved.update', $this->event));

    $this->getJson(route('api.events.me.show', $this->event))
        ->assertOk()
        ->assertJsonPath('data.saved.is_saved', true)
        ->assertJsonPath('data.saved.saves_count', 1)
        ->assertJsonPath('data.going.is_going', true)
        ->assertJsonPath('data.going.going_count', 1)
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));
});

it('lists the current users going events', function () {
    Sanctum::actingAs($this->user);

    $institution = Institution::factory()->create([
        'name' => 'Masjid Going',
        'slug' => 'masjid-going',
    ]);
    $venue = Venue::factory()->create([
        'name' => 'Dewan Going',
    ]);
    $person = Person::factory()->create([
        'name' => 'Person Going',
        'slug' => 'person-going',
    ]);

    $first = Event::factory()->create([
        'title' => 'Going Event One',
        'slug' => 'going-event-one',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(1),
        'event_url' => 'https://example.com/events/going-event-one',
        'institution_id' => $institution->id,
        'default_venue_id' => $venue->id,
    ]);
    $second = Event::factory()->create([
        'title' => 'Going Event Two',
        'status' => 'cancelled',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);
    $inactive = Event::factory()->create([
        'title' => 'Inactive Going Event',
        'status' => 'draft',
        'visibility' => 'private',
        'starts_at' => now()->addDays(4),
    ]);

    $first->persons()->attach($person->id);

    foreach ([$first, $second, $inactive] as $event) {
        $this->user->respond($event, 'going');
    }

    $this->getJson(route('api.events.going.index'))
        ->assertOk()
        ->assertJsonPath('meta.pagination.has_more', false)
        ->assertJsonPath('data.0.id', $first->id)
        ->assertJsonPath('data.0.title', 'Going Event One')
        ->assertJsonPath('data.0.slug', 'going-event-one')
        ->assertJsonPath('data.0.status', 'approved')
        ->assertJsonPath('data.0.visibility', 'public')
        ->assertJsonPath('data.0.event_url', 'https://example.com/events/going-event-one')
        ->assertJsonPath('data.0.institution.id', $institution->id)
        ->assertJsonPath('data.0.institution.name', 'Masjid Going')
        ->assertJsonPath('data.0.institution.slug', $institution->slug)
        ->assertJsonPath('data.0.venue.id', $venue->id)
        ->assertJsonPath('data.0.venue.name', 'Dewan Going')
        ->assertJsonPath('data.0.persons.0.id', $person->id)
        ->assertJsonPath('data.0.persons.0.name', 'Person Going')
        ->assertJsonPath('data.0.persons.0.slug', $person->slug)
        ->assertJsonPath('data.0.persons.0.pivot.event_id', $first->id)
        ->assertJsonPath('data.0.pivot.event_id', $first->id)
        ->assertJsonPath('data.0.pivot.user_id', $this->user->id)
        ->assertJsonMissing(['id' => $inactive->id])
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));
});

it('allows an authenticated user to mark an ongoing event as going through its effective end', function () {
    $ongoingEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHours(2),
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addHour(),
    ]);

    Sanctum::actingAs($this->user);

    $this->putJson(route('api.events.going.update', $ongoingEvent))
        ->assertCreated()
        ->assertJsonPath('message', 'Going recorded successfully.')
        ->assertJsonPath('data.is_going', true)
        ->assertJsonPath('data.going_count', 1);
});

it('allows an authenticated user to remove a going record', function () {
    Sanctum::actingAs($this->user);

    $this->putJson(route('api.events.going.update', $this->event));

    $this->deleteJson(route('api.events.going.destroy', $this->event))
        ->assertOk()
        ->assertJsonPath('message', 'Going removed successfully.')
        ->assertJsonPath('data.is_going', false)
        ->assertJsonPath('data.going_count', 0)
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));

    $this->deleteJson(route('api.events.going.destroy', $this->event))
        ->assertOk()
        ->assertJsonPath('message', 'Event was not marked as going.')
        ->assertJsonPath('data.is_going', false)
        ->assertJsonPath('data.going_count', 0);

    $this->assertDatabaseMissing((string) config('engagement.database.tables.responses'), [
        'responder_type' => $this->user->getMorphClass(),
        'responder_id' => $this->user->id,
        'respondable_type' => $this->event->getMorphClass(),
        'respondable_id' => $this->event->id,
        'response_type' => 'going',
        'status' => 'active',
    ]);
});

it('recalculates stale going_count from source rows when marking going', function () {
    Sanctum::actingAs($this->user);

    withGlobalOwnerContext(fn () => EngagementCounter::updateOrCreate([
        'subject_type' => $this->event->getMorphClass(),
        'subject_id' => $this->event->getKey(),
        'counter_type' => 'responses',
        'counter_key' => 'going',
    ], ['count_value' => 17]));

    $this->putJson(route('api.events.going.update', $this->event))
        ->assertCreated()
        ->assertJsonPath('data.going_count', 1);

    expect(withGlobalOwnerContext(fn () => EngagementCounter::where('subject_type', $this->event->getMorphClass())
        ->where('subject_id', $this->event->getKey())
        ->where('counter_type', 'responses')
        ->where('counter_key', 'going')
        ->value('count_value') ?? 0))->toBe(1);
});

it('rejects marking going for past events', function () {
    Sanctum::actingAs($this->user);

    $pastEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->subHours(20),
    ]);

    $this->putJson(route('api.events.going.update', $pastEvent))
        ->assertForbidden()
        ->assertJsonPath('error.message', 'Cannot mark going for past events.');

});

it('rejects marking going once the effective end has passed', function () {
    Sanctum::actingAs($this->user);

    $endedEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHours(4),
        'starts_at' => now()->subHours(3),
        'ends_at' => now()->subHour(),
    ]);

    $this->putJson(route('api.events.going.update', $endedEvent))
        ->assertForbidden()
        ->assertJsonPath('error.message', 'Cannot mark going for past events.');
});

it('rejects marking going for non-public events', function () {
    Sanctum::actingAs($this->user);

    $inactiveEvent = Event::factory()->create([
        'status' => 'draft',
        'visibility' => 'private',
        'starts_at' => now()->addDay(),
    ]);

    $this->putJson(route('api.events.going.update', $inactiveEvent))
        ->assertForbidden()
        ->assertJsonPath('error.message', 'This event cannot be marked as going.');
});

it('rejects marking going for unknown postponed events', function () {
    Sanctum::actingAs($this->user);

    $postponedEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $postponedEvent->occurrences()->delete();

    EventOccurrence::factory()->create([
        'event_id' => $postponedEvent->id,
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'status' => 'postponed',
    ]);

    $this->putJson(route('api.events.going.update', $postponedEvent))
        ->assertForbidden()
        ->assertJsonPath('error.message', 'This event cannot be marked as going.');
});

it('keeps missing institution and venue relations as null in the going events list', function () {
    Sanctum::actingAs($this->user);

    $event = Event::factory()->create([
        'title' => 'Going Event Without Relations',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(4),
        'institution_id' => null,
        'default_venue_id' => null,
    ]);

    $this->user->respond($event, 'going');

    $this->getJson(route('api.events.going.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', $event->id)
        ->assertJsonPath('data.0.institution', null)
        ->assertJsonPath('data.0.venue', null);
});

it('marking going twice is idempotent', function () {
    Sanctum::actingAs($this->user);

    $this->putJson(route('api.events.going.update', $this->event))
        ->assertCreated();

    $this->putJson(route('api.events.going.update', $this->event))
        ->assertOk()
        ->assertJsonPath('message', 'Event already marked as going.')
        ->assertJsonPath('data.is_going', true)
        ->assertJsonPath('data.going_count', 1);
});
