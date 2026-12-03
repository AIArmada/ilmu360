<?php

use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventChangeSeverity;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\References\Api\Enums\ReferenceType;
use App\Features\References\Models\Reference;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

it('lists only publicly reachable statuses (approved, pending, cancelled)', function () {
    $approvedPublic = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $pendingPublic = Event::factory()->create([
        'status' => 'pending',
        'visibility' => EventVisibility::Public,
    ]);

    $cancelledPublic = Event::factory()->create([
        'status' => 'cancelled',
        'visibility' => EventVisibility::Public,
    ]);

    $draftPublic = Event::factory()->create([
        'status' => 'draft',
        'visibility' => EventVisibility::Public,
    ]);

    $approvedUnlisted = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Unlisted,
    ]);

    $inactiveApproved = Event::factory()->create([
        'status' => 'draft',
        'visibility' => EventVisibility::Public,
    ]);

    $response = $this->getJson(route('api.events.index'));

    $response->assertOk()
        ->assertJsonPath('meta.pagination.total', 3)
        ->assertJsonPath('meta.pagination.has_more', false)
        ->assertJsonPath('meta.pagination.next_page', null)
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));

    $eventIds = collect($response->json('data'))->pluck('id')->all();

    expect($eventIds)
        ->toContain($approvedPublic->id)
        ->toContain($pendingPublic->id)
        ->toContain($cancelledPublic->id)
        ->not()->toContain($draftPublic->id)
        ->not()->toContain($approvedUnlisted->id)
        ->not()->toContain($inactiveApproved->id);
});

it('filters events by canonical event category ids', function () {
    $kuliah = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now(),
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
    ]);

    $forum = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now(),
        'event_category_ids' => [eventCategoryId('forum_diskusi')],
    ]);

    $response = $this->getJson('/api/v1/events?filter[event_category_ids]='.eventCategoryId('kuliah_ceramah'));

    $response->assertOk();

    $eventIds = collect($response->json('data'))->pluck('id')->all();

    expect($eventIds)
        ->toContain($kuliah->id)
        ->not()->toContain($forum->id);
});

it('filters events through canonical package query parameters', function () {
    $institution = Institution::factory()->create();
    $venue = Venue::factory()->create();
    $otherInstitution = Institution::factory()->create();
    $otherVenue = Venue::factory()->create();

    $matchingEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now(),
        'delivery_mode' => EventFormat::Online,
        'institution_id' => $institution->id,
        'default_venue_id' => $venue->id,
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
    ]);

    $otherEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now(),
        'delivery_mode' => EventFormat::Physical,
        'institution_id' => $otherInstitution->id,
        'default_venue_id' => $otherVenue->id,
        'event_category_ids' => [eventCategoryId('forum_diskusi')],
    ]);

    foreach ([
        'delivery_mode' => EventFormat::Online->value,
        'institution_id' => $institution->id,
        'default_venue_id' => $venue->id,
        'event_category_ids' => eventCategoryId('kuliah_ceramah'),
    ] as $filter => $value) {
        $response = $this->getJson('/api/v1/events?'.http_build_query([
            'filter' => [$filter => $value],
        ]));

        $response->assertSuccessful()
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.id', $matchingEvent->id);

        expect(collect($response->json('data'))->pluck('id')->all())
            ->not->toContain($otherEvent->id);
    }
});

it('rejects unknown event filters', function () {
    Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    foreach (['not_a_filter', 'another_unknown_filter'] as $unknownFilter) {
        $this->getJson('/api/v1/events?'.http_build_query([
            'filter' => [$unknownFilter => 'online'],
        ]))->assertBadRequest();
    }
});

it('filters events by linked reference ids', function () {
    $reference = Reference::factory()->create([
        'status' => 'verified',
    ]);

    $matchingEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $otherEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $reference->events()->attach($matchingEvent, ['sort_order' => 1]);

    $response = $this->getJson('/api/v1/events?filter[reference_ids][]='.$reference->id);

    $response->assertOk();

    $eventIds = collect($response->json('data'))->pluck('id')->all();

    expect($eventIds)
        ->toContain($matchingEvent->id)
        ->not()->toContain($otherEvent->id);
});

