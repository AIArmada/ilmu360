<?php

use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use App\Features\Events\Api\PublicScheduleSlug;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->venue = Venue::factory()->create(['name' => 'Dewan Al-Ikhlas Test']);

    $geo = createTestPackageGeography('Selangor', 'Petaling', 'Subang Jaya');
    syncPrimaryAddressForTest($this->venue, [
        ...$geo['address'],
        'line1' => 'Jalan USJ 1/1, Subang Jaya',
        'postcode' => '47600',
        'city' => 'Subang Jaya',
        'state' => 'Selangor',
        'google_maps_url' => 'https://maps.google.com/?q=3.1,101.6',
        'latitude' => 3.1,
        'longitude' => 101.6,
    ]);

    $this->event = Event::factory()->create([
        'title' => 'Tadabbur Muamalat Test',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
        'default_venue_id' => $this->venue->getKey(),
    ]);

    $this->occurrence = $this->event->occurrences()->firstOrFail();
    $this->occurrence->update([
        'title' => 'Siri Khas Muamalat',
        'status' => 'published',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    EventLocation::query()->create([
        'event_id' => $this->event->getKey(),
        'location_role' => 'primary',
        'venue_id' => $this->venue->getKey(),
        'visibility' => 'public',
        'status' => 'published',
    ]);
});

it('renders the occurrence page with a bounded enriched query budget', function (): void {
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))
        ->assertOk()
        ->assertSee('Siri Khas Muamalat')
        ->assertSee('Tadabbur Muamalat Test')
        ->assertSee('Dewan Al-Ikhlas Test')
        // Ruled MY block: street (mukim rides in the street line),
        // postcode joined with the daerah partner, daerah + state.
        ->assertSee('Jalan USJ 1/1, Subang Jaya')
        ->assertSee('47600, Petaling')
        ->assertSee('Petaling, Selangor')
        // The redesigned location card embeds the map and offers turn-by-turn
        // navigation instead of the old "Buka Peta" link.
        ->assertSee('output=embed', false)
        ->assertSee('Navigasi ke sini');

    // Enriched child view: event identity + shared public info + selected leaf
    // commerce. Siblings must not widen the budget (see N+1 guard below).
    expect($queries)->toBeLessThanOrEqual(56);
});

it('keeps the occurrence budget stable when sibling dates grow', function (): void {
    foreach (['Siri Kedua', 'Siri Ketiga', 'Siri Keempat', 'Siri Kelima'] as $index => $title) {
        // EventOccurrence is vendor-owned without mass-assignable sort_order;
        // staggered starts_at keeps sibling ordering deterministic.
        $extra = $this->event->occurrences()->create([
            'title' => $title,
            'slug' => 'siri-'.$index.'-'.Str::uuid(),
            'status' => 'published',
            'visibility' => 'public',
            'starts_at' => now()->addDays(3 + $index),
        ]);

        app(CreateEventSessionAction::class)->handle($extra, [
            'title' => 'Sesi '.$title,
            'slug' => 'sesi-'.$index.'-'.Str::uuid(),
            'starts_at' => now()->addDays(3 + $index)->addHour(),
            'status' => 'published',
            'visibility' => 'public',
        ]);
    }

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))->assertOk();

    expect($queries)->toBeLessThanOrEqual(56);
});

it('lists only sibling dates in the related majlis section', function (): void {
    $sibling = $this->event->occurrences()->create([
        'title' => 'Siri Kedua Saudara',
        'slug' => 'siri-kedua-saudara',
        'status' => 'published',
        'visibility' => 'public',
        'starts_at' => now()->addDays(4),
    ]);

    $term = submitEventTerm('domain');
    $classification = [
        'event_taxonomy_id' => $term->event_taxonomy_id,
        'event_term_id' => $term->getKey(),
        'taxonomy_code' => 'domain',
    ];
    $this->event->classifications()->create($classification);

    $unrelated = Event::factory()->create([
        'title' => 'Majlis Bukan Saudara',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(6),
    ]);
    $unrelated->classifications()->create($classification);

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))
        ->assertOk()
        ->assertSee('Majlis lain yang berkaitan')
        ->assertSee('Lihat Semua')
        ->assertDontSee('Teruskan')
        ->assertSee('data-testid="event-card-date-badge"', false)
        ->assertSee('Siri Kedua Saudara')
        ->assertSee(route('events.occurrence', [
            'event' => $this->event,
            'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $sibling->slug, title: $sibling->title, id: (string) $sibling->getKey()),
        ]), false)
        ->assertDontSee('Majlis Bukan Saudara');
});

