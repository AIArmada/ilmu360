<?php

declare(strict_types=1);

use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionRecordedData;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionRecorder;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Confirmed;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Pending;
use AIArmada\Inventory\Features\Stock\Actions\SetDefaultInventoryQuantity;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Orders\Models\Order;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use App\Features\Events\Models\Event;
use App\Features\Registration\Api\AdmissionIssuance;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Illuminate\Support\Str;

/** @return array{event: Event, ticket: TicketType} */
function offlineAdmissionFixture(User $organizer): array
{
    $event = Event::factory()->create([
        'title' => 'Offline Admission Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'pricing_mode' => 'paid',
        'registration_mode' => 'required',
        'created_by_type' => $organizer->getMorphClass(),
        'created_by_id' => $organizer->getKey(),
    ]);
    addTestMember($event, $organizer, MemberRole::Owner);

    $event->accessPolicy()->delete();
    $event->accessPolicy()->create([
        'registration_required' => true,
        'capacity' => 100,
        'walk_in_allowed' => false,
        'opens_at' => now()->subDay(),
        'closes_at' => now()->addDay(),
    ]);

    $ticket = $event->ticketTypes()->create([
        'name' => 'General admission',
        'code' => 'GENERAL-OFFLINE',
        'access_type' => 'general',
        'seating_mode' => SeatingMode::None,
        'price' => 3500,
        'currency' => 'MYR',
        'status' => 'active',
        'visibility' => 'public',
    ]);
    app(SetDefaultInventoryQuantity::class)->execute($ticket, 3);

    return ['event' => $event->fresh(), 'ticket' => $ticket->fresh()];
}

it('records a confirmed offline admission through the shared order and pass pipeline', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event, 'ticket' => $ticket] = offlineAdmissionFixture($organizer);

    $receipt = app(AdmissionIssuance::class)->issue(
        (string) $event->getKey(),
        (string) $ticket->getKey(),
        [
            'name' => 'Door Participant',
            'email' => 'door@example.com',
            'metadata' => ['event_checkout' => ['agreement' => ['acceptance_mode' => 'organizer_recorded']]],
        ],
        (string) $organizer->getKey(),
        (string) Str::uuid(),
        'confirmed',
        'cash',
        'CASH-001',
    );

    $registration = Registration::query()->findOrFail($receipt['registration_id']);
    $order = Order::query()->findOrFail($receipt['order_id']);

    expect($order->isPaid())->toBeTrue()
        ->and($registration->status)->toBeInstanceOf(Confirmed::class)
        ->and($registration->payment_status)->toBe('paid')
        ->and($registration->participants()->first()?->is_purchaser)->toBeFalse()
        ->and($registration->passes()->count())->toBe(1)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(2)
        ->and(data_get($registration->participants()->first()?->metadata, 'event_checkout.agreement.acceptance_mode'))
        ->toBe('organizer_recorded');
});

it('keeps an offline admission pending until the organizer confirms payment', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event, 'ticket' => $ticket] = offlineAdmissionFixture($organizer);
    $action = app(AdmissionIssuance::class);

    $receipt = $action->issue(
        (string) $event->getKey(),
        (string) $ticket->getKey(),
        ['name' => 'Pending Participant'],
        (string) $organizer->getKey(),
        (string) Str::uuid(),
        'pending',
        'bank_transfer',
    );

    $registration = Registration::query()->findOrFail($receipt['registration_id']);
    $order = Order::query()->findOrFail($receipt['order_id']);

    expect($order->isPaid())->toBeFalse()
        ->and($registration->status)->toBeInstanceOf(Pending::class)
        ->and($registration->payment_status)->toBe('pending')
        ->and($registration->passes()->count())->toBe(0)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(3);

    $confirmed = $action->confirm(
        (string) $event->getKey(),
        (string) $order->getKey(),
        (string) $organizer->getKey(),
        'bank_transfer',
        'TRX-002',
    );

    expect($confirmed['registration_id'])->toBe((string) $registration->getKey())
        ->and($order->fresh()->isPaid())->toBeTrue()
        ->and($registration->fresh()->status)->toBeInstanceOf(Confirmed::class)
        ->and($registration->fresh()->payment_status)->toBe('paid')
        ->and($registration->fresh()->passes()->count())->toBe(1)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(2)
        ->and($order->fresh()->payments()->count())->toBe(1);
});

it('removes the legacy offline admissions frontend route', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event] = offlineAdmissionFixture($organizer);

    expect(Route::has('dashboard.events.offline-admissions'))->toBeFalse();

    $this->actingAs(User::factory()->create())
        ->get('/dashboard/majlis/'.$event->getKey().'/kemasukan')
        ->assertNotFound();
});

