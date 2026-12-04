<?php

use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Models\Venue;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

test('authenticated user can list own registrations', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Masjid API',
        'slug' => 'masjid-api',
    ]);
    $venue = Venue::factory()->create([
        'name' => 'Dewan API',
    ]);

    $event = Event::factory()->create([
        'title' => 'User Registration Event',
        'slug' => 'user-registration-event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
        'institution_id' => $institution->id,
        'default_venue_id' => $venue->id,
    ]);

    $otherEvent = Event::factory()->create([
        'title' => 'Other Registration Event',
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $registration = Registration::factory()
        ->for($event)
        ->forRegistrant($user)
        ->withPrimaryParticipant('Ahmad Registrant', 'ahmad@example.test', '+60123456789')
        ->create([
            'status' => 'confirmed',
        ]);

    Registration::factory()
        ->for($otherEvent)
        ->forRegistrant($otherUser)
        ->create([
            'status' => 'confirmed',
        ]);

    Sanctum::actingAs($user);

    $response = $this->getJson(route('api.user.registrations.index'));

    $response->assertSuccessful()
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId))
        ->assertJsonPath('data.0.id', $registration->id)
        ->assertJsonPath('data.0.event_id', $event->id)
        ->assertJsonPath('data.0.user_id', $user->id)
        ->assertJsonPath('data.0.name', 'Ahmad Registrant')
        ->assertJsonPath('data.0.email', 'ahmad@example.test')
        ->assertJsonPath('data.0.phone', '+60123456789')
        ->assertJsonPath('data.0.status', 'confirmed')
        ->assertJsonPath('data.0.created_at', $registration->created_at?->toIso8601String())
        ->assertJsonPath('data.0.updated_at', $registration->updated_at?->toIso8601String())
        ->assertJsonPath('data.0.event.id', $event->id)
        ->assertJsonPath('data.0.event.title', 'User Registration Event')
        ->assertJsonPath('data.0.event.slug', 'user-registration-event')
        ->assertJsonPath('data.0.event.starts_at', $event->starts_at?->toIso8601String())
        ->assertJsonPath('data.0.event.status', 'approved')
        ->assertJsonPath('data.0.event.visibility', 'public')
        ->assertJsonPath('data.0.event.institution_id', $institution->id)
        ->assertJsonPath('data.0.event.venue_id', $venue->id)
        ->assertJsonPath('data.0.event.institution.id', $institution->id)
        ->assertJsonPath('data.0.event.institution.name', 'Masjid API')
        ->assertJsonPath('data.0.event.institution.slug', $institution->slug)
        ->assertJsonPath('data.0.event.venue.id', $venue->id)
        ->assertJsonPath('data.0.event.venue.name', 'Dewan API');
});

test('unauthenticated user cannot list registrations', function () {
    $response = $this->getJson(route('api.user.registrations.index'));

    $response->assertUnauthorized();
});

test('registration history paginates directly by account and resolves ties consistently', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $event = Event::factory()->create();
    $createdAt = now()->subDay();
    $ids = Registration::factory()->count(5)->for($event)->forRegistrant($user)->create([
        'status' => 'confirmed',
        'created_at' => $createdAt,
    ])->pluck('id')->sortDesc()->values()->all();

    Registration::factory()->for($event)->forRegistrant($other)->create(['status' => 'confirmed']);
    Registration::factory()->for($event)->create([
        'registrant_type' => (new Institution)->getMorphClass(),
        'registrant_id' => $user->getKey(),
        'status' => 'confirmed',
    ]);

    Sanctum::actingAs($user);
    foreach ([1, 2, 3] as $page) {
        $response = $this->getJson(route('api.user.registrations.index', ['page' => $page, 'per_page' => 2]))
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 5)
            ->assertJsonPath('meta.pagination.page', $page);
        expect(array_column($response->json('data'), 'id'))->toBe(array_slice($ids, ($page - 1) * 2, 2));
    }
});
