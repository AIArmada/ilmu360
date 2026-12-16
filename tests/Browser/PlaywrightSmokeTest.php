<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;

beforeEach(function (): void {
    TrackedProperty::query()->where('slug', 'ilmu360')->update(['domain' => '127.0.0.1']);
});

test('home page renders in a real browser', function () {
    $this->get('/')->assertOk();

    visit('/')
        ->assertSee('ilmu360');
});

test('public directory navigation retains Livewire after returning to the home page', function () {
    visit('/')
        ->click('header a[href="'.route('institutions.index').'"][wire\\:navigate]:visible')
        ->assertPathIs('/institusi')
        ->click('header a[href="'.route('home').'"][wire\\:navigate]:visible')
        ->assertPathIs('/')
        ->assertSee('ilmu360');
});

function majlisBrowserAbsoluteTimeEvent(string $title, int $hour): Event
{
    $startsAt = now('UTC')->addDays(2)->setTime($hour, 0);

    $event = Event::factory()->create([
        'title' => $title,
        'institution_id' => Institution::factory(),
        'default_venue_id' => null,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    EventTimeExpression::query()->where('event_id', $event->getKey())->delete();

    EventOccurrence::query()->where('event_id', $event->getKey())->update([
        'title' => $title,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
    ]);

    return $event;
}

test('majlis absolute time range renders only in-range schedule cards', function () {
    majlisBrowserAbsoluteTimeEvent('Evening Browser Event', 20);
    majlisBrowserAbsoluteTimeEvent('Morning Browser Event', 9);

    $html = visit('/majlis?timing_mode=absolute&starts_time_from=19:00&starts_time_until=21:00&user_timezone=UTC')
        ->withCookie('user_timezone', 'UTC')
        ->withTimezone('UTC')
        ->content();

    expect($html)->toContain('Evening Browser Event')
        ->not->toContain('Morning Browser Event');
});

test('public navigation loads the workspace filter assets and returns to the lightweight home shell', function () {
    visit('/')
        ->click('header a[href="'.route('events.index').'"][wire\\:navigate]:visible')
        ->assertPathIs('/majlis')
        ->click('button[aria-controls="majlis-filter-panel"]')
        ->assertSee('Susun')
        ->click('header a[href="'.route('home').'"][wire\\:navigate]:visible')
        ->assertPathIs('/')
        ->assertSee('ilmu360');
});