it('clamps public event index per_page values to the supported maximum', function () {
    Event::factory()->count(60)->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $this->getJson('/api/v1/events?per_page=500')
        ->assertOk()
        ->assertJsonPath('meta.pagination.per_page', 50)
        ->assertJsonPath('meta.pagination.has_more', true)
        ->assertJsonPath('meta.pagination.next_page', 2)
        ->assertJsonCount(50, 'data');
});

it('supports sparse fields on the public event index', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'title' => 'Sparse Event Payload',
    ]);

    $response = $this->getJson('/api/v1/events?fields=id,title,starts_at,card_image_url&filter[search]=Sparse%20Event%20Payload')
        ->assertOk();

    expect($response->json('data.0.id'))->toBe((string) $event->id)
        ->and(array_keys($response->json('data.0')))->toBe(['id', 'title', 'starts_at', 'card_image_url']);
});

it('rejects unsupported sparse fields on the public event index', function () {
    $this->getJson('/api/v1/events?fields=id,unknown_field')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('fields');
});

it('filters events by package area assignments', function () {
    $geo = createTestPackageGeography('Selangor', 'API District '.uniqid(), 'API Subdistrict A '.uniqid());
    $subdistrictB = createTestAddressArea('API Subdistrict B '.uniqid(), 3, parent: $geo['district'], country: $geo['country']);
    $district = $geo['district'];
    $subdistrictA = $geo['subdistrict'];

    $venueA = Venue::factory()->create();
    syncPrimaryAddressForTest($venueA, $geo['address']);

    $venueB = Venue::factory()->create();
    syncPrimaryAddressForTest($venueB, [
        ...$geo['address'],
        'area_assignments' => [
            'administrative_district' => (string) $district->getKey(),
            'administrative_subdivision' => (string) $subdistrictB->getKey(),
        ],
    ]);

    $districtMatch = Event::factory()->for($venueA)->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now()->subMinute(),
    ]);

    $subdistrictNonMatch = Event::factory()->for($venueB)->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now()->subMinute(),
    ]);

    $districtResponse = $this->getJson('/api/v1/events?filter[area_assignments][administrative_district]='.$district->getKey());

    $districtResponse->assertOk();

    $districtEventIds = collect($districtResponse->json('data'))->pluck('id')->all();

    expect($districtEventIds)
        ->toContain($districtMatch->id)
        ->toContain($subdistrictNonMatch->id);

    $subdistrictResponse = $this->getJson('/api/v1/events?filter[area_assignments][administrative_subdivision]='.$subdistrictA->getKey());

    $subdistrictResponse->assertOk();

    $subdistrictEventIds = collect($subdistrictResponse->json('data'))->pluck('id')->all();

    expect($subdistrictEventIds)
        ->toContain($districtMatch->id)
        ->not()->toContain($subdistrictNonMatch->id);

    $combined = $this->getJson('/api/v1/events?'.http_build_query([
        'filter' => [
            'area_assignments' => [
                'administrative_district' => $district->getKey(),
                'administrative_subdivision' => $subdistrictA->getKey(),
            ],
        ],
    ]))->assertOk();

    expect(collect($combined->json('data'))->pluck('id')->all())
        ->toContain($districtMatch->id)
        ->not()->toContain($subdistrictNonMatch->id);
});

it('interprets starts_after filter in the user timezone', function () {
    $userTimezone = 'Asia/Kuala_Lumpur';
    $localFilterDate = now($userTimezone)->addDays(2)->toDateString();

    $includedStartUtc = Carbon::parse($localFilterDate.' 01:00:00', $userTimezone)->setTimezone('UTC');
    $excludedStartUtc = Carbon::parse($localFilterDate.' 23:30:00', $userTimezone)
        ->subDay()
        ->setTimezone('UTC');

    $included = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => $includedStartUtc,
    ]);

    $excluded = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => $excludedStartUtc,
    ]);

    $response = $this
        ->withHeader('X-Timezone', $userTimezone)
        ->getJson('/api/v1/events?filter[starts_after]='.$localFilterDate);

    $response->assertOk();

    $eventIds = collect($response->json('data'))->pluck('id')->all();

    expect($eventIds)
        ->toContain($included->id)
        ->not()->toContain($excluded->id);
});

