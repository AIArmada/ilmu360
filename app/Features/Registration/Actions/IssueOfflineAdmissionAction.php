<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Commerce\Actions\CreateRegistrationsFromOrderAction;
use AIArmada\Events\Features\Commerce\Actions\IssueEventRegistrationPassesAction;
use AIArmada\Events\Features\Commerce\Actions\SyncEventOrderRegistrationsAction;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Platform\EventTicketScope;
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Contracts\OrderPaymentConfirmation;
use AIArmada\Orders\Contracts\OrderServiceInterface;
use AIArmada\Orders\Models\Order;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use App\Features\Registration\Api\AdmissionIssuance;
use App\Features\Registration\Api\Enums\OfflineAdmissionPaymentMethod;
use App\Features\ShareTracking\Api\ParticipationAttribution;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Owns organizer-issued offline and complimentary admission issuance.
 *
 * The vendor orders and events actions remain the canonical external writers
 * for orders, payments, registrations, participants, items, and passes; this
 * action is the app-side aggregate entry point that resolves caller
 * identities through morph aliases, keeps the order/registration transaction,
 * freezes share provenance only for the registration created by this call,
 * and confirms payment inside the same transaction when required.
 */
final readonly class IssueOfflineAdmissionAction implements AdmissionIssuance
{
    use AsAction;

    public function __construct(
        private OrderServiceInterface $orders,
        private OrderPaymentConfirmation $payments,
        private OrderFulfillment $fulfillment,
        private CreateRegistrationsFromOrderAction $registrations,
        private IssueEventRegistrationPassesAction $issuePasses,
        private SyncEventOrderRegistrationsAction $syncOrderRegistrations,
        private ParticipationAttribution $attribution,
        private ConfirmOfflineAdmissionAction $confirmAdmission,
    ) {}

    /**
     * Create one organizer-issued admission using the shared Commerce order
     * and event-registration pipeline.
     *
     * @param  array<string, mixed>  $participant
     * @return array{
     *     order_id: string,
     *     registration_id: string,
     *     pass_ids: list<string>,
     *     amount: int,
     *     currency: string
     * }
     */
    public function issue(
        string $eventId,
        string $ticketTypeId,
        array $participant,
        string $actorId,
        string $paymentState = 'confirmed',
        string $paymentMethod = 'cash',
        ?string $paymentReference = null,
        ?string $notes = null,
    ): array {
        foreach ([$eventId, $ticketTypeId, $actorId] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid offline admission identifier.');
            }
        }

        if (is_string($participant['participant_id'] ?? null) && trim($participant['participant_id']) === '') {
            unset($participant['participant_id']);
        }

        if (isset($participant['participant_id']) && (! is_string($participant['participant_id']) || ! Str::isUuid($participant['participant_id']))) {
            throw new InvalidArgumentException('Invalid participant identifier.');
        }

        $eventClass = MorphModelResolver::resolve('event');
        $userClass = MorphModelResolver::resolve('user');
        $registrationClass = MorphModelResolver::resolve('registration');

        /** @var PackageEvent $event */
        $event = $eventClass::query()->findOrFail($eventId);

        /** @var Model&Authenticatable $actor */
        $actor = $userClass::query()->findOrFail($actorId);

        Gate::forUser($actor)->authorize('manageAdmissions', $event);

        $method = OfflineAdmissionPaymentMethod::tryFrom($paymentMethod);

        if (! $method instanceof OfflineAdmissionPaymentMethod) {
            throw new InvalidArgumentException('Choose a valid offline payment method.');
        }

        if (! in_array($paymentState, ['pending', 'confirmed'], true)) {
            throw new InvalidArgumentException('Choose a valid offline payment state.');
        }

        if ($method === OfflineAdmissionPaymentMethod::Complimentary && $paymentState !== 'confirmed') {
            throw new InvalidArgumentException('A complimentary admission is confirmed immediately.');
        }

        /** @var TicketType $ticketType */
        $ticketType = TicketType::query()->findOrFail($ticketTypeId);
        $ticketType->loadMissing('ticketable');
        $ticketEvent = EventTicketScope::event($ticketType);

        if (! $ticketEvent instanceof Event || (string) $ticketEvent->getKey() !== (string) $event->getKey()) {
            throw new InvalidArgumentException('The selected ticket does not belong to this event.');
        }

        if ((string) $ticketType->status !== 'active') {
            throw new InvalidArgumentException('The selected ticket is not active.');
        }

        $target = EventTicketScope::target($ticketType);

        if (! $target instanceof Model) {
            throw new InvalidArgumentException('The selected ticket does not have a valid event scope.');
        }

        $scopeType = match (true) {
            $target instanceof EventOccurrence => 'occurrence',
            $target instanceof EventSession => 'session',
            default => 'event',
        };
        $scopeId = (string) $target->getKey();

        $participant = $this->normalizeParticipant($participant);
        $basePrice = max(0, (int) ($ticketType->price ?? 0));

        if ($basePrice === 0 && $paymentState === 'pending') {
            throw new InvalidArgumentException('A free admission does not need a pending payment.');
        }

        if ($basePrice === 0 && $method !== OfflineAdmissionPaymentMethod::Complimentary) {
            throw new InvalidArgumentException('Free admissions must use the complimentary payment method.');
        }

        $isComplimentary = $method === OfflineAdmissionPaymentMethod::Complimentary;
        $unitPrice = $isComplimentary ? 0 : $basePrice;
        $discountAmount = $isComplimentary ? $basePrice : 0;
        $currency = mb_strtoupper((string) ($ticketType->currency ?: config('events.defaults.currency', 'MYR')));
        $reference = $this->normalizeReference($paymentReference);
        $intakeId = (string) str()->uuid();
        // Create the admission pending first. The shared OrderPaid event is
        // the source of truth that confirms it after the order payment is
        // committed, including for complimentary admissions.
        $registrationStatus = 'pending';
        $registrationPaymentStatus = 'pending';
        $offlineMetadata = [
            'event_id' => (string) $event->getKey(),
            'ticket_type_id' => (string) $ticketType->getKey(),
            'recorded_by_type' => $actor->getMorphClass(),
            'recorded_by_id' => (string) $actor->getKey(),
            'payment_method' => $method->value,
            'payment_state' => $paymentState,
            'payment_reference' => $reference,
        ];
        $orderMetadata = [
            'event_id' => (string) $event->getKey(),
            'event_fulfillment' => 'event_registration',
            'offline_admission' => $offlineMetadata,
        ];

        $result = OwnerContext::withOwner(null, fn (): array => DB::transaction(function () use (
            $actor,
            $basePrice,
            $currency,
            $discountAmount,
            $event,
            $intakeId,
            $method,
            $notes,
            $offlineMetadata,
            $orderMetadata,
            $paymentState,
            $participant,
            $reference,
            $registrationClass,
            $registrationPaymentStatus,
            $registrationStatus,
            $scopeId,
            $scopeType,
            $ticketType,
            $unitPrice,
            $userClass,
        ): array {
            $intake = $this->orders->createOrder(
                orderData: [
                    'customer_id' => (string) $actor->getKey(),
                    'customer_type' => $actor->getMorphClass(),
                    'subtotal' => $basePrice,
                    'discount_total' => $discountAmount,
                    'shipping_total' => 0,
                    'tax_total' => 0,
                    'grand_total' => $unitPrice,
                    'currency' => $currency,
                    'notes' => $notes,
                    'metadata' => $orderMetadata,
                ],
                items: [[
                    'purchasable_id' => $ticketType->getKey(),
                    'purchasable_type' => $ticketType->getMorphClass(),
                    'name' => (string) $ticketType->name,
                    'sku' => (string) $ticketType->code,
                    'quantity' => 1,
                    'unit_price' => $basePrice,
                    'discount_amount' => $discountAmount,
                    'tax_amount' => 0,
                    'currency' => $currency,
                    'options' => [
                        'event_fulfillment' => 'event_registration',
                        'event_id' => (string) $event->getKey(),
                        'event_occurrence_id' => EventTicketScope::occurrence($ticketType)?->getKey(),
                        'event_session_id' => EventTicketScope::session($ticketType)?->getKey(),
                        'participants' => [$participant],
                    ],
                    'metadata' => [
                        'offline_admission' => $offlineMetadata,
                    ],
                ]],
                intakeSource: 'offline_event_admission',
                intakeId: $intakeId,
            );

            $order = Order::query()->forOwner()->findOrFail($intake->id);
            $orderItem = $order->items()->first();

            if ($orderItem === null) {
                throw new InvalidArgumentException('The offline admission order has no item.');
            }

            $registrationIds = $this->registrations->handle(
                scopeType: $scopeType,
                scopeId: $scopeId,
                orderItemId: (string) $orderItem->getKey(),
                participants: [$participant],
                purchaser: $actor,
                options: [
                    'registration_status' => $registrationStatus,
                    'item_status' => $registrationStatus,
                    'source' => 'offline_admission',
                    'payment_status' => $registrationPaymentStatus,
                    'metadata' => [
                        'offline_admission' => $offlineMetadata,
                    ],
                    'notes' => $notes,
                ],
            );

            $registrationId = $registrationIds[0] ?? null;

            if ($registrationId === null) {
                throw new InvalidArgumentException('The offline admission registration could not be created.');
            }

            /** @var EventRegistration $registration */
            $registration = $registrationClass::query()->findOrFail($registrationId);

            // Organizer-issued admissions are canonical registrations and
            // freeze provenance in the same transaction. The participant
            // has no browser journey at the offline desk, so the decision
            // is explicitly unattributed: a blank request is passed
            // deliberately so the staff browser cookie can never leak
            // credit into a participant fact.
            $admissionActor = $this->resolveParticipantUser($participant, $userClass);
            $admissionActorId = $admissionActor instanceof Model ? (string) $admissionActor->getKey() : null;

            $this->attribution->recordFreeRegistration(
                registrationId: (string) $registration->getKey(),
                eventId: (string) $event->getKey(),
                actorId: $admissionActorId,
                guest: $admissionActorId === null,
                request: new Request,
                businessMetadata: [
                    'staff_issued' => true,
                    'offline_admission' => true,
                    'recorded_by_user_id' => (string) $actor->getKey(),
                ],
            );

            $passes = [];

            if ($paymentState === 'confirmed' && $unitPrice === 0) {
                $this->fulfillment->confirmFree((string) $order->getKey());
            } elseif ($paymentState === 'confirmed') {
                $this->payments->confirm(
                    orderId: (string) $order->getKey(),
                    transactionId: $reference,
                    gateway: $method->gateway(),
                    amount: $unitPrice,
                    metadata: [
                        'offline_admission' => $offlineMetadata,
                        'recorded_by_type' => $actor->getMorphClass(),
                        'recorded_by_id' => (string) $actor->getKey(),
                    ],
                );
            }

            return [
                'order' => $order->fresh(['items', 'payments']),
                'registration' => $registration->fresh(['participants', 'items', 'passes']),
                'passes' => $passes,
            ];
        }));

        /** @var array{order: Order, registration: EventRegistration, passes: list<string>} $result */
        if ($paymentState === 'confirmed') {
            // The offline flow must settle the registration synchronously:
            // queued OrderPaid fulfillment is not guaranteed to run yet.
            $synced = OwnerContext::withOwner(null, fn (): int => $this->syncOrderRegistrations->handle(
                orderId: (string) $result['order']->getKey(),
                orderType: (string) $result['registration']->external_order_type,
                eventType: 'paid',
                registrationIds: [(string) $result['registration']->getKey()],
            ));

            if ($synced !== 1) {
                throw new InvalidArgumentException('The paid offline admission registration was not synchronized.');
            }

            $registration = $result['registration']->fresh(['participants', 'items', 'passes']);

            if (! $registration instanceof $registrationClass) {
                throw new InvalidArgumentException('The offline admission registration could not be refreshed.');
            }

            $result['passes'] = $this->issuePasses->handle((string) $registration->getKey());
            $refreshed = $registration->fresh(['participants', 'items', 'passes']);

            if (! $refreshed instanceof $registrationClass) {
                throw new InvalidArgumentException('The offline admission registration could not be refreshed after issuing passes.');
            }

            $result['registration'] = $refreshed;
        }

        return $this->receipt($result['order'], $result['registration'], $result['passes']);
    }

    /**
     * Confirm a provisional organizer-issued admission through the same
     * boundary so callers only depend on AdmissionIssuance.
     *
     * @return array{
     *     order_id: string,
     *     registration_id: string,
     *     pass_ids: list<string>,
     *     amount: int,
     *     currency: string
     * }
     */
    public function confirm(
        string $eventId,
        string $orderId,
        string $actorId,
        string $paymentMethod = 'cash',
        ?string $paymentReference = null,
        ?string $notes = null,
    ): array {
        return $this->confirmAdmission->confirm(
            eventId: $eventId,
            orderId: $orderId,
            actorId: $actorId,
            paymentMethod: $paymentMethod,
            paymentReference: $paymentReference,
            notes: $notes,
        );
    }

    /**
     * @param  array<string, mixed>  $participant
     * @return array<string, mixed>
     */
    private function normalizeParticipant(array $participant): array
    {
        $name = trim((string) ($participant['name'] ?? ''));

        if ($name === '') {
            throw new InvalidArgumentException('A participant name is required.');
        }

        $normalized = [
            'name' => mb_substr($name, 0, 150),
            'is_primary' => true,
            'is_purchaser' => (bool) ($participant['is_purchaser'] ?? false),
        ];

        foreach (['email', 'phone', 'participant_type', 'participant_id', 'relationship_to_registrant'] as $key) {
            $value = $participant[$key] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                $normalized[$key] = $key === 'email'
                    ? mb_strtolower(trim((string) $value))
                    : trim((string) $value);
            }
        }

        if (is_array($participant['metadata'] ?? null)) {
            $normalized['metadata'] = $participant['metadata'];
        }

        if (is_array($participant['answers'] ?? null) && $participant['answers'] !== []) {
            $normalized['answers'] = array_values(array_filter(
                $participant['answers'],
                is_array(...),
            ));
        }

        return $normalized;
    }

    private function normalizeReference(?string $reference): string
    {
        $reference = trim((string) $reference);

        return $reference !== '' ? mb_substr($reference, 0, 120) : 'offline-'.str()->uuid();
    }

    /**
     * @param  array<string, mixed>  $participant
     * @param  class-string<Model&Authenticatable>  $userClass
     * @return (Model&Authenticatable)|null
     */
    private function resolveParticipantUser(array $participant, string $userClass): ?Model
    {
        $type = $participant['participant_type'] ?? null;
        $id = $participant['participant_id'] ?? null;

        if (! is_string($type) || ! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        if ($type !== (new $userClass)->getMorphClass() && $type !== $userClass) {
            return null;
        }

        return $userClass::query()->whereKey($id)->first();
    }

    /**
     * @param  list<string>  $passes
     * @return array{
     *     order_id: string,
     *     registration_id: string,
     *     pass_ids: list<string>,
     *     amount: int,
     *     currency: string
     * }
     */
    private function receipt(Order $order, EventRegistration $registration, array $passes): array
    {
        return [
            'order_id' => (string) $order->getKey(),
            'registration_id' => (string) $registration->getKey(),
            'pass_ids' => array_values(array_map(strval(...), $passes)),
            'amount' => (int) $order->grand_total,
            'currency' => (string) $order->currency,
        ];
    }
}
