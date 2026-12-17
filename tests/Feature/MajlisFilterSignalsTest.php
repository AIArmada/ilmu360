<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Signals\Features\Ingestion\Api\IngestedSignalEvent;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\EntryPoints\Livewire\Pages\Index;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Shared\Signals\SignalRecorder;
use Illuminate\Http\Request;
use Livewire\Livewire;

function majlisFilterSignalRecorder(): object
{
    return new class implements SignalRecorder
    {
        /** @var list<array{eventName: string, eventCategory: string, actorId: ?string, properties: array<string, mixed>}> */
        public array $calls = [];

        public function record(
            string $eventName,
            string $eventCategory,
            ?string $actorId = null,
            array $properties = [],
            ?Request $request = null,
            ?string $anonymousId = null,
        ): ?IngestedSignalEvent {
            $this->calls[] = [
                'eventName' => $eventName,
                'eventCategory' => $eventCategory,
                'actorId' => $actorId,
                'properties' => $properties,
            ];

            return null;
        }
    };
}

function majlisAbsoluteTimeEvent(string $title, int $hour): Event
{
    $startsAt = now('UTC')->addDays(2)->setTime($hour, 0);

    $event = Event::factory()->create([
        'title' => $title,
        'institution_id' => Institution::factory(),
        'default_venue_id' => null,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => EventAgeGroup::AllAges->value,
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

it('records a discovery signal and renders only in-range cards for an absolute time range', function (): void {
    majlisAbsoluteTimeEvent('Evening Signal Event', 20);
    majlisAbsoluteTimeEvent('Morning Signal Event', 9);

    $recorder = majlisFilterSignalRecorder();
    app()->instance(SignalRecorder::class, $recorder);

    Livewire::withCookie('user_timezone', 'UTC')
        ->withHeaders(['X-Timezone' => 'UTC'])
        ->test(Index::class)
        ->call('applyFilterDraft', [
            'date_shortcut' => 'custom',
            'timing_mode' => 'absolute',
            'starts_time_from' => '19:00',
            'starts_time_until' => '21:00',
        ])
        ->assertSet('timing_mode', 'absolute')
        ->assertSet('starts_time_from', '19:00')
        ->assertSee('Evening Signal Event')
        ->assertDontSee('Morning Signal Event');

    expect($recorder->calls)->toHaveCount(1)
        ->and($recorder->calls[0]['eventName'])->toBe('listing.filtered')
        ->and($recorder->calls[0]['eventCategory'])->toBe('discovery')
        ->and($recorder->calls[0]['properties']['surface'])->toBe('majlis.index')
        ->and($recorder->calls[0]['properties']['result_count'])->toBe(1)
        ->and($recorder->calls[0]['properties']['filter_keys'])
        ->toContain('timing_mode')
        ->toContain('starts_time_from')
        ->toContain('starts_time_until');
});

it('does not record a discovery signal when the applied draft has no query or filters', function (): void {
    $recorder = majlisFilterSignalRecorder();
    app()->instance(SignalRecorder::class, $recorder);

    Livewire::withCookie('user_timezone', 'UTC')
        ->test(Index::class)
        ->call('applyFilterDraft', []);

    expect($recorder->calls)->toBe([]);
});

it('records a discovery signal when live native filter controls update', function (): void {
    $recorder = majlisFilterSignalRecorder();
    app()->instance(SignalRecorder::class, $recorder);

    $singapore = ensureTestAddressCountry('SG', 'Singapore', 'SGP', ['Asia/Singapore'], '65');
    $geo = createTestPackageGeography('Negeri Signal '.uniqid(), 'Daerah Signal '.uniqid(), country: $singapore);
    $institution = Institution::factory()->create(['status' => 'verified']);

    $component = Livewire::withCookie('user_timezone', 'UTC')
        ->withHeaders(['X-Timezone' => 'UTC'])
        ->withQueryParams(['filters_panel' => 'open'])
        ->test(Index::class)
        ->set('filterData.country_id', (string) $geo['country']->getKey())
        ->set('filterData.state_id', (string) $geo['state']->getKey())
        ->set('filterData.area_assignments.administrative_district', (string) $geo['district']->getKey())
        ->set('filterData.institution_id', (string) $institution->getKey());

    $last = end($recorder->calls);

    expect($recorder->calls)->toHaveCount(4)
        ->and(array_unique(array_column($recorder->calls, 'eventName')))->toBe(['listing.filtered'])
        ->and($last['eventName'])->toBe('listing.filtered')
        ->and($last['eventCategory'])->toBe('discovery')
        ->and($last['properties']['surface'])->toBe('majlis.index')
        ->and($last['properties']['interaction_type'])->toBe('filter')
        ->and($last['properties']['result_count'])->toBeInt()
        ->and($last['properties']['filter_keys'])
        ->toContain('country_id', 'state_id', 'area_assignments', 'institution_id');

    $component
        ->assertSee('data-signal-change-event="filter.changed"', false)
        ->assertSee('data-signal-control="country_id"', false)
        ->assertSee('data-signal-control="institution_id"', false)
        ->assertSee('name="institution_id"', false);
});

it('records a discovery signal when the live native radius control updates', function (): void {
    $recorder = majlisFilterSignalRecorder();
    app()->instance(SignalRecorder::class, $recorder);

    $component = Livewire::withCookie('user_timezone', 'UTC')
        ->withHeaders(['X-Timezone' => 'UTC'])
        ->withQueryParams(['filters_panel' => 'open'])
        ->test(Index::class)
        ->call('setLocation', 3.15, 101.65)
        ->set('filterData.radius_km', 25);

    $last = end($recorder->calls);

    expect($recorder->calls)->toHaveCount(2)
        ->and(array_unique(array_column($recorder->calls, 'eventName')))->toBe(['listing.filtered'])
        ->and($last['eventName'])->toBe('listing.filtered')
        ->and($last['properties']['surface'])->toBe('majlis.index')
        ->and($last['properties']['filter_keys'])
        ->toContain('lat', 'lng', 'radius_km');

    $component
        ->assertSee('name="radius_km"', false)
        ->assertSee('data-signal-control="radius_km"', false);
});

it('tracks native filter changes from the filter form and date/time controls', function (): void {
    $component = Livewire::withQueryParams(['filters_panel' => 'open'])->test(Index::class);

    $component
        ->assertSee('data-signal-component="events_index_filters"', false)
        ->assertSee('data-signal-control="filter_form"', false)
        ->assertSee('name="date_shortcut"', false)
        ->assertSee('name="event_format"', false)
        ->assertSee('data-signal-control="starts_time_from"', false)
        ->assertSee('data-signal-control="starts_time_until"', false);
});

it('recomputes the listing after multiple mutations on the same component instance', function (): void {
    majlisAbsoluteTimeEvent('First Filtered Event', 20);
    majlisAbsoluteTimeEvent('Second Filtered Event', 9);

    $recorder = majlisFilterSignalRecorder();
    app()->instance(SignalRecorder::class, $recorder);

    $component = Livewire::withCookie('user_timezone', 'UTC')
        ->withHeaders(['X-Timezone' => 'UTC'])
        ->test(Index::class)
        ->instance();

    $component->applyFilterDraft([
        'date_shortcut' => 'custom',
        'timing_mode' => 'absolute',
        'starts_time_from' => '19:00',
        'starts_time_until' => '21:00',
    ]);
    expect($component->scheduleItems()->total())->toBe(1);

    $component->applyFilterDraft([
        'date_shortcut' => 'custom',
        'timing_mode' => 'absolute',
        'starts_time_from' => '08:00',
        'starts_time_until' => '10:00',
    ]);

    expect(collect($component->scheduleItems()->items())->map(fn ($leaf): string => $leaf->title())->all())->toBe(['Second Filtered Event'])
        ->and($recorder->calls[1]['properties']['result_count'])->toBe(1);

    $component->clearAllFilters();

    expect($component->scheduleItems()->total())->toBe(2);
});