it('filters events by starts_on_local_date in the user timezone', function () {
    $userTimezone = 'Asia/Kuala_Lumpur';
    $localFilterDate = now($userTimezone)->addDays(2)->toDateString();

    $includedStartUtc = Carbon::parse($localFilterDate.' 01:00:00', $userTimezone)->setTimezone('UTC');
    $excludedStartUtc = Carbon::parse($localFilterDate.' 23:30:00', $userTimezone)
        ->subDay()
        ->setTimezone('UTC');

    $included = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => $includedStartUtc,
    ]);

    $excluded = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => $excludedStartUtc,
    ]);

    $response = $this
        ->withHeader('X-Timezone', $userTimezone)
        ->getJson('/api/v1/events?filter[starts_on_local_date]='.$localFilterDate);

    $response->assertOk();

    $eventIds = collect($response->json('data'))->pluck('id')->all();

    expect($eventIds)
        ->toContain($included->id)
        ->not()->toContain($excluded->id);
});

it('filters events by exact starts_at timestamps', function () {
    $cutoff = Carbon::parse('2026-04-22 08:30:00', 'UTC');

    $before = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => $cutoff->copy()->subMinute(),
    ]);

    $atCutoff = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => $cutoff->copy(),
    ]);

    $after = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => $cutoff->copy()->addMinute(),
    ]);

    $afterResponse = $this->getJson('/api/v1/events?filter[starts_at_after]='.urlencode($cutoff->toIso8601String()));

    $afterResponse->assertOk();

    $afterEventIds = collect($afterResponse->json('data'))->pluck('id')->all();

    expect($afterEventIds)
        ->toContain($atCutoff->id)
        ->toContain($after->id)
        ->not()->toContain($before->id);

    $beforeResponse = $this->getJson('/api/v1/events?filter[starts_at_before]='.urlencode($cutoff->toIso8601String()));

    $beforeResponse->assertOk();

    $beforeEventIds = collect($beforeResponse->json('data'))->pluck('id')->all();

    expect($beforeEventIds)
        ->toContain($before->id)
        ->toContain($atCutoff->id)
        ->not()->toContain($after->id);
});

it('keeps raw utc event timestamps stable while localizing helper fields from request timezone context', function () {
    $startsAt = Carbon::create(2026, 4, 12, 0, 30, 0, 'UTC');
    $endsAt = Carbon::create(2026, 4, 12, 2, 0, 0, 'UTC');
    $expectedStartsAt = $startsAt->copy()->format('Y-m-d\TH:i:s.u\Z');
    $expectedEndsAt = $endsAt->copy()->format('Y-m-d\TH:i:s.u\Z');
    $expectedUtcStartsAtLocal = $startsAt->copy()->timezone('UTC')->format(DATE_ATOM);
    $expectedMytStartsAtLocal = $startsAt->copy()->timezone('Asia/Kuala_Lumpur')->format(DATE_ATOM);
    $expectedUtcStartsOnLocalDate = $startsAt->copy()->timezone('UTC')->format('Y-m-d');
    $expectedMytStartsOnLocalDate = $startsAt->copy()->timezone('Asia/Kuala_Lumpur')->format('Y-m-d');
    $expectedUtcEndsAtLocal = $endsAt->copy()->timezone('UTC')->format(DATE_ATOM);
    $expectedMytEndsAtLocal = $endsAt->copy()->timezone('Asia/Kuala_Lumpur')->format(DATE_ATOM);

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'timing_mode' => TimingMode::Absolute,
        'starts_at' => $startsAt,
        'ends_at' => $endsAt,
        'timezone' => 'Asia/Kuala_Lumpur',
    ]);

    $utcResponse = $this->withHeader('X-Timezone', 'UTC')
        ->getJson('/api/v1/events?sort=starts_at')
        ->assertOk();

    $mytResponse = $this->withHeader('X-Timezone', 'Asia/Kuala_Lumpur')
        ->getJson('/api/v1/events?sort=starts_at')
        ->assertOk();

    $utcEvent = collect($utcResponse->json('data'))->firstWhere('id', (string) $event->getKey());
    $mytEvent = collect($mytResponse->json('data'))->firstWhere('id', (string) $event->getKey());

    expect($utcEvent)->toBeArray()
        ->and($mytEvent)->toBeArray()
        ->and($utcEvent['starts_at'])->toBe($expectedStartsAt)
        ->and($mytEvent['starts_at'])->toBe($expectedStartsAt)
        ->and($utcEvent['starts_at_local'])->toBe($expectedUtcStartsAtLocal)
        ->and($mytEvent['starts_at_local'])->toBe($expectedMytStartsAtLocal)
        ->and($utcEvent['starts_on_local_date'])->toBe($expectedUtcStartsOnLocalDate)
        ->and($mytEvent['starts_on_local_date'])->toBe($expectedMytStartsOnLocalDate)
        ->and($utcEvent['ends_at'])->toBe($expectedEndsAt)
        ->and($mytEvent['ends_at'])->toBe($expectedEndsAt)
        ->and($utcEvent['ends_at_local'])->toBe($expectedUtcEndsAtLocal)
        ->and($mytEvent['ends_at_local'])->toBe($expectedMytEndsAtLocal)
        ->and($utcEvent['timing_display'])->toBe($startsAt->copy()->timezone('UTC')->format('g:i A'))
        ->and($mytEvent['timing_display'])->toBe($startsAt->copy()->timezone('Asia/Kuala_Lumpur')->format('g:i A'))
        ->and($utcEvent['end_time_display'])->toBe($endsAt->copy()->timezone('UTC')->format('h:i A'))
        ->and($mytEvent['end_time_display'])->toBe($endsAt->copy()->timezone('Asia/Kuala_Lumpur')->format('h:i A'))
        ->and($utcEvent['timing_display'])->not->toBe($mytEvent['timing_display'])
        ->and($utcEvent['end_time_display'])->not->toBe($mytEvent['end_time_display']);
});