it('omits the related majlis section when the event has no sibling dates', function (): void {
    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))
        ->assertOk()
        ->assertDontSee('Majlis lain yang berkaitan');
});

it('shows shared parent info on the occurrence page', function (): void {
    $speaker = Person::factory()->create(['name' => 'Ustaz Induk Kongsi', 'status' => 'verified']);
    $this->event->persons()->attach($speaker->getKey(), [
        'role_code' => 'speaker',
        'status' => 'active',
        'visibility' => 'public',
    ]);

    $reference = Reference::factory()->create(['title' => 'Kitab Rujukan Induk']);
    $this->event->references()->attach($reference->getKey(), ['visibility' => 'public']);

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))
        ->assertOk()
        ->assertSee('Ustaz Induk Kongsi')
        ->assertSee($speaker->default_portrait_url, false)
        ->assertSee('Kitab Rujukan Induk');
});

it('hides private parent records from the occurrence page', function (): void {
    $speaker = Person::factory()->create(['name' => 'Ustaz Sulit Peribadi', 'status' => 'verified']);
    $this->event->persons()->attach($speaker->getKey(), [
        'role_code' => 'speaker',
        'status' => 'active',
        'visibility' => 'private',
    ]);

    $reference = Reference::factory()->create(['title' => 'Kitab Sulit Peribadi']);
    $this->event->references()->attach($reference->getKey(), ['visibility' => 'private']);

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))
        ->assertOk()
        ->assertDontSee('Ustaz Sulit Peribadi')
        ->assertDontSee('Kitab Sulit Peribadi');
});

it('shows classifications even without a parent description', function (): void {
    $this->event->update(['description' => null, 'summary' => null]);

    $term = submitEventTerm('domain');
    $term->update(['name' => 'Akidah Ujian Klasifikasi']);

    $this->event->classifications()->create([
        'event_taxonomy_id' => $term->event_taxonomy_id,
        'event_term_id' => $term->getKey(),
        'taxonomy_code' => 'domain',
    ]);

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))
        ->assertOk()
        ->assertSee('Akidah Ujian Klasifikasi');
});

it('shows the muslim-only audience marker on the occurrence page', function (): void {
    $this->event->is_muslim_only = true;
    app(App\Features\Events\Actions\Authoring\SyncPendingEventProjectionsAction::class)->handle($this->event);

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))
        ->assertOk()
        ->assertSee('Muslim');
});

it('shows shared key people beyond speakers on the occurrence page', function (): void {
    EventKeyPerson::query()->create([
        'event_id' => $this->event->getKey(),
        'role_code' => 'moderator',
        'display_name' => 'Moderator Jemputan Kongsi',
        'visibility' => 'public',
    ]);

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))
        ->assertOk()
        ->assertSee('Peranan')
        ->assertSee('Moderator Jemputan Kongsi');
});

it('hides the onsite location section for online-only events', function (): void {
    $this->event->update(['delivery_mode' => 'online', 'default_venue_id' => null]);
    EventLocation::query()->where('event_id', $this->event->getKey())->delete();

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))
        ->assertOk()
        ->assertDontSee('output=embed', false)
        ->assertDontSee('Navigasi ke sini')
        ->assertDontSee('Dewan Al-Ikhlas Test');
});

it('returns 404 for an unknown occurrence slug', function (): void {
    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => 'no-such-occurrence',
    ]))->assertNotFound();
});

