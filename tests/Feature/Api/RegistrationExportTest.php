<?php

use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationItem;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use App\Features\Events\Api\RegistrationExportAccess;
use App\Features\Events\Models\Event;
use App\Features\Registration\Models\Registration;
use App\Features\Registration\Support\ParticipantIdentity;
use App\Models\User;
use App\Platform\Auditing\Models\Audit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

test('registration export streams csv and writes audit metadata', function () {
    $user = User::factory()->create();
    $attendee = User::factory()->create([
        'name' => 'Attendee User',
        'email' => 'attendee@example.com',
    ]);

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(7),
    ]);

    Registration::factory()
        ->forRegistrant($attendee)
        ->withPrimaryParticipant($attendee->name, $attendee->email, '0123456789')
        ->create([
            'event_id' => $event->id,
            'status' => 'confirmed',
        ]);

    Registration::factory()
        ->withPrimaryParticipant('Guest Registrant', 'guest@example.com', '0199988877')
        ->create([
            'event_id' => $event->id,
            'status' => 'confirmed',
        ]);

    Registration::factory()
        ->withPrimaryParticipant('Cancelled Registrant', 'cancelled@example.com', '0100000000')
        ->create([
            'event_id' => $event->id,
            'status' => 'cancelled',
        ]);

    Sanctum::actingAs($user);

    Gate::shouldReceive('denies')
        ->once()
        ->with('exportRegistrations', Mockery::type(Event::class))
        ->andReturnFalse();

    $response = $this->get(route('api.registrations.export', $event));

    $response->assertOk();

    expect((string) $response->headers->get('content-type'))->toStartWith('text/csv');

    $csv = $response->streamedContent();
    $lines = array_values(array_filter(explode("\n", trim((string) $csv))));
    $header = str_getcsv($lines[0] ?? '', escape: '\\');

    expect($header)->toBe(['Registration ID', 'Name', 'Email', 'Phone', 'Status', 'Registered At'])
        ->and($csv)->toContain('Attendee User')
        ->and($csv)->toContain('attendee@example.com')
        ->and($csv)->toContain('Guest Registrant')
        ->and($csv)->toContain('guest@example.com')
        ->and($csv)->not->toContain('Cancelled Registrant');

    $audit = Audit::query()
        ->where('event', 'export_registrations')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->auditable_id)->toBe($event->id)
        ->and($audit->auditable_type)->toBe(Event::class)
        ->and($audit->user_type)->toBe(User::class)
        ->and((string) $audit->user_id)->toBe((string) $user->id)
        ->and((int) data_get($audit->new_values, 'count'))->toBe(2);
});

test('registration export neutralizes spreadsheet formulas in attendee values', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(7),
    ]);

    Registration::factory()
        ->withPrimaryParticipant('=HYPERLINK("https://example.test")', 'attendee@example.com', '+60123456789')
        ->create([
            'event_id' => $event->id,
            'status' => 'confirmed',
        ]);

    Sanctum::actingAs($user);

    Gate::shouldReceive('denies')
        ->once()
        ->with('exportRegistrations', Mockery::type(Event::class))
        ->andReturnFalse();

    $csv = $this->get(route('api.registrations.export', $event))->streamedContent();

    expect($csv)->toContain("\"'=HYPERLINK(\"\"https://example.test\"\")\"");
});