it('filters events by prayer_time keyword', function () {
    $maghribEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'timing_mode' => 'prayer_relative',
        'prayer_reference' => 'maghrib',
        'prayer_display_text' => 'Selepas Maghrib',
        'starts_at' => now()->addDays(2),
    ]);

    $subuhEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'timing_mode' => 'prayer_relative',
        'prayer_reference' => 'fajr',
        'prayer_display_text' => 'Selepas Subuh',
        'starts_at' => now()->addDays(2),
    ]);

    $response = $this->getJson('/api/v1/events?filter[prayer_time]=Selepas+Maghrib');

    $response->assertOk();

    $eventIds = collect($response->json('data'))->pluck('id')->all();

    expect($eventIds)
        ->toContain($maghribEvent->id)
        ->not()->toContain($subuhEvent->id);
});

it('filters events by grouped prayer buckets for before and after prayer labels', function (string $group, PrayerReference $reference, string $beforeLabel, string $afterLabel) {
    $otherPrayerReference = $reference === PrayerReference::Maghrib
        ? PrayerReference::Asr
        : PrayerReference::Maghrib;
    $otherPrayerLabel = $otherPrayerReference === PrayerReference::Asr
        ? 'Selepas Asar'
        : 'Selepas Maghrib';

    $beforeEvent = Event::factory()->create([
        'title' => "{$beforeLabel} Match",
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(2),
        'timing_mode' => TimingMode::PrayerRelative,
        'prayer_reference' => $reference,
        'prayer_display_text' => $beforeLabel,
    ]);

    $afterEvent = Event::factory()->create([
        'title' => "{$afterLabel} Match",
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(3),
        'timing_mode' => TimingMode::PrayerRelative,
        'prayer_reference' => $reference,
        'prayer_display_text' => $afterLabel,
    ]);

    $otherPrayerEvent = Event::factory()->create([
        'title' => 'Other Prayer Event',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(4),
        'timing_mode' => TimingMode::PrayerRelative,
        'prayer_reference' => $otherPrayerReference,
        'prayer_display_text' => $otherPrayerLabel,
    ]);

    $response = $this->getJson('/api/v1/events?filter[prayer_time]='.$group);

    $response->assertOk();

    $eventIds = collect($response->json('data'))->pluck('id')->all();

    expect($eventIds)
        ->toContain($beforeEvent->id)
        ->toContain($afterEvent->id)
        ->not()->toContain($otherPrayerEvent->id);
})->with([
    'subuh' => ['subuh', PrayerReference::Fajr, 'Sebelum Subuh', 'Selepas Subuh'],
    'jumaat' => ['jumaat', PrayerReference::FridayPrayer, 'Sebelum Jumaat', 'Selepas Jumaat'],
    'zuhur' => ['zuhur', PrayerReference::Dhuhr, 'Sebelum Zuhur', 'Selepas Zuhur'],
    'asar' => ['asar', PrayerReference::Asr, 'Sebelum Asar', 'Selepas Asar'],
    'maghrib' => ['maghrib', PrayerReference::Maghrib, 'Sebelum Maghrib', 'Selepas Maghrib'],
    'isya' => ['isya', PrayerReference::Isha, 'Sebelum Isyak', 'Selepas Isyak'],
]);