it('rejects an unreachable parent before loading registration aggregates even when its occurrence is public', function (array $attributes): void {
    Event::query()->whereKey($this->event->getKey())->update($attributes);

    $registrationTable = (new EventRegistration)->getTable();
    $aggregateQueries = 0;
    DB::listen(function (Illuminate\Database\Events\QueryExecuted $query) use ($registrationTable, &$aggregateQueries): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, $registrationTable) && (str_contains($sql, 'count(') || str_contains($sql, 'sum('))) {
            $aggregateQueries++;
        }
    });

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(
            slug: (string) $this->occurrence->slug,
            title: $this->occurrence->title,
            id: (string) $this->occurrence->getKey(),
        ),
    ]))->assertNotFound();

    expect($aggregateQueries)->toBe(0);
})->with([
    'private' => [['visibility' => 'private']],
    'unpublished' => [['published_at' => null]],
    'draft' => [['status' => 'draft']],
]);

it('returns 404 for a non-public occurrence', function (): void {
    $this->occurrence->update(['status' => 'draft']);

    /** @var EventOccurrence $occurrence */
    $occurrence = $this->occurrence->fresh();

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(
            slug: (string) $occurrence->slug,
            title: $occurrence->title,
            id: (string) $occurrence->getKey(),
        ),
    ]))->assertNotFound();
});

it('renders the session page with a bounded enriched query budget', function (): void {
    $session = app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Sesi Soal Jawab',
        'slug' => 'sesi-soal-jawab',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    $this->get(route('events.session', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
        'sessionSlug' => PublicScheduleSlug::session(slug: (string) $session->slug, title: $session->title, id: (string) $session->getKey()),
    ]))
        ->assertOk()
        ->assertSee('Sesi Soal Jawab');

    // Session leaf plus parent date and event commerce, bounded.
    expect($queries)->toBeLessThan(65);
});

it('keeps an explicitly open-ended session open-ended', function (): void {
    $session = app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Sesi Halaqah Terbuka',
        'slug' => 'sesi-halaqah-terbuka',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => null,
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $this->get(route('events.session', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
        'sessionSlug' => PublicScheduleSlug::session(slug: (string) $session->slug, title: $session->title, id: (string) $session->getKey()),
    ]))
        ->assertOk()
        ->assertSee('Sesi Halaqah Terbuka')
        ->assertSee('Masa tamat tidak ditetapkan');
});

it('never exposes nonpublic venue space names on public occurrence and session pages', function (): void {
    $space = VenueSpace::factory()->create([
        'venue_id' => $this->venue->getKey(),
        'name' => 'Ruang Rahsia',
        'visibility' => 'private',
        'status' => 'active',
    ]);
    EventLocation::query()->create([
        'event_id' => $this->event->getKey(),
        'event_occurrence_id' => $this->occurrence->getKey(),
        'location_role' => 'primary',
        'venue_id' => $this->venue->getKey(),
        'venue_space_id' => $space->getKey(),
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 0,
    ]);
    $session = app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Sesi Ruang Tertutup',
        'slug' => 'sesi-ruang-tertutup',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    EventLocation::query()->create([
        'event_id' => $this->event->getKey(),
        'event_occurrence_id' => $this->occurrence->getKey(),
        'event_session_id' => $session->getKey(),
        'location_role' => 'primary',
        'venue_id' => $this->venue->getKey(),
        'venue_space_id' => $space->getKey(),
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 0,
    ]);

    $occurrenceSlug = PublicScheduleSlug::occurrence(
        slug: (string) $this->occurrence->slug,
        title: (string) $this->occurrence->title,
        id: (string) $this->occurrence->getKey(),
    );

    $this->get(route('events.occurrence', ['event' => $this->event, 'occurrenceSlug' => $occurrenceSlug]))
        ->assertOk()
        ->assertSee('Dewan Al-Ikhlas Test')
        ->assertDontSee('Ruang Rahsia');

    $this->get(route('events.session', [
        'event' => $this->event,
        'occurrenceSlug' => $occurrenceSlug,
        'sessionSlug' => PublicScheduleSlug::session(
            slug: (string) $session->slug,
            title: (string) $session->title,
            id: (string) $session->getKey(),
        ),
    ]))
        ->assertOk()
        ->assertSee('Dewan Al-Ikhlas Test')
        ->assertDontSee('Ruang Rahsia');
});

