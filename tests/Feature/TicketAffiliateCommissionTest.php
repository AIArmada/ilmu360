<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Actions\CreatePayout;
use AIArmada\Affiliates\Features\Payouts\Actions\UpdatePayoutStatus;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active as AffiliateActive;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Events\EventRegistrationCancelled;
use AIArmada\Events\Events\EventRegistrationRefunded;
use AIArmada\Events\Events\EventRegistrationRejected;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationItem;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\States\Processing;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use App\Features\Events\Api\TicketAffiliateCommissions;
use App\Features\Events\Api\TicketAffiliateReversals;
use App\Features\Events\EntryPoints\Checkout\RecordTicketAffiliateCommissionsStep;
use App\Features\Events\Models\Event;
use App\Features\Events\States\EventStatus\Approved as EventApproved;
use App\Features\Events\States\EventStatus\Transitions\CancelEvent;
use App\Features\Registration\Models\Registration;
use App\Features\ShareTracking\Api\EffectReceipts;
use App\Features\ShareTracking\Api\PendingShareEffects;
use App\Features\ShareTracking\Enums\ShareEffectStatus;
use App\Features\ShareTracking\Models\ShareEffectReceipt;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * @return array{
 *     session: CheckoutSession,
 *     order: Order,
 *     order_item: OrderItem,
 *     registrations: list<Registration>,
 *     affiliate: Affiliate,
 *     cart_id: string
 * }
 */
function seedTicketAffiliateCommissionCheckout(
    bool $selfPurchase = false,
    int $grandTotal = 9901,
    int $unitPrice = 5000,
    int $discountAmount = 999,
    int $taxAmount = 900,
    ?string $affiliatePurpose = null,
): array {
    $affiliateOwner = User::factory()->create();
    $buyer = $selfPurchase ? $affiliateOwner : User::factory()->create();
    $affiliate = new Affiliate;
    $affiliate->forceFill([
        'code' => 'TICKET-'.mb_strtoupper(Str::random(8)),
        'name' => 'Ticket Commission Affiliate',
        'status' => AffiliateActive::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'MYR',
        'owner_type' => $affiliateOwner->getMorphClass(),
        'owner_id' => $affiliateOwner->getKey(),
        'purpose' => $affiliatePurpose,
    ])->save();

    $program = AffiliateProgram::query()->create([
        'name' => 'Ticket Commission Program',
        'slug' => 'ticket-commission-'.mb_strtolower(Str::random(8)),
        'status' => 'active',
        'requires_approval' => false,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'MYR',
    ]);

    AffiliateProgramMembership::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'program_id' => $program->getKey(),
        'status' => 'approved',
        'applied_at' => now(),
        'approved_at' => now(),
    ]);

    $cart = app('cart')->getCurrentCart();
    $cart->clear();
    $cart->add('paid-event-ticket', 'Paid Event Ticket', $unitPrice, 2);
    $cartId = $cart->getId();

    if (! is_string($cartId) || $cartId === '') {
        throw new RuntimeException('A persisted cart id is required by the ticket commission test fixture.');
    }

    $attribution = AffiliateAttribution::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'affiliate_program_id' => $program->getKey(),
        'cart_identifier' => $cart->getIdentifier(),
        'cart_instance' => $cart->instance(),
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    $session = CheckoutSession::query()->forceCreate([
        'cart_id' => $cartId,
        'cart_snapshot' => ['items' => []],
        'payment_data' => [
            'type' => 'card',
            'affiliate_commission' => [
                'strategy' => 'registration_lines',
                'attribution_id' => $attribution->getKey(),
                'affiliate_id' => $affiliate->getKey(),
                'affiliate_program_id' => $program->getKey(),
                'owner_type' => null,
                'owner_id' => null,
                'commercial_purpose' => $affiliatePurpose === null || $affiliatePurpose === 'general',
            ],
            'checkout_actor' => [
                'type' => $buyer->getMorphClass(),
                'id' => (string) $buyer->getKey(),
            ],
        ],
        'subtotal' => $unitPrice * 2,
        'grand_total' => $grandTotal,
        'currency' => 'MYR',
    ]);

    $order = Order::query()->create([
        'status' => Processing::class,
        'subtotal' => $unitPrice * 2,
        'discount_total' => $discountAmount,
        'tax_total' => $taxAmount,
        'grand_total' => $grandTotal,
        'currency' => 'MYR',
        'metadata' => [
            'checkout_session_id' => $session->getKey(),
            'cart_id' => $cartId,
            'payment_data' => $session->payment_data,
        ],
        'paid_at' => now(),
    ]);
    $session->forceFill(['order_id' => $order->getKey()])->save();

    $orderItem = new OrderItem;
    $orderItem->forceFill([
        'order_id' => $order->getKey(),
        'name' => 'Paid Event Ticket',
        'quantity' => 2,
        'unit_price' => $unitPrice,
        'discount_amount' => $discountAmount,
        'tax_amount' => $taxAmount,
        'total' => ($unitPrice * 2) - $discountAmount + $taxAmount,
        'currency' => 'MYR',
    ])->save();

    $firstRegistration = Registration::factory()->create([
        'external_order_id' => $order->getKey(),
        'external_order_type' => Order::class,
        'status' => 'confirmed',
        'total_amount' => $unitPrice,
        'currency' => 'MYR',
        'registration_no' => 'TICKET-COMMISSION-1-'.Str::upper(Str::random(6)),
    ]);
    Event::query()
        ->whereKey($firstRegistration->event_id)
        ->update(['pricing_mode' => $unitPrice > 0 ? 'paid' : 'free']);
    $ticketType = TicketType::query()->create([
        'ticketable_type' => Event::class,
        'ticketable_id' => $firstRegistration->event_id,
        'name' => 'Paid event ticket',
        'code' => 'PAID-'.mb_strtoupper(Str::random(8)),
        'access_type' => 'general',
        'price' => $unitPrice,
        'currency' => 'MYR',
        'status' => 'active',
        'visibility' => 'public',
    ]);

    $registrations = [$firstRegistration];

    foreach ([1, 2] as $index) {
        if ($index === 1) {
            $registration = $firstRegistration;
        } else {
            $registration = Registration::factory()->create([
                'event_id' => $firstRegistration->event_id,
                'external_order_id' => $order->getKey(),
                'external_order_type' => Order::class,
                'status' => 'confirmed',
                'total_amount' => $unitPrice,
                'currency' => 'MYR',
                'registration_no' => 'TICKET-COMMISSION-'.$index.'-'.Str::upper(Str::random(6)),
            ]);
            $registrations[] = $registration;
        }

        EventRegistrationItem::query()->create([
            'event_registration_id' => $registration->getKey(),
            'event_id' => $registration->event_id,
            'ticket_type_id' => $ticketType->getKey(),
            'quantity' => 1,
            'unit_price' => $unitPrice,
            'total_price' => $unitPrice,
            'currency' => 'MYR',
            'external_order_item_id' => $orderItem->getKey(),
            'external_order_item_type' => OrderItem::class,
            'status' => 'confirmed',
        ]);

    }

    return [
        'session' => $session->fresh(),
        'order' => $order,
        'order_item' => $orderItem,
        'registrations' => $registrations,
        'affiliate' => $affiliate,
        'cart_id' => $cartId,
    ];
}