test('registration export applies operational filters without exporting protected identity data', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'pricing_mode' => 'paid',
        'starts_at' => now()->addDays(7),
    ]);
    $occurrenceId = (string) Str::uuid();
    $sessionId = (string) Str::uuid();
    $ticket = TicketType::create([
        'ticketable_type' => Event::class,
        'ticketable_id' => $event->getKey(),
        'name' => 'Target Ticket',
        'code' => 'TARGET-'.Str::upper(Str::random(6)),
        'access_type' => 'general',
        'price' => 5000,
        'currency' => 'MYR',
        'status' => 'active',
        'visibility' => 'public',
    ]);

    $target = Registration::factory()
        ->withPrimaryParticipant('Filtered Target', 'target@example.test', '0123456789')
        ->create([
            'event_id' => $event->getKey(),
            'event_occurrence_id' => $occurrenceId,
            'event_session_id' => $sessionId,
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
    $target->participants()->firstOrFail()->forceFill([
        'metadata' => [
            'event_checkout' => [
                'agreement' => ['accepted_at' => now()->toIso8601String()],
            ],
        ],
    ])->save();
    EventRegistrationItem::create([
        'event_registration_id' => $target->getKey(),
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrenceId,
        'event_session_id' => $sessionId,
        'ticket_type_id' => $ticket->getKey(),
        'quantity' => 1,
        'unit_price' => 5000,
        'total_price' => 5000,
        'currency' => 'MYR',
        'status' => 'confirmed',
    ]);
    EventAttendance::create([
        'event_id' => $event->getKey(),
        'event_registration_id' => $target->getKey(),
        'event_registration_participant_id' => $target->participants()->firstOrFail()->getKey(),
        'attendance_type' => 'attended',
        'checked_in_at' => now(),
    ]);

    Registration::factory()
        ->withPrimaryParticipant('Excluded Target', 'excluded@example.test', '0199999999')
        ->create([
            'event_id' => $event->getKey(),
            'event_occurrence_id' => (string) Str::uuid(),
            'event_session_id' => (string) Str::uuid(),
            'status' => 'confirmed',
            'payment_status' => 'pending',
        ]);

    Sanctum::actingAs($user);

    Gate::shouldReceive('denies')
        ->once()
        ->with('exportRegistrations', Mockery::type(Event::class))
        ->andReturnFalse();

    $url = route('api.registrations.export', $event).'?'.http_build_query([
        'q' => 'Filtered Target',
        'status' => 'confirmed',
        'payment' => 'paid',
        'occurrence' => $occurrenceId,
        'session' => $sessionId,
        'ticket' => $ticket->getKey(),
        'attendance' => 'attended',
        'agreement' => 'accepted',
    ]);
    $response = $this->get($url);
    $response->assertOk();
    $csv = $response->streamedContent();

    expect($csv)->toContain('Filtered Target')
        ->and($csv)->not->toContain('Excluded Target')
        ->and($csv)->not->toContain('900101');
});

test('registration export treats percent signs in search terms literally', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(7),
    ]);

    Registration::factory()
        ->withPrimaryParticipant('Literal % Participant', 'literal-percent@example.test')
        ->create(['event_id' => $event->getKey(), 'status' => 'confirmed']);
    Registration::factory()
        ->withPrimaryParticipant('Ordinary Participant', 'ordinary@example.test')
        ->create(['event_id' => $event->getKey(), 'status' => 'confirmed']);

    Sanctum::actingAs($user);

    Gate::shouldReceive('denies')
        ->once()
        ->with('exportRegistrations', Mockery::type(Event::class))
        ->andReturnFalse();

    $response = $this->get(route('api.registrations.export', $event).'?q=%25');
    $response->assertOk();
    $csv = $response->streamedContent();

    expect($csv)->toContain('Literal % Participant')
        ->and($csv)->not->toContain('Ordinary Participant');
});

test('registration export does not treat a corrected absence as attended', function () {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(7),
    ]);
    $registration = Registration::factory()
        ->withPrimaryParticipant('Explicit Absence', 'absence@example.test')
        ->create(['event_id' => $event->getKey(), 'status' => 'confirmed']);

    EventAttendance::create([
        'event_id' => $event->getKey(),
        'event_registration_id' => $registration->getKey(),
        'event_registration_participant_id' => $registration->participants()->firstOrFail()->getKey(),
        'attendance_type' => 'did_not_attend',
        'checked_in_at' => now(),
    ]);

    Sanctum::actingAs($user);

    Gate::shouldReceive('denies')
        ->once()
        ->with('exportRegistrations', Mockery::type(Event::class))
        ->andReturnFalse();

    $csv = $this->get(route('api.registrations.export', $event).'?attendance=attended')->streamedContent();

    expect($csv)->not->toContain('Explicit Absence');
});

test('registration export preserves chronological order across batches with identical timestamps', function (): void {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(7),
    ]);
    $timestamp = now()->subDay()->startOfSecond();

    $registrations = Registration::factory()->count(201)->create([
        'event_id' => $event->getKey(),
        'status' => 'confirmed',
        'created_at' => $timestamp,
    ]);
    $earlier = Registration::factory()->create([
        'event_id' => $event->getKey(),
        'status' => 'confirmed',
        'created_at' => $timestamp->copy()->subDay(),
    ]);

    Sanctum::actingAs($user);

    Gate::shouldReceive('denies')
        ->once()
        ->with('exportRegistrations', Mockery::type(Event::class))
        ->andReturnFalse();

    $response = $this->get(route('api.registrations.export', $event));
    $response->assertOk();

    $lines = array_values(array_filter(explode("\n", trim($response->streamedContent()))));
    $ids = array_map(static fn (string $line): string => (string) str_getcsv($line, escape: '\\')[0], array_slice($lines, 1));

    expect($ids)->toBe([(string) $earlier->getKey(), ...$registrations->pluck('id')->sort()->values()->all()]);
});