it('closes session booking when its parent occurrence is closed', function (string $status): void {
    $session = app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Published Session Under Closed Date',
        'slug' => 'published-session-under-closed-date',
        'starts_at' => now()->addDays(2)->addMinutes(15),
        'ends_at' => now()->addDays(2)->addMinutes(45),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $ticket = $session->ticketTypes()->create([
        'name' => 'Closed Parent Session Ticket',
        'code' => 'CLOSED-PARENT-SESSION',
        'access_type' => 'general',
        'price' => 0,
        'currency' => 'MYR',
        'status' => 'active',
        'visibility' => 'public',
    ]);
    $this->occurrence->update(['status' => $status]);

    $this->get(route('events.session', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
        'sessionSlug' => PublicScheduleSlug::session(slug: (string) $session->slug, title: $session->title, id: (string) $session->getKey()),
    ]))
        ->assertOk()
        ->assertSee('Closed Parent Session Ticket')
        ->assertDontSee('href="'.route('events.checkout', [
            'event' => $this->event,
            'ticket' => $ticket->getKey(),
        ]).'"', false)
        ->assertSee(__('Pendaftaran ditutup kerana status program.'));
})->with(['cancelled', 'completed']);

it('renders canonical occurrence links when its stored slug is absent', function (?string $slug): void {
    $this->occurrence->update(['slug' => $slug]);

    $session = app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Session With Fallback Parent Slug',
        'slug' => 'session-with-fallback-parent-slug',
        'starts_at' => now()->addDays(2)->addMinutes(15),
        'ends_at' => now()->addDays(2)->addMinutes(45),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $parameters = [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ];
    $occurrenceUrl = route('events.occurrence', $parameters);

    $response = $this->get(route('events.session', [
        ...$parameters,
        'sessionSlug' => PublicScheduleSlug::session(slug: (string) $session->slug, title: $session->title, id: (string) $session->getKey()),
    ]));

    $response
        ->assertOk()
        ->assertSee('Session With Fallback Parent Slug')
        ->assertSee('href="'.$occurrenceUrl.'"', false);

    expect(substr_count(
        (string) $response->getContent(),
        'href="'.$occurrenceUrl.'"',
    ))->toBe(3);

    $this->get($occurrenceUrl)->assertOk();
})->with([
    'null slug' => [null],
    'empty slug' => [''],
]);

it('derives the empty-slug route key from the title and primary key', function (): void {
    $id = '01J8Z3K4M5N6P7Q8R9S0T1U2V3';

    expect(PublicScheduleSlug::occurrence(
        slug: '',
        title: 'Malam @ Tadabbur Çekap',
        id: $id,
    ))->toBe('malam-at-tadabbur-cekap-01j8z3k4')
        ->and(PublicScheduleSlug::session(
            slug: '   ',
            title: 'Sesi Q&A',
            id: $id,
        ))->toBe('sesi-qa-01j8z3k4')
        ->and(PublicScheduleSlug::occurrence(
            slug: '',
            title: null,
            id: $id,
        ))->toBe('occurrence-01j8z3k4');
});

