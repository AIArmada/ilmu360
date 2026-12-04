<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Features\Commerce\Actions\IssueEventRegistrationPassesAction;
use AIArmada\Events\Features\Commerce\Actions\SyncEventOrderRegistrationsAction;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Platform\EventTicketScope;
use AIArmada\Orders\Contracts\OrderPaymentConfirmation;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use App\Features\Registration\Api\Enums\OfflineAdmissionPaymentMethod;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Owns confirmation of provisional organizer-issued admissions.
 *
 * The vendor orders and events actions remain the canonical external writers
 * for payments, registrations, and passes; this action is the app-side
 * aggregate entry point that resolves caller identities through morph
 * aliases, locks and revalidates the pending order, records the confirmed
 * offline payment metadata, and issues the pass after the transaction.
 */
final readonly class ConfirmOfflineAdmissionAction
{
    public function __construct(
        private OrderPaymentConfirmation $payments,
        private IssueEventRegistrationPassesAction $issuePasses,
        private SyncEventOrderRegistrationsAction $syncOrderRegistrations,
    ) {}

    /**
     * Confirm a provisional organizer-issued admission and issue its pass.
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
        foreach ([$eventId, $orderId, $actorId] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid offline admission identifier.');
            }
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

        if (! $method instanceof OfflineAdmissionPaymentMethod || $method === OfflineAdmissionPaymentMethod::Complimentary) {
            throw new InvalidArgumentException('Choose cash or bank transfer when confirming a pending admission.');
        }

        $result = OwnerContext::withOwner(null, fn (): array => DB::transaction(function () use (
            $actor,
            $event,
            $method,
            $notes,
            $orderId,
            $paymentReference,
            $registrationClass,
        ): array {
            $order = Order::query()
                ->with(['items.purchasable', 'payments'])
                ->lockForUpdate()
                ->findOrFail($orderId);

            $orderMetadata = is_array($order->metadata) ? $order->metadata : [];

            if ((string) data_get($orderMetadata, 'event_id') !== (string) $event->getKey()) {
                throw new InvalidArgumentException('The selected order does not belong to this event.');
            }

            $offline = $orderMetadata['offline_admission'] ?? null;

            if (! is_array($offline) || ($offline['event_id'] ?? null) !== (string) $event->getKey()) {
                throw new InvalidArgumentException('The selected order is not an offline admission.');
            }

            if ($order->isPaid()) {
                if (($offline['payment_state'] ?? null) !== 'confirmed') {
                    throw new InvalidArgumentException('The offline payment has not been confirmed.');
                }

                return $this->existingResult($order, $registrationClass);
            }

            if (($offline['payment_state'] ?? null) !== 'pending' || ! $order->status instanceof PendingPayment) {
                throw new InvalidArgumentException('Only pending offline admissions can be confirmed.');
            }

            $orderItem = $order->items->first();
            $ticketType = $orderItem?->purchasable;

            if (! $ticketType instanceof TicketType) {
                throw new InvalidArgumentException('The pending order does not reference a valid ticket.');
            }

            $ticketEvent = EventTicketScope::event($ticketType);

            if (! $ticketEvent instanceof Event || (string) $ticketEvent->getKey() !== (string) $event->getKey()) {
                throw new InvalidArgumentException('The pending order ticket does not belong to this event.');
            }

            if ((string) $ticketType->status !== 'active') {
                throw new InvalidArgumentException('The ticket is no longer active and cannot be confirmed.');
            }

            $registration = $registrationClass::query()
                ->where('external_order_id', $order->getKey())
                ->where('external_order_type', Order::class)
                ->where('event_id', $event->getKey())
                ->where('source', 'offline_admission')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $registration instanceof $registrationClass) {
                throw new InvalidArgumentException('The pending order has no event registration.');
            }

            $reference = $this->resolveReference($paymentReference, $orderMetadata, $order);
            $confirmedMetadata = array_replace_recursive($orderMetadata, [
                'offline_admission' => [
                    'payment_method' => $method->value,
                    'payment_state' => 'confirmed',
                    'payment_reference' => $reference,
                    'confirmed_by_type' => $actor->getMorphClass(),
                    'confirmed_by_id' => (string) $actor->getKey(),
                ],
            ]);

            if (! $order->forceFill([
                'metadata' => $confirmedMetadata,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : $order->notes,
            ])->save()) {
                throw new RuntimeException('Offline admission confirmation metadata could not be saved.');
            }

            $this->payments->confirm(
                orderId: (string) $order->getKey(),
                transactionId: $reference,
                gateway: $method->gateway(),
                amount: (int) $order->grand_total,
                metadata: [
                    'offline_admission' => data_get($confirmedMetadata, 'offline_admission', []),
                ],
            );

            return [
                'order' => $order->fresh(['items', 'payments']) ?? throw new InvalidArgumentException('The offline admission order could not be refreshed.'),
                'registration' => $registration->fresh(['participants', 'items', 'passes']),
                'passes' => [],
            ];
        }));

        /** @var array{order: Order, registration: EventRegistration, passes: list<string>} $result */
        if ($result['order']->isPaid()) {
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
            $result['registration'] = $registrationClass::query()->with(['participants', 'items', 'passes'])->whereKey($registration->getKey())->firstOrFail();
        }

        return [
            'order_id' => (string) $result['order']->getKey(),
            'registration_id' => (string) $result['registration']->getKey(),
            'pass_ids' => array_values(array_map(strval(...), $result['passes'])),
            'amount' => (int) $result['order']->grand_total,
            'currency' => (string) $result['order']->currency,
        ];
    }

    /**
     * @param  class-string<EventRegistration>  $registrationClass
     * @return array{order: Order, registration: EventRegistration, passes: list<string>}
     */
    private function existingResult(Order $order, string $registrationClass): array
    {
        $registration = $registrationClass::query()
            ->where('external_order_id', $order->getKey())
            ->where('external_order_type', Order::class)
            ->where('source', 'offline_admission')
            ->where('event_id', data_get($order->metadata, 'offline_admission.event_id'))
            ->orderBy('id')
            ->with(['participants', 'items', 'passes'])
            ->first();

        if (! $registration instanceof $registrationClass) {
            throw new InvalidArgumentException('The paid order has no event registration.');
        }

        $passes = $registration->passes()
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->values()
            ->all();

        return [
            'order' => $order->fresh(['items', 'payments']) ?? throw new InvalidArgumentException('The offline admission order could not be refreshed.'),
            'registration' => $registration,
            'passes' => array_values($passes),
        ];
    }

    /**
     * @param  array<string, mixed>  $orderMetadata
     */
    private function resolveReference(?string $reference, array $orderMetadata, Order $order): string
    {
        $reference = trim((string) $reference);

        if ($reference !== '') {
            return mb_substr($reference, 0, 120);
        }

        $storedReference = data_get($orderMetadata, 'offline_admission.payment_reference');

        if (is_string($storedReference) && trim($storedReference) !== '') {
            return trim($storedReference);
        }

        return 'offline-'.str()->uuid().'@'.$order->getKey();
    }
}