it('filters events by the dhuha group using morning events while excluding subuh and jumaat or zuhur buckets', function () {
    $absoluteMorningEvent = Event::factory()->create([
        'title' => 'Kuliah Dhuha Pagi',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'timezone' => 'Asia/Kuala_Lumpur',
        'starts_at' => Carbon::parse('2026-04-20 09:15:00', 'Asia/Kuala_Lumpur')->utc(),
        'timing_mode' => TimingMode::Absolute,
        'prayer_reference' => null,
        'prayer_display_text' => null,
    ]);

    $relativeDhuhaEvent = Event::factory()->create([
        'title' => 'Kuliah Dhuha Khas',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(3),
        'timing_mode' => TimingMode::PrayerRelative,
        'prayer_reference' => null,
        'prayer_display_text' => 'Majlis Dhuha',
    ]);

    $subuhEvent = Event::factory()->create([
        'title' => 'Kuliah Selepas Subuh',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(2),
        'timing_mode' => TimingMode::PrayerRelative,
        'prayer_reference' => PrayerReference::Fajr,
        'prayer_display_text' => 'Selepas Subuh',
    ]);

    $jumaatEvent = Event::factory()->create([
        'title' => 'Forum Sebelum Jumaat',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(2),
        'timing_mode' => TimingMode::PrayerRelative,
        'prayer_reference' => PrayerReference::FridayPrayer,
        'prayer_display_text' => 'Sebelum Jumaat',
    ]);

    $zuhurEvent = Event::factory()->create([
        'title' => 'Kuliah Selepas Zuhur',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(2),
        'timing_mode' => TimingMode::PrayerRelative,
        'prayer_reference' => PrayerReference::Dhuhr,
        'prayer_display_text' => 'Selepas Zuhur',
    ]);

    $response = $this
        ->withHeader('X-Timezone', 'Asia/Kuala_Lumpur')
        ->getJson('/api/v1/events?filter[prayer_time]=dhuha');

    $response->assertOk();

    $eventIds = collect($response->json('data'))->pluck('id')->all();

    expect($eventIds)
        ->toContain($absoluteMorningEvent->id)
        ->toContain($relativeDhuhaEvent->id)
        ->not()->toContain($subuhEvent->id)
        ->not()->toContain($jumaatEvent->id)
        ->not()->toContain($zuhurEvent->id);
});