it('preserves event admission capacity on schedule child pages', function (string $page): void {
    $this->event->update([
        'pricing_mode' => 'free',
        'registration_mode' => 'required',
    ]);
    $this->event->accessPolicy()->delete();
    $this->event->accessPolicy()->create([
        'registration_required' => true,
        'ticket_required' => true,
        'capacity' => 5,
    ]);

    $ticket = $this->event->ticketTypes()->create([
        'name' => 'Full Event Admission Ticket',
        'code' => 'FULL-EVENT-ADMISSION',
        'access_type' => 'general',
        'price' => 0,
        'currency' => 'MYR',
        'status' => 'active',
        'visibility' => 'public',
    ]);

    foreach ([
        ['status' => 'confirmed', 'total_participants' => 3],
        ['status' => 'pending', 'total_participants' => 2],
        ['status' => 'rejected', 'total_participants' => 9],
    ] as $registration) {
        EventRegistration::factory()->create([
            'event_id' => $this->event->getKey(),
            'event_occurrence_id' => null,
            'event_session_id' => null,
            ...$registration,
        ]);
    }

    $parameters = [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ];

    if ($page === 'session') {
        $session = app(CreateEventSessionAction::class)->handle($this->occurrence, [
            'title' => 'Session With Full Event Admission',
            'slug' => 'session-with-full-event-admission',
            'starts_at' => now()->addDays(2)->addMinutes(15),
            'ends_at' => now()->addDays(2)->addMinutes(45),
            'status' => 'published',
            'visibility' => 'public',
        ]);
        $parameters['sessionSlug'] = PublicScheduleSlug::session(slug: (string) $session->slug, title: $session->title, id: (string) $session->getKey());
    }

    $this->get(route('events.'.$page, $parameters))
        ->assertOk()
        ->assertSee('Full Event Admission Ticket')
        ->assertSee('5 / 5')
        ->assertSee(__('Tempat penuh buat masa ini.'))
        ->assertDontSee('href="'.route('events.checkout', [
            'event' => $this->event,
            'ticket' => $ticket->getKey(),
        ]).'"', false);
})->with(['occurrence', 'session']);

it('keeps hidden session records out of public date fallbacks', function (
    string $page,
    string $hiddenStatus,
    string $hiddenVisibility,
): void {
    $selected = app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Selected Public Session',
        'slug' => 'selected-public-session',
        'starts_at' => now()->addDays(2)->addMinutes(15),
        'ends_at' => now()->addDays(2)->addMinutes(45),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $hidden = app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Hidden Session',
        'slug' => 'hidden-session',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => $hiddenStatus,
        'visibility' => $hiddenVisibility,
    ]);

    $addRows = function (
        EventOccurrence|EventSession $scope,
        string $label,
        int $capacity,
    ): void {
        $attributes = [
            'event_id' => $this->event->getKey(),
            'event_occurrence_id' => $this->occurrence->getKey(),
            'event_session_id' => $scope instanceof EventSession
                ? $scope->getKey()
                : null,
        ];
        $scope->involvements()->create([
            ...$attributes,
            'display_name' => $label.' Person',
            'role_code' => 'speaker',
            'status' => 'active',
            'visibility' => 'public',
        ]);
        $scope->references()->create([
            ...$attributes,
            'referenceable_type' => null,
            'referenceable_id' => null,
            'reference_type' => 'book',
            'title' => $label.' Reference',
            'citation' => $label.' Citation',
            'visibility' => 'public',
        ]);
        $scope->links()->create([
            ...$attributes,
            'link_type' => 'external',
            'label' => $label.' Link',
            'url' => 'https://example.com/'.strtolower($label).'-link',
            'visibility' => 'public',
        ]);
        $scope->materials()->create([
            ...$attributes,
            'material_type' => 'document',
            'usage_type' => 'handout',
            'title' => $label.' Material',
            'url' => 'https://example.com/'.strtolower($label).'-material',
            'visibility' => 'public',
        ]);
        $scope->accessPolicies()->create([
            ...$attributes,
            'registration_required' => true,
            'capacity' => $capacity,
            'notes' => $label.' Policy',
        ]);
    };

    $addRows($hidden, 'Hidden', 0);
    $addRows($this->occurrence, 'Date', 20);
    $addRows($selected, 'Selected', 30);

    $hiddenVenue = Venue::factory()->create(['name' => 'Hidden Session Venue']);
    $hidden->locations()->create([
        'event_id' => $this->event->getKey(),
        'event_occurrence_id' => $this->occurrence->getKey(),
        'event_session_id' => $hidden->getKey(),
        'location_role' => 'primary',
        'venue_id' => $hiddenVenue->getKey(),
        'label' => 'Hidden Session Location',
        'status' => 'active',
        'visibility' => 'public',
    ]);

    $parameters = [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ];
    if ($page === 'session') {
        $parameters['sessionSlug'] = PublicScheduleSlug::session(slug: (string) $selected->slug, title: $selected->title, id: (string) $selected->getKey());
    }

    $response = $this->get(route('events.'.$page, $parameters));
    $response
        ->assertOk()
        ->assertSee('Date Reference')
        ->assertSee('Date Link')
        ->assertSee('Date Material')
        ->assertSee('0 / 20')
        ->assertSee('Dewan Al-Ikhlas Test')
        ->assertDontSee('Hidden Person')
        ->assertDontSee('Hidden Reference')
        ->assertDontSee('Hidden Citation')
        ->assertDontSee('Hidden Link')
        ->assertDontSee('Hidden Material')
        ->assertDontSee('Hidden Policy')
        ->assertDontSee('Hidden Session Venue')
        ->assertDontSee('Hidden Session Location');

    if ($page === 'session') {
        $response
            ->assertSee('Selected Person')
            ->assertSee('Selected Reference')
            ->assertSee('Selected Link')
            ->assertSee('Selected Material')
            ->assertSee('Selected Policy');
    } else {
        $response->assertSee('Date Person')->assertSee('Date Policy');
    }

    $this->get(route('events.show', $this->event))
        ->assertOk()
        ->assertDontSee('Hidden Link')
        ->assertDontSee('Hidden Material')
        ->assertDontSee('Hidden Policy')
        ->assertDontSee('Hidden Session Location');
})->with([
    'date, draft sibling' => ['occurrence', 'draft', 'public'],
    'date, private sibling' => ['occurrence', 'published', 'private'],
    'session, draft sibling' => ['session', 'draft', 'public'],
    'session, private sibling' => ['session', 'published', 'private'],
]);