test('registration export rejects malformed search and UUID filters before recording an export', function (array $filters, string $field): void {
    $user = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(7),
    ]);

    Sanctum::actingAs($user);

    Gate::shouldReceive('denies')
        ->once()
        ->with('exportRegistrations', Mockery::type(Event::class))
        ->andReturnFalse();

    $this->getJson(route('api.registrations.export', $event).'?'.http_build_query($filters))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(Audit::query()->where('event', 'export_registrations')->where('auditable_id', $event->getKey())->exists())->toBeFalse();
})->with([
    'search array' => [['q' => ['invalid']], 'q'],
    'occurrence' => [['occurrence' => 'invalid'], 'occurrence'],
    'session' => [['session' => 'invalid'], 'session'],
    'ticket' => [['ticket' => 'invalid'], 'ticket'],
    'nested occurrence' => [['occurrence' => [['invalid']]], 'occurrence'],
    'session array' => [['session' => ['9c64be5e-b10b-4cf2-91bc-fc5fe7146f0a']], 'session'],
    'ticket comma list' => [['ticket' => '9c64be5e-b10b-4cf2-91bc-fc5fe7146f0a,invalid'], 'ticket'],
    'overlong search' => [['q' => str_repeat('a', 256)], 'q'],
]);

it('rejects malformed export identifiers without querying a UUID column', function (): void {
    expect(app(RegistrationExportAccess::class)->resolve('invalid'))->toBeNull();
});

it('filters only canonical nonempty agreement timestamps and excludes search terms from audit URLs', function (): void {
    $user = User::factory()->create();
    $event = Event::factory()->create(['status' => 'approved', 'visibility' => 'public', 'starts_at' => now()->addDays(7)]);
    $metadata = [
        'Canonical' => ['event_checkout' => ['agreement' => ['accepted_at' => now()->toIso8601String()]]],
        'Unrelated' => ['other' => ['accepted_at' => now()->toIso8601String()]],
        'Null' => ['event_checkout' => ['agreement' => ['accepted_at' => null]]],
        'Empty' => ['event_checkout' => ['agreement' => ['accepted_at' => '']]],
        'Missing' => [],
    ];

    foreach ($metadata as $label => $value) {
        $registration = Registration::factory()->withPrimaryParticipant('PrivateSearch '.$label)
            ->create(['event_id' => $event->getKey(), 'status' => 'confirmed']);
        $registration->participants()->firstOrFail()->forceFill(['metadata' => $value])->save();
    }

    Sanctum::actingAs($user);
    Gate::shouldReceive('denies')->twice()->with('exportRegistrations', Mockery::type(Event::class))->andReturnFalse();

    $url = route('api.registrations.export', $event);
    $accepted = $this->get($url.'?q=PrivateSearch&agreement=accepted')->assertOk()->streamedContent();
    $missing = $this->get($url.'?q=PrivateSearch&agreement=missing')->assertOk()->streamedContent();

    expect($accepted)->toContain('PrivateSearch Canonical')
        ->and($missing)->not->toContain('PrivateSearch Canonical');

    foreach (['Unrelated', 'Null', 'Empty', 'Missing'] as $label) {
        expect($accepted)->not->toContain('PrivateSearch '.$label)
            ->and($missing)->toContain('PrivateSearch '.$label);
    }

    $audits = Audit::query()->where('event', 'export_registrations')->where('auditable_id', $event->getKey())->get();
    expect($audits)->toHaveCount(2);
    foreach ($audits as $audit) {
        expect($audit->url)->toBe($url)
            ->and(json_encode($audit->getAttributes()))->not->toContain('PrivateSearch');
    }
});

it('matches only the canonical participant identity hash in registration exports', function (): void {
    $user = User::factory()->create();
    $event = Event::factory()->create(['status' => 'approved', 'visibility' => 'public', 'starts_at' => now()->addDays(7)]);
    $identity = ParticipantIdentity::protect('ic', '900101-14-5678');

    foreach ([
        'Canonical Identity' => ['event_checkout' => ['identity_document' => $identity]],
        'Unrelated Metadata' => ['other' => ['lookup_hash' => $identity['lookup_hash']]],
        'Partial Hash' => ['event_checkout' => ['identity_document' => ['lookup_hash' => 'prefix'.$identity['lookup_hash']]]],
    ] as $name => $metadata) {
        $registration = Registration::factory()->withPrimaryParticipant($name, 'participant@example.test')
            ->create(['event_id' => $event->getKey(), 'status' => 'confirmed']);
        $registration->participants()->firstOrFail()->forceFill(['metadata' => $metadata])->save();
    }

    Sanctum::actingAs($user);
    Gate::shouldReceive('denies')->once()->with('exportRegistrations', Mockery::type(Event::class))->andReturnFalse();

    $csv = $this->get(route('api.registrations.export', $event).'?q=900101145678')->assertOk()->streamedContent();

    expect($csv)->toContain('Canonical Identity')
        ->and($csv)->not->toContain('Unrelated Metadata', 'Partial Hash', '900101145678', $identity['lookup_hash']);
});