it('filters events by key person roles and role-specific linked persons', function () {
    $imamPerson = Person::factory()->create(['status' => 'verified']);
    $moderatorPerson = Person::factory()->create(['status' => 'verified']);
    $personInChargePerson = Person::factory()->create([
        'name' => 'Ustaz API PIC',
        'status' => 'verified',
    ]);

    $imamEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $imamEvent->keyPeople()->create([
        'involveable_type' => 'person',
        'involveable_id' => $imamPerson->id,
        'role_code' => EventKeyPersonRole::Imam->value,
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $moderatedEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $moderatedEvent->keyPeople()->create([
        'involveable_type' => 'person',
        'involveable_id' => $moderatorPerson->id,
        'role_code' => EventKeyPersonRole::Moderator->value,
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $personInChargeEvent = Event::factory()->create([
        'title' => 'API Linked PIC Event',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $personInChargeEvent->keyPeople()->create([
        'involveable_type' => 'person',
        'involveable_id' => $personInChargePerson->id,
        'role_code' => EventKeyPersonRole::PersonInCharge->value,
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $freeTextPersonInChargeEvent = Event::factory()->create([
        'title' => 'API Free Text PIC Event',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $freeTextPersonInChargeEvent->keyPeople()->create([
        'role_code' => EventKeyPersonRole::PersonInCharge->value,
        'display_name' => 'Encik API Free Text PIC',
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $roleResponse = $this->getJson('/api/v1/events?filter[key_person_roles]=imam');

    $roleResponse->assertOk();

    $roleEventIds = collect($roleResponse->json('data'))->pluck('id')->all();

    expect($roleEventIds)
        ->toContain($imamEvent->id)
        ->not()->toContain($moderatedEvent->id);

    $personResponse = $this->getJson('/api/v1/events?filter[moderator_ids]='.$moderatorPerson->id);

    $personResponse->assertOk();

    $personEventIds = collect($personResponse->json('data'))->pluck('id')->all();

    expect($personEventIds)
        ->toContain($moderatedEvent->id)
        ->not()->toContain($imamEvent->id);

    $personInChargeResponse = $this->getJson('/api/v1/events?filter[person_in_charge_ids]='.$personInChargePerson->id);

    $personInChargeResponse->assertOk();

    $personInChargeEventIds = collect($personInChargeResponse->json('data'))->pluck('id')->all();

    expect($personInChargeEventIds)
        ->toContain($personInChargeEvent->id)
        ->not()->toContain($freeTextPersonInChargeEvent->id);

    $freeTextPersonInChargeResponse = $this->getJson('/api/v1/events?filter[person_in_charge_search]=Free%20Text%20PIC');

    $freeTextPersonInChargeResponse->assertOk();

    $freeTextPersonInChargeEventIds = collect($freeTextPersonInChargeResponse->json('data'))->pluck('id')->all();

    expect($freeTextPersonInChargeEventIds)
        ->toContain($freeTextPersonInChargeEvent->id)
        ->not()->toContain($personInChargeEvent->id)
        ->not()->toContain($moderatedEvent->id);
});

it('filters events by free-text person name across every role', function () {
    $speakerPerson = Person::factory()->create([
        'name' => 'Ustaz API Nama Sepadan',
        'status' => 'verified',
    ]);

    $speakerEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $speakerEvent->persons()->attach($speakerPerson);

    $bilalEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $bilalEvent->keyPeople()->create([
        'role_code' => EventKeyPersonRole::Bilal->value,
        'display_name' => 'Bilal API Nama Sepadan',
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $unrelatedEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $response = $this->getJson('/api/v1/events?filter[person_name_search]=Nama%20Sepadan');

    $response->assertOk();

    $eventIds = collect($response->json('data'))->pluck('id')->all();

    expect($eventIds)
        ->toContain($speakerEvent->id)
        ->toContain($bilalEvent->id)
        ->not()->toContain($unrelatedEvent->id);
});

it('includes reference study subtitle in the generic paginated events payload', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(3),
    ]);

    $bookReference = Reference::factory()->create([
        'title' => 'Al-Misbah Al-Munir',
        'type' => ReferenceType::Book->value,
        'status' => 'verified',
    ]);

    $event->references()->attach($bookReference->id);

    $response = $this->getJson('/api/v1/events?filter[institution_id]='.$event->institution_id.'&filter[status]=approved&include=persons&page=1&per_page=15&sort=starts_at');

    $response->assertOk()
        ->assertJsonPath('data.0.id', $event->id)
        ->assertJsonPath('data.0.reference_study_subtitle', 'Al-Misbah Al-Munir');
});

it('includes key person data in the event api response', function () {
    $imamPerson = Person::factory()->create(['status' => 'verified']);

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $event->keyPeople()->create([
        'involveable_type' => 'person',
        'involveable_id' => $imamPerson->id,
        'role_code' => EventKeyPersonRole::Imam->value,
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $response = $this->getJson('/api/v1/events/'.$event->id);

    $response->assertOk()
        ->assertJsonPath('data.key_people.0.role', EventKeyPersonRole::Imam->value)
        ->assertJsonPath('data.key_people.0.person.id', $imamPerson->id)
        ->assertJsonPath('meta.request_id', fn (string $requestId) => filled($requestId));
});

it('serializes event detail payloads with poster metadata and included persons', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        // Explicit start: the definition draws starts_at between now and
        // +2 months, which always lands after this fixed March end and
        // yields an invalid window the occurrence sync rejects.
        'starts_at' => Carbon::parse('2026-03-14 20:15:00', 'UTC'),
        'ends_at' => Carbon::parse('2026-03-14 22:15:00', 'UTC'),
    ]);

    $event->addMedia(fakeGeneratedImageUpload('event-poster.png', 1600, 900))
        ->toMediaCollection('poster');

    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $person->addMedia(fakeGeneratedImageUpload('person-avatar.png', 800, 800))
        ->toMediaCollection('avatar');

    $event->persons()->attach($person->id);

    $response = $this->withHeader('X-Timezone', 'UTC')
        ->getJson('/api/v1/events/'.$event->id.'?include=persons');

    $response->assertOk()
        ->assertJsonPath('data.id', $event->id)
        ->assertJsonPath('data.has_poster', true)
        ->assertJsonPath('data.persons.0.id', $person->id)
        ->assertJsonPath('data.persons.0.name', $person->name)
        ->assertJsonPath('data.persons.0.formatted_name', $person->formatted_name)
        ->assertJsonPath('data.persons.0.slug', $person->slug)
        ->assertJsonPath('data.persons.0.avatar_url', $person->public_avatar_url);

    $payload = $response->json('data');

    expect(data_get($payload, 'poster_url'))->toBeString()->not->toBe('')
        ->and(data_get($payload, 'card_image_url'))->toBeString()->not->toBe('')
        ->and(data_get($payload, 'end_time_display'))->toBe('10:15 PM')
        ->and(data_get($payload, 'persons.0'))->toBeArray()
        ->and(array_key_exists('pivot', data_get($payload, 'persons.0')))->toBeFalse();
});

it('serializes event detail payloads with a stable reference front cover url', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $reference = Reference::factory()->create([
        'status' => 'verified',
    ]);

    $reference->addMedia(fakeGeneratedImageUpload('reference-front-cover.png', 800, 1200))
        ->toMediaCollection('front_cover');

    $event->references()->attach($reference->id);

    $response = $this->getJson('/api/v1/events/'.$event->id);

    $response->assertOk()
        ->assertJsonPath('data.references.0.id', $reference->id)
        ->assertJsonPath('data.references.0.slug', $reference->slug)
        ->assertJsonPath('data.references.0.title', $reference->title)
        ->assertJsonPath('data.references.0.media.front_cover_url', fn (string $url) => filled($url))
        ->assertJsonPath('data.references.0.front_cover_url', fn (string $url) => filled($url))
        ->assertJsonPath('data.references.0.cover_url', fn (string $url) => filled($url))
        ->assertJsonPath('data.references.0.thumb_url', fn (string $url) => filled($url));
});

it('serializes included institution address display fields on event detail payloads', function () {
    $districtName = 'API Event District '.uniqid();
    $subdistrictName = 'API Event Subdistrict '.uniqid();
    $geo = createTestPackageGeography('Selangor', $districtName, $subdistrictName);
    $district = $geo['district'];
    $subdistrict = $geo['subdistrict'];
    $state = $geo['state'];

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($institution, [
        ...$geo['address'],
        'line1' => 'No. 12 Jalan Ilmu',
        'line2' => 'Blok B',
        'postcode' => '43000',
        'google_maps_url' => 'https://maps.google.com/?q=3.1390,101.6869',
        'waze_url' => 'https://waze.com/ul?ll=3.1390,101.6869',
        'latitude' => 3.139,
        'longitude' => 101.6869,
    ]);

    $event = Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now()->subMinute(),
    ]);

    $response = $this->getJson('/api/v1/events/'.$event->id.'?include=institution,institution.addresses');

    $response->assertOk()
        ->assertJsonPath('data.institution.id', $institution->id)
        ->assertJsonPath('data.institution.address_line', $subdistrict->name.', '.$district->name.', '.$state->name)
        ->assertJsonMissingPath('data.institution.street_address_line')
        ->assertJsonMissingPath('data.institution.locality_address_line')
        ->assertJsonMissingPath('data.institution.regional_address_line')
        ->assertJsonPath('data.institution.map_url', 'https://maps.google.com/?q=3.1390,101.6869')
        ->assertJsonPath('data.institution.map_lat', 3.139)
        ->assertJsonPath('data.institution.map_lng', 101.6869)
        ->assertJsonPath('data.institution.waze_url', 'https://waze.com/ul?ll=3.1390,101.6869');
});

it('returns active unlisted event detail payloads when the client already has the direct identifier', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Unlisted,
        'slug' => 'api-unlisted-event-detail',
    ]);

    $this->getJson('/api/v1/events/'.$event->getRouteKey())
        ->assertOk()
        ->assertJsonPath('data.id', $event->id)
        ->assertJsonPath('data.visibility', EventVisibility::Unlisted->value);
});

it('serializes event change notices and latest reachable replacement targets on event detail payloads', function () {
    $actor = User::factory()->create();
    $original = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'title' => 'API Change Surface Original',
        'slug' => 'api-change-surface-original',
    ]);
    $firstReplacement = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'title' => 'API Change Surface First Replacement',
        'slug' => 'api-change-surface-first-replacement',
    ]);
    $finalReplacement = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'title' => 'API Change Surface Final Replacement',
        'slug' => 'api-change-surface-final-replacement',
    ]);

    EventChangeAnnouncement::unguarded(function () use ($actor, $original, $firstReplacement, $finalReplacement): void {
        EventChangeAnnouncement::query()->create([
            'event_id' => $original->id,
            'replacement_event_id' => $firstReplacement->id,
            'created_by_type' => User::class,
            'created_by_id' => $actor->id,
            'update_type' => EventChangeType::ReplacementLinked,
            'severity' => EventChangeSeverity::High,
            'message' => 'Sila rujuk majlis pengganti pertama.',
            'metadata' => [
                'status' => 'published',
                'changed_fields' => [],
            ],

            'published_at' => Carbon::parse('2026-05-05 12:00:00', 'UTC'),
            'created_at' => Carbon::parse('2026-05-05 12:00:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-05 12:00:00', 'UTC'),
        ]);

        EventChangeAnnouncement::query()->create([
            'event_id' => $firstReplacement->id,
            'replacement_event_id' => $finalReplacement->id,
            'created_by_type' => User::class,
            'created_by_id' => $actor->id,
            'update_type' => EventChangeType::ReplacementLinked,
            'severity' => EventChangeSeverity::High,
            'message' => 'Majlis pengganti pertama diganti pula.',
            'metadata' => [
                'status' => 'published',
                'changed_fields' => [],
            ],

            'published_at' => Carbon::parse('2026-05-05 12:05:00', 'UTC'),
            'created_at' => Carbon::parse('2026-05-05 12:05:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-05 12:05:00', 'UTC'),
        ]);

        EventChangeAnnouncement::query()->create([
            'event_id' => $original->id,
            'created_by_type' => User::class,
            'created_by_id' => $actor->id,
            'update_type' => EventChangeType::Other,
            'severity' => EventChangeSeverity::Info,
            'message' => 'Nota terkini untuk pautan lama.',
            'metadata' => [
                'status' => 'published',
                'changed_fields' => ['title'],
            ],

            'published_at' => Carbon::parse('2026-05-05 12:10:00', 'UTC'),
            'created_at' => Carbon::parse('2026-05-05 12:10:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-05 12:10:00', 'UTC'),
        ]);
    });

    $finalReplacement->update([
        'visibility' => EventVisibility::Private,
    ]);

    $response = $this->getJson('/api/v1/events/'.$original->getRouteKey());

    $response->assertOk()
        ->assertJsonPath('data.active_change_notice.type', EventChangeType::Other->value)
        ->assertJsonPath('data.active_change_notice.public_message', 'Nota terkini untuk pautan lama.')
        ->assertJsonPath('data.active_change_notice.replacement_event', null)
        ->assertJsonPath('data.replacement_event.id', $firstReplacement->id)
        ->assertJsonPath('data.replacement_event.route_key', $firstReplacement->getRouteKey())
        ->assertJsonPath('data.replacement_event.slug', $firstReplacement->slug)
        ->assertJsonCount(2, 'data.change_announcements')
        ->assertJsonPath('data.change_announcements.0.type', EventChangeType::Other->value)
        ->assertJsonPath('data.change_announcements.1.type', EventChangeType::ReplacementLinked->value)
        ->assertJsonPath('data.change_announcements.1.replacement_event.id', $firstReplacement->id)
        ->assertJsonPath('data.change_announcements.1.replacement_event.slug', $firstReplacement->slug)
        ->assertJsonMissingPath('data.latest_published_change_announcement')
        ->assertJsonMissingPath('data.latest_published_replacement_announcement')
        ->assertJsonMissingPath('data.published_change_announcements');

    expect($response->json('data.replacement_event.id'))->not->toBe($finalReplacement->id)
        ->and($response->json('data.change_announcements.1.replacement_event.id'))->not->toBe($finalReplacement->id);
});