it('does not substitute the parent address for an addressless scoped venue', function (
    string $page,
): void {
    $venue = Venue::factory()->create(['name' => 'Addressless Scoped Venue']);
    $venue->addresses()->detach();

    $scope = $this->occurrence;
    $parameters = [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ];

    if ($page === 'session') {
        $scope = app(CreateEventSessionAction::class)->handle($this->occurrence, [
            'title' => 'Addressless Venue Session',
            'slug' => 'addressless-venue-session',
            'starts_at' => now()->addDays(2)->addMinutes(15),
            'ends_at' => now()->addDays(2)->addMinutes(45),
            'status' => 'published',
            'visibility' => 'public',
        ]);
        $parameters['sessionSlug'] = PublicScheduleSlug::session(slug: (string) $scope->slug, title: $scope->title, id: (string) $scope->getKey());
    }

    $scope->locations()->create([
        'event_id' => $this->event->getKey(),
        'event_occurrence_id' => $this->occurrence->getKey(),
        'event_session_id' => $scope instanceof EventSession
            ? $scope->getKey()
            : null,
        'location_role' => 'primary',
        'venue_id' => $venue->getKey(),
        'status' => 'active',
        'visibility' => 'public',
    ]);

    $response = $this->get(route('events.'.$page, $parameters))
        ->assertOk()
        ->assertSee('Addressless Scoped Venue')
        ->assertDontSee('Addressless+Scoped+Venue%2C+Addressless+Scoped+Venue', false)
        ->assertDontSee('Subang Jaya')
        ->assertDontSee('query=3.1%2C101.6', false);

    if ($page === 'session') {
        // The session page keeps the classic "Buka Peta" search link.
        $response
            ->assertSee('query=Addressless+Scoped+Venue', false)
            ->assertSee('Buka Peta');
    } else {
        // The occurrence page embeds the map and links turn-by-turn navigation;
        // both search the scoped venue name, never the parent address.
        $response
            ->assertSee('q=Addressless+Scoped+Venue', false)
            ->assertSee('destination=Addressless+Scoped+Venue', false)
            ->assertSee('Navigasi ke sini');
    }
})->with(['occurrence', 'session']);

