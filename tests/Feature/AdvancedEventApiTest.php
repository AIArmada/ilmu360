<?php

use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Api\RegistrationScope;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

it('creates an advanced event with an institution primary organizer', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Test', 'status' => 'verified']);

    addTestMember($institution, $user, MemberRole::Editor);

    Sanctum::actingAs($user);

    $response = $this->postJson(route('api.client.advanced-events.store'), [
        'title' => 'Kuliah Maghrib Ramadan',
        'description' => 'Kuliah maghrib bulan Ramadan',
        'timezone' => 'Asia/Kuala_Lumpur',
        'program_starts_at' => now()->addDays(7)->format('Y-m-d H:i:s'),
        'program_ends_at' => now()->addDays(7)->addHours(2)->format('Y-m-d H:i:s'),
        'primary_organizer_id' => (string) $institution->getKey(),
        'default_event_category_ids' => [eventCategoryId('lain_lain')],
        'default_event_format' => EventFormat::InPerson->value,
        'visibility' => EventVisibility::Public->value,
        'registration_required' => false,
        'registration_mode' => RegistrationScope::Event->value,
    ]);

    $response->assertCreated()
        ->assertJsonStructure([
            'data' => ['event' => ['id', 'slug', 'title', 'status']],
            'meta' => ['request_id'],
        ]);

    $event = Event::query()->findOrFail($response->json('data.event.id'));

    expect($response->json('data.event.title'))->toBe('Kuliah Maghrib Ramadan')
        ->and($response->json('data.event.status'))->toBe('draft')
        ->and($event->created_by_type)->toBe($user->getMorphClass())
        ->and($event->created_by_id)->toBe($user->getKey());
});

it('creates an advanced event with a person primary organizer', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjekt Test', 'status' => 'verified']);
    $person = Person::factory()->create(['name' => 'Ustaz Test', 'status' => 'verified']);

    addTestMember($institution, $user, MemberRole::Editor);
    addTestMember($person, $user, MemberRole::Admin);

    Sanctum::actingAs($user);

    $response = $this->postJson(route('api.client.advanced-events.store'), [
        'title' => 'Kuliah Subuh',
        'timezone' => 'Asia/Kuala_Lumpur',
        'program_starts_at' => now()->addDays(14)->format('Y-m-d H:i:s'),
        'program_ends_at' => now()->addDays(14)->addHours(1)->format('Y-m-d H:i:s'),
        'primary_organizer_id' => (string) $person->getKey(),
        'location_institution_id' => (string) $institution->getKey(),
        'default_event_category_ids' => [eventCategoryId('lain_lain')],
        'default_event_format' => EventFormat::InPerson->value,
        'visibility' => EventVisibility::Public->value,
        'registration_required' => false,
        'registration_mode' => RegistrationScope::Event->value,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.event.title', 'Kuliah Subuh');
});

it('rejects advanced event creation when not authenticated', function () {
    $response = $this->postJson(route('api.client.advanced-events.store'), [
        'title' => 'Test',
    ]);

    $response->assertUnauthorized();
});

it('rejects advanced event creation with invalid primary organizer', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Test', 'status' => 'verified']);

    addTestMember($institution, $user, MemberRole::Editor);

    Sanctum::actingAs($user);

    $response = $this->postJson(route('api.client.advanced-events.store'), [
        'title' => 'Kuliah Maghrib',
        'timezone' => 'Asia/Kuala_Lumpur',
        'program_starts_at' => now()->addDays(7)->format('Y-m-d H:i:s'),
        'program_ends_at' => now()->addDays(7)->addHours(2)->format('Y-m-d H:i:s'),
        'primary_organizer_id' => (string) Str::uuid(),
        'default_event_category_ids' => [eventCategoryId('lain_lain')],
        'default_event_format' => EventFormat::InPerson->value,
        'visibility' => EventVisibility::Public->value,
        'registration_required' => false,
        'registration_mode' => RegistrationScope::Event->value,
    ]);

    $response->assertForbidden();
});
