<?php

declare(strict_types=1);

namespace Tests\Support;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active as AffiliateActive;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationItem;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\States\Processing;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use App\Features\Events\Models\Event;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;

final class TicketAffiliateCommissionFixture
{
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
    public static function create(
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
}
