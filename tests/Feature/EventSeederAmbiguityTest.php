<?php

use AIArmada\Addressing\Database\Seeders\AddressingSeeder;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\ScheduleKind;
use App\Features\Events\Actions\Scheduling\SyncEventScheduleAction;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use Database\Seeders\AIArmada\FoundationSeeder;
use Database\Seeders\EventSeeder;
use Illuminate\Support\Carbon;

it('rejects an ambiguous schedule seed instead of creating another event', function (): void {
    $this->seed(AddressingSeeder::class);
    $this->seed(FoundationSeeder::class);

    $institution = Institution::factory()->create([
        'name' => 'Masjid Tengku Ampuan Jemaah Bukit Jelutong',
        'status' => 'verified',
    ]);
    $startsAt = Carbon::parse('2026-01-05 10:30', 'Asia/Kuala_Lumpur')->utc();
    $endsAt = $startsAt->copy()->addMinutes(90);
    $events = Event::factory()->count(2)->create([
        'institution_id' => $institution->getKey(),
        'default_venue_id' => null,
        'title' => 'Dhuha: Adab Iman',
        'delivery_mode' => EventFormat::InPerson->value,
        'starts_at' => $startsAt,
        'ends_at' => $endsAt,
        'timing_mode' => TimingMode::Absolute->value,
        'prayer_reference' => null,
        'prayer_offset' => null,
    ]);

    foreach ($events as $event) {
        app(SyncEventScheduleAction::class)->execute(
            event: $event,
            scheduleKind: ScheduleKind::CustomChain,
            startsAt: $startsAt,
            endsAt: $endsAt,
            timezone: 'Asia/Kuala_Lumpur',
            timingMode: TimingMode::Absolute,
        );
    }

    $ids = Event::query()->orderBy('id')->pluck('id')->all();

    expect(fn () => $this->seed(EventSeeder::class))
        ->toThrow(RuntimeException::class, 'Ambiguous scheduled event seed: Dhuha: Adab Iman.')
        ->and(Event::query()->orderBy('id')->pluck('id')->all())->toBe($ids);
});
