<?php

use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use App\Features\Events\Models\Event;
use App\Models\User;
use Livewire\Livewire;

it('toggles event saves via livewire actions', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(7),
    ]);

    $component = Livewire::actingAs($user)
        ->test('pages.events.show', ['event' => $event])
        ->assertSet('isSaved', false);

    $queries = [];
    Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    $component->call('toggleSave')
        ->assertSet('isSaved', true);

    expect(collect($queries)->contains(fn (string $sql) => str_contains($sql, 'event_materials')))->toBeFalse();

    $this->assertDatabaseHas('engagement_bookmarks', [
        'bookmarker_type' => $user->getMorphClass(),
        'bookmarker_id' => $user->id,
        'bookmarkable_type' => $event->getMorphClass(),
        'bookmarkable_id' => $event->id,
        'status' => 'active',
    ]);

    $component->call('toggleSave')
        ->assertSet('isSaved', false);

    $this->assertDatabaseMissing('engagement_bookmarks', [
        'bookmarker_type' => $user->getMorphClass(),
        'bookmarker_id' => $user->id,
        'bookmarkable_type' => $event->getMorphClass(),
        'bookmarkable_id' => $event->id,
        'status' => 'active',
    ]);

    expect(app(UpdateEngagementCountersAction::class)->countBookmarks($event))->toBe(0);
});

it('toggles event going from the featured homepage cards', function () {
    $user = User::factory()->create();
    $event = Event::factory()->featured()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3)->addHours(2),
    ]);

    $component = Livewire::actingAs($user)
        ->test('pages.home')
        ->assertSee('data-going-icon="event"', false)
        ->assertSee('data-going-state="not-going"', false)
        ->assertSee('data-save-icon="event"', false)
        ->assertDontSee('data-signal-event="share.event_clicked"', false);

    $component->call('toggleGoing', $event->id)
        ->assertSee('data-going-state="going"', false);

    expect($event->goingBy()->forResponder($user)->active()->exists())->toBeTrue();

    $component->call('toggleGoing', $event->id)
        ->assertSee('data-going-state="not-going"', false);

    expect($event->goingBy()->forResponder($user)->active()->exists())->toBeFalse();
});