it('records one pending conversion per paid registration from the frozen commercial attribution', function (): void {
    $fixture = seedTicketAffiliateCommissionCheckout();
    $session = $fixture['session'];
    $registrationIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $fixture['registrations'],
    );
    CheckoutSessionStore::setStepData($session, 'create_event_registrations', ['registration_ids' => $registrationIds]);

    $step = app(RecordTicketAffiliateCommissionsStep::class);
    $result = $step->handle($session);
    $resultOnRetry = $step->handle($session->fresh());
    $conversions = AffiliateConversion::query()
        ->where('affiliate_id', $fixture['affiliate']->getKey())
        ->get();

    expect($result->isSuccessful())->toBeTrue()
        ->and($resultOnRetry->isSuccessful())->toBeTrue()
        ->and(AffiliateConversion::query()->count())->toBe(2)
        ->and($conversions)->toHaveCount(2);

    foreach ($conversions as $conversion) {
        expect($conversion->status)->toBeInstanceOf(AIArmada\Affiliates\Features\Conversions\States\PendingConversion::class)
            ->and($conversion->subtotal_minor)->toBeIn([4500, 4501])
            ->and($conversion->value_minor)->toBe($conversion->subtotal_minor)
            ->and($conversion->commission_minor)->toBe((int) round($conversion->subtotal_minor * 0.1))
            ->and(data_get($conversion->metadata, 'commission_basis'))->toBe('paid_line_net_after_discount_excluding_tax')
            ->and(data_get($conversion->metadata, 'line_tax_minor_excluded'))->toBe(900);
    }

    $ids = array_map(static fn (Registration $registration): string => (string) $registration->getKey(), $fixture['registrations']);
    sort($ids, SORT_STRING);
    $byRegistration = $conversions->keyBy(static fn (AffiliateConversion $conversion): string => (string) data_get($conversion->metadata, 'registration_id'));

    expect(data_get($byRegistration->get($ids[0])?->metadata, 'registration_net_minor'))->toBe(4501)
        ->and(data_get($byRegistration->get($ids[1])?->metadata, 'registration_net_minor'))->toBe(4500);
});

