<?php

declare(strict_types=1);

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
use App\Features\Registration\Actions\ConfirmOfflineAdmissionAction;
use App\Features\Registration\EntryPoints\Livewire\Pages\Dashboard\Events\OfflineAdmissions;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Illuminate\Support\Str;
use Livewire\Livewire;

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

    Livewire::actingAs($organizer)
        ->test(OfflineAdmissions::class, ['event' => $event])
        ->set('ticketId', (string) $ticket->getKey())
        ->set('participant.name', 'Door Participant')
        ->set('participant.email', 'door@example.com')
        ->set('agreementAccepted', true)
        ->set('paymentState', 'confirmed')
        ->set('paymentMethod', 'cash')
        ->set('paymentReference', 'CASH-001')
        ->call('submit')
        ->assertHasNoErrors();

    $registration = Registration::query()->where('source', 'offline_admission')->firstOrFail();
    $order = Order::query()->findOrFail($registration->external_order_id);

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

    $component = Livewire::actingAs($organizer)
        ->test(OfflineAdmissions::class, ['event' => $event])
        ->set('ticketId', (string) $ticket->getKey())
        ->set('participant.name', 'Pending Participant')
        ->set('agreementAccepted', true)
        ->set('paymentState', 'pending')
        ->set('paymentMethod', 'bank_transfer')
        ->call('submit')
        ->assertHasNoErrors();

    $registration = Registration::query()->where('source', 'offline_admission')->firstOrFail();
    $order = Order::query()->findOrFail($registration->external_order_id);

    expect($order->isPaid())->toBeFalse()
        ->and($registration->status)->toBeInstanceOf(Pending::class)
        ->and($registration->payment_status)->toBe('pending')
        ->and($registration->passes()->count())->toBe(0)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(3);

    $metadata = $order->metadata;
    $order->forceFill(['metadata' => ['event_id' => (string) $event->getKey()]])->save();

    expect(fn () => app(ConfirmOfflineAdmissionAction::class)->confirm(
        (string) $event->getKey(),
        (string) $order->getKey(),
        (string) $organizer->getKey(),
    ))->toThrow(InvalidArgumentException::class)
        ->and($order->refresh()->isPaid())->toBeFalse();

    $order->forceFill(['metadata' => $metadata])->save();

    $component
        ->call('startConfirmation', (string) $order->getKey())
        ->set('confirmationPaymentMethod', 'bank_transfer')
        ->set('confirmationPaymentReference', 'TRX-002')
        ->call('confirmPendingAdmission')
        ->assertHasNoErrors();

    expect($order->fresh()->isPaid())->toBeTrue()
        ->and($registration->fresh()->status)->toBeInstanceOf(Confirmed::class)
        ->and($registration->fresh()->payment_status)->toBe('paid')
        ->and($registration->fresh()->passes()->count())->toBe(1)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(2);

    $component
        ->call('startConfirmation', (string) $order->getKey())
        ->set('confirmationPaymentMethod', 'cash')
        ->call('confirmPendingAdmission')
        ->assertHasNoErrors();

    expect($order->fresh()->isPaid())->toBeTrue()
        ->and($order->fresh()->payments()->count())->toBe(1)
        ->and($registration->fresh()->passes()->count())->toBe(1)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(2);
});

it('does not expose offline admissions to an unrelated user', function (): void {
    $organizer = User::factory()->create();
    $outsider = User::factory()->create();
    ['event' => $event] = offlineAdmissionFixture($organizer);

    $this->actingAs($outsider)
        ->get(route('dashboard.events.offline-admissions', ['event' => $event]))
        ->assertForbidden();
});

