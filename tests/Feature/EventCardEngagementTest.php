<?php

use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Livewire\Livewire;

it('updates event card engagement through the parent without nested components', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $country = ensureTestMalaysiaCountry();
    syncPrimaryAddressForTest($institution, [
        'country_id' => (string) $country->getKey(),
        'country_code' => 'MY',
    ]);
    $event = Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'delivery_mode' => 'in_person',
        'timing_mode' => 'absolute',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(7),
        'ends_at' => now()->addDays(7)->addHours(2),
    ]);

    $page = Livewire::actingAs($user)->test('pages.events.index')
        ->assertSee($event->title)
        ->assertSee('data-save-state="unsaved"', false)
        ->assertDontSee('components.event-card-engagement', false);

    $page->call('toggleSave', (string) $event->id)
        ->assertSee('data-save-state="saved"', false);
    $this->assertDatabaseHas('engagement_bookmarks', [
        'bookmarker_type' => $user->getMorphClass(),
        'bookmarker_id' => $user->id,
        'bookmarkable_type' => $event->getMorphClass(),
        'bookmarkable_id' => $event->id,
        'status' => 'active',
    ]);
    expect(app(UpdateEngagementCountersAction::class)->countBookmarks($event))->toBe(1);

    $page->call('toggleGoing', (string) $event->id)
        ->assertSee('data-going-state="going"', false);
    expect($event->goingBy()->forResponder($user)->active()->exists())->toBeTrue()
        ->and(app(UpdateEngagementCountersAction::class)->countResponses($event, 'going'))->toBe(1);

    $page->call('toggleSave', (string) $event->id)
        ->assertSee('data-save-state="unsaved"', false)
        ->call('toggleGoing', (string) $event->id)
        ->assertSee('data-going-state="not-going"', false);

    $this->assertDatabaseMissing('engagement_bookmarks', [
        'bookmarker_type' => $user->getMorphClass(),
        'bookmarker_id' => $user->id,
        'bookmarkable_type' => $event->getMorphClass(),
        'bookmarkable_id' => $event->id,
        'status' => 'active',
    ]);

    expect($event->goingBy()->forResponder($user)->active()->exists())->toBeFalse()
        ->and(app(UpdateEngagementCountersAction::class)->countBookmarks($event))->toBe(0)
        ->and(app(UpdateEngagementCountersAction::class)->countResponses($event, 'going'))->toBe(0);
});

it('removes the event from the saved-only listing immediately after unsaving', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    syncPrimaryAddressForTest($institution, [
        'country_id' => testMalaysiaCountryId(),
        'country_code' => 'MY',
    ]);
    $event = Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'delivery_mode' => 'in_person',
        'timing_mode' => 'absolute',
        'title' => 'Saved listing regression',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(7),
        'ends_at' => now()->addDays(7)->addHours(2),
    ]);

    Livewire::actingAs($user)->test('pages.events.index')
        ->call('toggleSave', (string) $event->id)
        ->call('toggleSavedOnly')
        ->assertSee($event->title)
        ->call('toggleSave', (string) $event->id)
        ->assertDontSee($event->title);
});

it('redirects guest card actions to login with the original listing', function (string $action): void {
    $event = Event::factory()->create();

    Livewire::test('pages.events.index')
        ->call($action, (string) $event->id)
        ->assertRedirect(route('login', ['redirect' => route('events.index', absolute: false)]));

    expect($event->goingBy()->active()->exists())->toBeFalse();
})->with(['toggleSave', 'toggleGoing']);
