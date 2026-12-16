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