it('rejects malformed offline admission identifiers', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event, 'ticket' => $ticket] = offlineAdmissionFixture($organizer);

    Livewire::actingAs($organizer)
        ->test(OfflineAdmissions::class, ['event' => $event])
        ->set('ticketId', 'not-a-uuid')
        ->call('startConfirmation', 'not-a-uuid')
        ->assertHasErrors('confirmingOrderId');

    $action = app(App\Features\Registration\Actions\IssueOfflineAdmissionAction::class);
    foreach ([
        ['invalid', $ticket->getKey(), $organizer->getKey()],
        [$event->getKey(), 'invalid', $organizer->getKey()],
        [$event->getKey(), $ticket->getKey(), 'invalid'],
    ] as [$eventId, $ticketId, $actorId]) {
        expect(fn () => $action->issue($eventId, $ticketId, ['name' => 'Invalid'], $actorId, (string) Str::uuid()))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => $action->issue($event->getKey(), $ticket->getKey(), [
        'name' => 'Invalid', 'participant_id' => 'invalid',
    ], $organizer->getKey(), (string) Str::uuid()))->toThrow(InvalidArgumentException::class)
        ->and(Registration::query()->where('event_id', $event->getKey())->exists())->toBeFalse();
});

it('rejects confirmation of a nonexistent order without creating an admission', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event] = offlineAdmissionFixture($organizer);
    $orderId = (string) Str::uuid();
    $registrationCount = Registration::query()->where('event_id', $event->getKey())->count();

    Livewire::actingAs($organizer)->test(OfflineAdmissions::class, ['event' => $event])
        ->call('startConfirmation', $orderId)
        ->call('confirmPendingAdmission')
        ->assertSet('confirmingOrderId', $orderId)
        ->assertSet('processing', false);

    expect(Registration::query()->where('event_id', $event->getKey())->count())->toBe($registrationCount);
});

it('settles complimentary offline admissions without inventing a payment', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event, 'ticket' => $ticket] = offlineAdmissionFixture($organizer);

    Livewire::actingAs($organizer)
        ->test(OfflineAdmissions::class, ['event' => $event])
        ->set('ticketId', (string) $ticket->getKey())
        ->set('participant.name', 'Complimentary Participant')
        ->set('agreementAccepted', true)
        ->set('paymentState', 'confirmed')
        ->set('paymentMethod', 'complimentary')
        ->call('submit')
        ->assertHasNoErrors();

    $registration = Registration::query()->where('source', 'offline_admission')->firstOrFail();
    $order = Order::query()->findOrFail($registration->external_order_id);

    expect((int) $order->grand_total)->toBe(0)
        ->and($order->payments()->count())->toBe(0)
        ->and($registration->status)->toBeInstanceOf(Confirmed::class)
        ->and($registration->passes()->count())->toBe(1)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(2);
});

it('replays the same offline request without creating another order registration or pass', function (): void {
    $organizer = User::factory()->create();
    ['event' => $event, 'ticket' => $ticket] = offlineAdmissionFixture($organizer);
    $action = app(App\Features\Registration\Api\AdmissionIssuance::class);
    $requestId = (string) Str::uuid();
    $participant = ['name' => 'Replay Participant'];
    $first = $action->issue($event->id, $ticket->id, $participant, $organizer->id, $requestId);
    $replayed = $action->issue($event->id, $ticket->id, $participant, $organizer->id, $requestId);

    app(AIArmada\Events\Contracts\RegistrationServiceInterface::class)->complete($first['registration_id']);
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
        expect(fn () => app(App\Features\Registration\Api\AdmissionIssuance::class)->issue(
            $event->id, $ticket->id, $participant, $organizer->id, $requestId,
        ))->toThrow(RuntimeException::class, 'Offline recorder veto');
    } finally {
        app()->instance(OfflineAdmissionRecorder::class, $recorder);
    }

    expect(Order::query()->where('intake_source', 'offline_event_admission')->count())->toBe($orders)
        ->and(Registration::query()->where('event_id', $event->id)->where('source', 'offline_admission')->count())->toBe(0)
        ->and($ticket->fresh()->getTotalAvailable())->toBe(3);

    $action = app(App\Features\Registration\Api\AdmissionIssuance::class);
    $receipt = $action->issue($event->id, $ticket->id, $participant, $organizer->id, $requestId);

    expect($action->issue($event->id, $ticket->id, $participant, $organizer->id, $requestId))->toBe($receipt)
        ->and(Order::query()->where('intake_source', 'offline_event_admission')->count())->toBe($orders + 1)
        ->and(Registration::query()->where('event_id', $event->id)->where('source', 'offline_admission')->count())->toBe(1);
});
