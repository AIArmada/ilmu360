<?php

declare(strict_types=1);

use App\Features\Engagement\Api\EventEngagement;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/**
 * D0 characterization: pin the engagement eligibility contracts that D4
 * resolved deliberately rather than accidentally.
 *
 * - Directory cards and the follow API agree: pending and verified public
 *   institutions/persons are followable. The API deliberately does not add
 *   the cards' speaker-status narrowing (D4d ruling).
 * - Event cards and the going API now share the inclusive effective-end
 *   window: an ongoing event (started past, ends future) stays going-eligible
 *   until `ends_at`, and a future event remains eligible.
 * - Save eligibility currently agrees: pending + public + published events
 *   are saveable from cards and the API.
 */
it('lets directory cards and the follow API follow pending public subjects', function (): void {
    $pendingInstitution = Institution::factory()->create(['status' => 'pending']);
    $pendingPerson = Person::factory()->create(['status' => 'pending']);
    $cardUser = User::factory()->create();

    $subjects = [
        'institution' => $pendingInstitution,
        'person' => $pendingPerson,
    ];

    foreach ($subjects as $type => $subject) {
        Livewire::actingAs($cardUser)
            ->test($type === 'institution' ? 'pages.institutions.index' : 'pages.persons.index')
            ->call('toggleFollow', (string) $subject->getKey())
            ->assertSee('data-follow-state="following"', false);

        expect($cardUser->isFollowing($subject))->toBeTrue();
    }

    Sanctum::actingAs(User::factory()->create());

    foreach ($subjects as $type => $subject) {
        $this->postJson(route('api.client.follows.store', [
            'type' => $type,
            'subject' => $subject->slug,
        ]))->assertCreated()
            ->assertJsonPath('data.is_following', true);
    }
});

it('accepts ongoing events through the effective end on cards and in the going API', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHours(2),
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addHour(),
    ]);

    $cardUser = User::factory()->create();

    Livewire::actingAs($cardUser)
        ->test('pages.events.index')
        ->call('toggleGoing', (string) $event->getKey());

    expect(app(EventEngagement::class)->isGoingToEvent(
        (string) $cardUser->getKey(),
        (string) $event->getKey(),
    ))->toBeTrue();

    Sanctum::actingAs(User::factory()->create());

    $this->putJson(route('api.events.going.update', $event))
        ->assertCreated()
        ->assertJsonPath('data.is_going', true)
        ->assertJsonPath('data.going_count', 2);
});

it('saves pending public events on both cards and the save API', function (): void {
    $event = Event::factory()->create([
        'status' => 'pending',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    $cardUser = User::factory()->create();

    Livewire::actingAs($cardUser)
        ->test('pages.events.index')
        ->call('toggleSave', (string) $event->getKey());

    expect(app(EventEngagement::class)->hasSavedEvent(
        (string) $cardUser->getKey(),
        (string) $event->getKey(),
    ))->toBeTrue();

    Sanctum::actingAs(User::factory()->create());

    $this->putJson(route('api.events.saved.update', $event))->assertCreated();
});