it('blocks commission for affiliate-owner self purchases and free registrations', function (): void {
    $selfPurchase = seedTicketAffiliateCommissionCheckout(selfPurchase: true);
    $selfIds = array_map(static fn (Registration $registration): string => (string) $registration->getKey(), $selfPurchase['registrations']);

    expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $selfPurchase['session']->getKey(), $selfIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $free = seedTicketAffiliateCommissionCheckout(grandTotal: 0, unitPrice: 0, discountAmount: 0, taxAmount: 0);
    $freeIds = array_map(static fn (Registration $registration): string => (string) $registration->getKey(), $free['registrations']);

    expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $free['session']->getKey(), $freeIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

it('does not pay commercial commission for a share-purpose affiliate', function (): void {
    $fixture = seedTicketAffiliateCommissionCheckout(affiliatePurpose: 'share_member');
    $registrationIds = array_map(static fn (Registration $registration): string => (string) $registration->getKey(), $fixture['registrations']);

    expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

it('requires frozen commercial purpose and active program membership', function (): void {
    $share = seedTicketAffiliateCommissionCheckout(affiliatePurpose: 'share_member');
    $share['affiliate']->forceFill(['purpose' => null])->save();
    $shareRegistrationIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $share['registrations'],
    );

    expect(app(TicketAffiliateCommissions::class)
        ->recordForCheckout((string) $share['session']->getKey(), $shareRegistrationIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $inactiveProgram = seedTicketAffiliateCommissionCheckout();
    AffiliateProgram::query()->whereKey($inactiveProgram['session']->payment_data['affiliate_commission']['affiliate_program_id'])
        ->update(['status' => 'paused']);
    $inactiveProgramIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $inactiveProgram['registrations'],
    );

    expect(app(TicketAffiliateCommissions::class)
        ->recordForCheckout((string) $inactiveProgram['session']->getKey(), $inactiveProgramIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $inactiveMembership = seedTicketAffiliateCommissionCheckout();
    AffiliateProgramMembership::query()
        ->where('affiliate_id', $inactiveMembership['affiliate']->getKey())
        ->update(['status' => 'pending']);
    $inactiveMembershipIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $inactiveMembership['registrations'],
    );

    expect(app(TicketAffiliateCommissions::class)
        ->recordForCheckout((string) $inactiveMembership['session']->getKey(), $inactiveMembershipIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

it('blocks commission when a commercial affiliate is paused or deactivated', function (): void {
    foreach (['paused_at' => now(), 'deactivated_at' => now()] as $field => $value) {
        $fixture = seedTicketAffiliateCommissionCheckout();
        $fixture['affiliate']->forceFill([$field => $value])->save();
        $registrationIds = array_map(
            static fn (Registration $registration): string => (string) $registration->getKey(),
            $fixture['registrations'],
        );

        expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toBeEmpty()
            ->and(AffiliateConversion::query()->count())->toBe(0);
    }
});

it('fails closed when the paid order has no frozen checkout actor', function (): void {
    $fixture = seedTicketAffiliateCommissionCheckout();
    $orderMetadata = $fixture['order']->metadata;
    unset($orderMetadata['payment_data']['checkout_actor']);
    $fixture['order']->forceFill(['metadata' => $orderMetadata])->save();
    $registrationIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $fixture['registrations'],
    );

    expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

it('reverses ticket commissions for cancelled, rejected and refunded registrations', function (): void {
    $eventCases = [
        EventRegistrationCancelled::class => 'cancelled',
        EventRegistrationRejected::class => 'rejected',
        EventRegistrationRefunded::class => 'refunded',
    ];

    foreach ($eventCases as $eventClass => $reason) {
        $fixture = seedTicketAffiliateCommissionCheckout();
        $session = $fixture['session'];
        $registrationIds = array_map(static fn (Registration $registration): string => (string) $registration->getKey(), $fixture['registrations']);
        CheckoutSessionStore::setStepData($session, 'create_event_registrations', ['registration_ids' => $registrationIds]);

        expect(app(RecordTicketAffiliateCommissionsStep::class)->handle($session)->isSuccessful())->toBeTrue();

        $registration = $fixture['registrations'][0];
        $registrationId = (string) $registration->getKey();
        $eventId = (string) $registration->event_id;

        $event = match ($eventClass) {
            EventRegistrationRejected::class => new EventRegistrationRejected($registrationId, $eventId, $reason),
            EventRegistrationRefunded::class => new EventRegistrationRefunded($registrationId, $eventId, reason: $reason),
            default => new EventRegistrationCancelled($registrationId, $eventId, reason: $reason),
        };

        event($event);

        $conversion = AffiliateConversion::query()
            ->where('external_reference', 'ticket:'.$fixture['order']->getKey().':registration:'.$registrationIds[0])
            ->firstOrFail();

        expect($conversion->reversed_at)->not->toBeNull()
            ->and($conversion->status)->toBeInstanceOf(ReversedConversion::class);
    }
});

it('reverses pending ticket commissions when the event is cancelled', function (): void {
    $fixture = seedTicketAffiliateCommissionCheckout();
    $registrationIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $fixture['registrations'],
    );
    $event = Event::query()->findOrFail($fixture['registrations'][0]->event_id);
    $event->forceFill(['status' => EventApproved::class])->save();

    expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toHaveCount(2);

    $moderator = User::factory()->create();
    new CancelEvent($event, $moderator)->handle();

    foreach ($registrationIds as $registrationId) {
        $conversion = AffiliateConversion::query()
            ->where('external_reference', 'ticket:'.$fixture['order']->getKey().':registration:'.$registrationId)
            ->firstOrFail();

        expect($conversion->status)->toBeInstanceOf(ReversedConversion::class);
    }

    expect($event->fresh()->status->getValue())->toBe('cancelled')
        ->and($fixture['registrations'][0]->fresh()->status->getValue())->toBe('confirmed');
});

it('finishes a registration refund and retries a payout-reserved commission reversal from the share outbox', function (): void {
    $fixture = seedTicketAffiliateCommissionCheckout();
    $registration = $fixture['registrations'][0];
    $registrationIds = [(string) $registration->getKey(), (string) $fixture['registrations'][1]->getKey()];
    app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds);

    $conversion = AffiliateConversion::query()
        ->where('external_reference', 'ticket:'.$fixture['order']->getKey().':registration:'.$registration->getKey())
        ->firstOrFail();
    $conversion->forceFill([
        'status' => ApprovedConversion::class,
        'approved_at' => now(),
    ])->save();
    $balance = AffiliateBalance::query()
        ->where('affiliate_id', $fixture['affiliate']->getKey())
        ->where('currency', 'MYR')
        ->firstOrFail();
    $balance->forceFill([
        'holding_minor' => 0,
        'available_minor' => (int) $conversion->commission_minor,
        'lifetime_earnings_minor' => (int) $conversion->commission_minor,
    ])->save();
    $payout = app(CreatePayout::class)->handle([(string) $conversion->getKey()]);

    app(RegistrationServiceInterface::class)->refund((string) $registration->getKey(), 'Customer refund');

    $receipt = ShareEffectReceipt::query()
        ->where('effect_type', 'ticket_affiliate_reversal')
        ->where('source_id', (string) $registration->getKey())
        ->firstOrFail();

    expect($registration->fresh()->status->getValue())->toBe('refunded')
        ->and($conversion->fresh()->status)->toBeInstanceOf(ApprovedConversion::class)
        ->and($receipt->status)->toBe(ShareEffectStatus::Pending);

    app(UpdatePayoutStatus::class)->handle($payout, 'cancelled');
    app(PendingShareEffects::class)->dispatch(50, 'ticket-refund-test');

    expect($conversion->fresh()->status)->toBeInstanceOf(ReversedConversion::class)
        ->and($receipt->fresh()->status)->toBe(ShareEffectStatus::Succeeded);
});

it('rejects a deferred reversal receipt referencing another registration conversion', function (): void {
    $fixture = seedTicketAffiliateCommissionCheckout();
    $first = $fixture['registrations'][0];
    $second = $fixture['registrations'][1];
    $registrationIds = [(string) $first->getKey(), (string) $second->getKey()];
    app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds);

    $orderId = (string) $fixture['order']->getKey();
    $firstConversion = AffiliateConversion::query()->where('external_reference', 'ticket:'.$orderId.':registration:'.$first->getKey())->firstOrFail();
    $secondConversion = AffiliateConversion::query()->where('external_reference', 'ticket:'.$orderId.':registration:'.$second->getKey())->firstOrFail();

    $receipt = app(EffectReceipts::class)->ensureTicketReversal(
        'ticket-affiliate-reversal:'.hash('sha256', (string) $secondConversion->getKey()),
        (string) $first->getKey(),
        (string) $secondConversion->getKey(),
        $orderId,
        'Mismatched receipt',
    );

    app(PendingShareEffects::class)->dispatch(50, 'mismatched-ticket-receipt');

    expect(ShareEffectReceipt::query()->findOrFail($receipt->id)->status)->toBe(ShareEffectStatus::Failed)
        ->and($firstConversion->fresh()->status)->not->toBeInstanceOf(ReversedConversion::class)
        ->and($secondConversion->fresh()->status)->not->toBeInstanceOf(ReversedConversion::class);
});

it('ships with the share cash door and affiliate bonus programs disabled', function (): void {
    expect(config('affiliates.payouts.reward_award_settlement.enabled'))->toBeFalse()
        ->and(config('referrals.fulfillment.drivers.affiliate_cash.enabled'))->toBeFalse()
        ->and(AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory::fromConfig('referrals.owner')->enabled)->toBeFalse()
        ->and(config('affiliates.bonuses.top_performer.enabled'))->toBeFalse()
        ->and(config('affiliates.bonuses.recruitment.enabled'))->toBeFalse()
        ->and(config('affiliates.bonuses.consistency.enabled'))->toBeFalse()
        ->and(config('affiliates.bonuses.growth.enabled'))->toBeFalse();
});

it('does not record a commission for a registration cancelled before checkout commission recording', function (): void {
    $fixture = seedTicketAffiliateCommissionCheckout();
    $first = $fixture['registrations'][0];
    $second = $fixture['registrations'][1];
    app(RegistrationServiceInterface::class)->cancel((string) $first->getKey(), 'Cancelled before commission recording');

    $ids = [(string) $first->getKey(), (string) $second->getKey()];
    $recorded = app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $ids);

    expect($recorded)->toBe([(string) $second->getKey()])
        ->and(AffiliateConversion::query()->where('affiliate_id', $fixture['affiliate']->getKey())->sole()->subject_id)->toBe((string) $second->getKey());
});

it('rejects a ticket conversion with inconsistent subject provenance', function (string $field, string $value): void {
    $fixture = seedTicketAffiliateCommissionCheckout();
    $registrationIds = array_map(static fn (Registration $registration): string => (string) $registration->getKey(), $fixture['registrations']);
    expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toHaveCount(2);

    $reference = 'ticket:'.$fixture['order']->getKey().':registration:'.$registrationIds[0];
    $conversion = AffiliateConversion::query()->where('external_reference', $reference)->sole();
    $original = $conversion->getAttribute($field);
    $conversion->forceFill([$field => $value])->save();

    $reversals = app(TicketAffiliateReversals::class);

    expect($reversals->reverse($registrationIds[0], 'Invalid conversion provenance'))->toBeNull()
        ->and($conversion->refresh()->status)->not->toBeInstanceOf(ReversedConversion::class)
        ->and(AffiliateConversion::query()->where('parent_conversion_id', $conversion->getKey())->count())->toBe(0);

    $conversion->forceFill([$field => $original])->save();

    expect($reversals->reverse($registrationIds[0], 'Verified conversion provenance'))->not->toBeNull()
        ->and($conversion->refresh()->status)->toBeInstanceOf(ReversedConversion::class);
})->with([
    'wrong subject type' => ['subject_type', User::class],
    'wrong subject key' => ['subject_key', 'wrong-registration-key'],
    'wrong source reference' => ['source_ref', 'wrong-ticket-reference'],
]);

it('does not award new ticket commissions after the event has been cancelled', function (): void {
    $fixture = seedTicketAffiliateCommissionCheckout();
    $registrationIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $fixture['registrations'],
    );
    $event = Event::query()->findOrFail($fixture['registrations'][0]->event_id);
    $event->forceFill(['status' => EventApproved::class])->save();

    new CancelEvent($event, User::factory()->create())->handle();

    expect($event->fresh()->status->getValue())->toBe('cancelled')
        ->and($fixture['registrations'][0]->fresh()->status->getValue())->toBe('confirmed')
        ->and(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->where('affiliate_id', $fixture['affiliate']->getKey())->count())->toBe(0);
});