it('keeps hidden session time expressions off the parent date display', function (): void {
    $hidden = app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Hidden Prayer Session',
        'slug' => 'hidden-prayer-session',
        'starts_at' => now()->addDays(2)->addHour(),
        'ends_at' => now()->addDays(2)->addHours(2),
        'status' => 'draft',
        'visibility' => 'public',
    ]);
    $hidden->timeExpressions()->create([
        'event_id' => $this->event->getKey(),
        'event_occurrence_id' => $this->occurrence->getKey(),
        'time_mode' => 'prayer_relative',
        'anchor_type' => 'prayer',
        'anchor_code' => 'maghrib',
        'display_label' => 'Hidden Session Prayer Label',
    ]);

    $this->get(route('events.show', $this->event))
        ->assertOk()
        ->assertDontSee('Hidden Session Prayer Label');
});

it('hides placeholder sessions without title or time from the occurrence page', function (): void {
    app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Sesi Lengkap Berjadual',
        'slug' => 'sesi-lengkap-berjadual',
        'starts_at' => now()->addDays(2)->addMinutes(15),
        'ends_at' => now()->addDays(2)->addMinutes(45),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    EventSession::query()->create([
        'event_id' => $this->event->getKey(),
        'event_occurrence_id' => $this->occurrence->getKey(),
        'title' => '',
        'slug' => 'placeholder-untitled',
        'starts_at' => now()->addDays(2)->addHour(),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    EventSession::query()->create([
        'event_id' => $this->event->getKey(),
        'event_occurrence_id' => $this->occurrence->getKey(),
        'title' => 'Sesi Tanpa Masa',
        'slug' => 'placeholder-timeless',
        'starts_at' => null,
        'status' => 'published',
        'visibility' => 'public',
    ]);

    $this->get(route('events.occurrence', [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ]))
        ->assertOk()
        ->assertSee('Sesi Lengkap Berjadual')
        ->assertSee('1 sesi')
        ->assertDontSee('2 sesi')
        ->assertDontSee('3 sesi')
        ->assertDontSee('Sesi Tanpa Masa');
});

it('keeps occurrence navigation and inherited session location aligned with the default venue over a conflicting event primary', function (): void {
    $other = Venue::factory()->create(['name' => 'Conflicting primary venue']);
    syncPrimaryAddressForTest($other, ['line1' => 'Conflicting address', 'latitude' => 4.2, 'longitude' => 103.2]);

    EventLocation::query()->where('event_id', $this->event->getKey())->whereNull('event_occurrence_id')->delete();
    EventLocation::query()->create([
        'event_id' => $this->event->getKey(),
        'location_role' => 'primary',
        'venue_id' => $other->getKey(),
        'visibility' => 'public',
        'status' => 'active',
    ]);

    EventLocation::query()->create([
        'event_id' => $this->event->getKey(),
        'event_occurrence_id' => $this->occurrence->getKey(),
        'location_role' => 'primary',
        'venue_id' => null,
        'label' => 'Non venue override',
        'visibility' => 'public',
        'status' => 'active',
    ]);

    $session = app(CreateEventSessionAction::class)->handle($this->occurrence, [
        'title' => 'Inherited venue session',
        'starts_at' => now()->addDays(2)->addMinutes(15),
        'ends_at' => now()->addDays(2)->addMinutes(45),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    $parameters = [
        'event' => $this->event,
        'occurrenceSlug' => PublicScheduleSlug::occurrence(slug: (string) $this->occurrence->slug, title: $this->occurrence->title, id: (string) $this->occurrence->getKey()),
    ];
    $this->get(route('events.occurrence', $parameters))->assertOk()
        ->assertSee('Dewan Al-Ikhlas Test')
        ->assertSee('destination=3.1%2C101.6', false)
        ->assertDontSee('destination=4.2%2C103.2', false);

    $parameters['sessionSlug'] = PublicScheduleSlug::session(slug: (string) $session->slug, title: $session->title, id: (string) $session->getKey());
    $this->get(route('events.session', $parameters))->assertOk()
        ->assertSee('Dewan Al-Ikhlas Test')
        ->assertSee('query=3.1%2C101.6', false)
        ->assertDontSee('query=4.2%2C103.2', false);
});