it('rejects malformed offline admission identifiers', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event, 'ticket' => $ticket] = offlineAdmissionFixture($organizer);
    $action = app(AdmissionIssuance::class);

    foreach ([
        ['invalid', (string) $ticket->getKey(), (string) $organizer->getKey()],
        [(string) $event->getKey(), 'invalid', (string) $organizer->getKey()],
        [(string) $event->getKey(), (string) $ticket->getKey(), 'invalid'],
    ] as [$eventId, $ticketId, $actorId]) {
        expect(fn () => $action->issue($eventId, $ticketId, ['name' => 'Invalid'], $actorId, (string) Str::uuid()))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => $action->issue((string) $event->getKey(), (string) $ticket->getKey(), [
        'name' => 'Invalid', 'participant_id' => 'invalid',
    ], (string) $organizer->getKey(), (string) Str::uuid()))->toThrow(InvalidArgumentException::class)
        ->and(Registration::query()->where('event_id', $event->getKey())->exists())->toBeFalse();
});

it('rejects confirmation of a nonexistent order without creating an admission', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event] = offlineAdmissionFixture($organizer);
    $orderId = (string) Str::uuid();
    $registrationCount = Registration::query()->where('event_id', $event->getKey())->count();

    expect(fn () => app(AdmissionIssuance::class)->confirm(
        (string) $event->getKey(),
        $orderId,
        (string) $organizer->getKey(),
    ))->toThrow(Throwable::class)
        ->and(Registration::query()->where('event_id', $event->getKey())->count())->toBe($registrationCount);
});

it('settles complimentary offline admissions without inventing a payment', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event, 'ticket' => $ticket] = offlineAdmissionFixture($organizer);

    $receipt = app(AdmissionIssuance::class)->issue(
        (string) $event->getKey(),
        (string) $ticket->getKey(),
        ['name' => 'Complimentary Participant'],
        (string) $organizer->getKey(),
        (string) Str::uuid(),
        'confirmed',
        'complimentary',
    );

    $registration = Registration::query()->findOrFail($receipt['registration_id']);
    $order = Order::query()->findOrFail($receipt['order_id']);

    expect((int) $order->grand_total)->toBe(0)
        ->and($order->payments()->count())->toBe(0)
        ->and($registration->status)->toBeInstanceOf(Confirmed::class)
        ->and($registration->passes()->count())->toBe(1)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(2);
});

it('replays the same offline request without creating another order registration or pass', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event, 'ticket' => $ticket] = offlineAdmissionFixture($organizer);
    $action = app(AdmissionIssuance::class);
    $requestId = (string) Str::uuid();
    $participant = ['name' => 'Replay Participant'];
    $first = $action->issue($event->id, $ticket->id, $participant, $organizer->id, $requestId);
    $replayed = $action->issue($event->id, $ticket->id, $participant, $organizer->id, $requestId);

    app(RegistrationServiceInterface::class)->complete($first['registration_id']);
    $completedReplay = $action->issue($event->id, $ticket->id, $participant, $organizer->id, $requestId);

    expect($completedReplay)->toBe($first)
        ->and(Registration::query()->findOrFail($first['registration_id'])->status->getValue())->toBe('completed')
        ->and($replayed)->toBe($first)
        ->and(Registration::query()->where('event_id', $event->id)->where('source', 'offline_admission')->count())->toBe(1)
        ->and(Order::query()->findOrFail($first['order_id'])->payments()->count())->toBe(1)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(2)
        ->and(fn () => $action->issue($event->id, $ticket->id, ['name' => 'Different participant'], $organizer->id, $requestId))->toThrow(InvalidArgumentException::class, 'This admission request ID was already used with different inputs.');
});

it('rolls back offline issuance if the typed host recorder fails and retries the same request', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event, 'ticket' => $ticket] = offlineAdmissionFixture($organizer);
    $requestId = (string) Str::uuid();
    $participant = ['name' => 'Recorder rollback'];
    $recorder = app(OfflineAdmissionRecorder::class);
    $orders = Order::query()->where('intake_source', 'offline_event_admission')->count();

    app()->instance(OfflineAdmissionRecorder::class, new class implements OfflineAdmissionRecorder
    {
        public function record(OfflineAdmissionRecordedData $record): void
        {
            throw new RuntimeException('Offline recorder veto');
        }
    });

    try {
        expect(fn () => app(AdmissionIssuance::class)->issue(
            $event->id, $ticket->id, $participant, $organizer->id, $requestId,
        ))->toThrow(RuntimeException::class, 'Offline recorder veto');
    } finally {
        app()->instance(OfflineAdmissionRecorder::class, $recorder);
    }

    expect(Order::query()->where('intake_source', 'offline_event_admission')->count())->toBe($orders)
        ->and(Registration::query()->where('event_id', $event->id)->where('source', 'offline_admission')->count())->toBe(0)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(3);

    $action = app(AdmissionIssuance::class);
    $receipt = $action->issue($event->id, $ticket->id, $participant, $organizer->id, $requestId);

    expect($action->issue($event->id, $ticket->id, $participant, $organizer->id, $requestId))->toBe($receipt)
        ->and(Order::query()->where('intake_source', 'offline_event_admission')->count())->toBe($orders + 1)
        ->and(Registration::query()->where('event_id', $event->id)->where('source', 'offline_admission')->count())->toBe(1);
});
