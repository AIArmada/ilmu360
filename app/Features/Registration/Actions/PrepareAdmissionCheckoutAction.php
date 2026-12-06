<?php

declare(strict_types=1);

namespace App\Features\Registration\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionReader;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Cart\Cart;
use AIArmada\Checkout\Actions\FreezeCheckoutIntentAction;
use AIArmada\Checkout\Data\CheckoutIntentData;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Events\Features\Commerce\Actions\PrepareAdmissionCheckoutAction as PreparePackageAdmissionCheckout;
use AIArmada\Events\Features\Commerce\Api\AdmissionCheckoutRequest;
use AIArmada\Events\Features\Registrations\Actions\MergeEventRegistrationMetadataAction;
use AIArmada\Events\Features\Registrations\Data\RegistrationCheckoutMetadata;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use App\Features\Registration\Api\AdmissionCheckout;
use App\Features\Registration\Api\AdmissionRegistration;
use App\Features\Registration\Support\EventCommerceModes;
use App\Features\ShareTracking\Api\ActiveAttribution;
use App\Platform\Models\MorphModelResolver;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Owns paid admission checkout preparation.
 *
 * The root checkout transport keeps the Livewire page, the provider payment
 * handoff and the post-payment redirect/result flow. This action resolves
 * caller identities through morph aliases, revalidates the checkout start
 * guards, builds the package cart and checkout session, and freezes the
 * affiliate and share decisions the payment callback inherits. Carts,
 * checkout sessions and affiliate tables stay package-canonical and
 * unclaimed.
 */
final readonly class PrepareAdmissionCheckoutAction implements AdmissionCheckout
{
    public function __construct(
        private PreparePackageAdmissionCheckout $prepareCheckout,
        private FreezeCheckoutIntentAction $freezeIntent,
        private CheckoutServiceInterface $checkoutService,
        private ActiveAttribution $activeAttribution,
        private AttributionConversionReader $attributionConversions,
        private AffiliateProfileReader $affiliateProfiles,
        private MergeEventRegistrationMetadataAction $freeCheckoutMetadata,
        private AdmissionRegistration $admissions,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $agreement
     * @return array{registrations: list<array{registration_id: string, created: bool}>, primary_registration_id: string|null}
     */
    public function registerFree(
        string $eventId,
        array $participants,
        string $buyerId,
        array $agreement,
        string $idempotencyKey,
        ?object $request = null,
    ): array {
        return DB::transaction(function () use ($eventId, $participants, $buyerId, $agreement, $idempotencyKey, $request): array {
            $result = $this->admissions->registerFree(
                eventId: $eventId,
                participants: $participants,
                registrantId: $buyerId,
                options: ['with_pass' => true, 'idempotency_key' => $idempotencyKey],
                request: $request,
            );

            $createdIds = array_column(array_values(array_filter(
                $result['registrations'],
                static fn (array $registration): bool => $registration['created'],
            )), 'registration_id');

            if ($createdIds !== []) {
                OwnerContext::withOwner(null, fn () => $this->freeCheckoutMetadata->handle(
                    $eventId,
                    $createdIds,
                    new RegistrationCheckoutMetadata((string) Str::uuid(), $agreement),
                ));
            }

            if ($result['primary_registration_id'] === null) {
                throw new RuntimeException('No registration was created.');
            }

            return $result;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $agreement
     * @return array{session_id: string, created: bool, status: string, payment_redirect_url: string|null}
     */
    public function prepare(
        string $eventId,
        string $ticketTypeId,
        int $quantity,
        array $participants,
        string $buyerId,
        array $agreement = [],
        ?string $discountCode = null,
        ?string $idempotencyKey = null,
        ?object $request = null,
    ): array {
        foreach ([$eventId, $ticketTypeId, $buyerId] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid checkout identifier.');
            }
        }

        $eventClass = MorphModelResolver::resolve('event');
        $userClass = MorphModelResolver::resolve('user');

        $event = $eventClass::query()->findOrFail($eventId);

        /** @var Model $buyer */
        $buyer = $userClass::query()->findOrFail($buyerId);

        $ticketType = TicketType::query()->with('ticketable')->findOrFail($ticketTypeId);

        $session = $this->handle(
            event: $event,
            ticketType: $ticketType,
            quantity: $quantity,
            participants: $participants,
            buyer: $buyer,
            agreement: $agreement,
            discountCode: $discountCode,
            idempotencyKey: $idempotencyKey,
            request: $request,
        );

        return [
            'session_id' => (string) $session->getKey(),
            'created' => $session->wasRecentlyCreated,
            'status' => $session->status->name(),
            'payment_redirect_url' => $session->payment_redirect_url,
        ];
    }

    /**
     * @param  \App\Features\Events\Models\Event  $event
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $agreement
     */
    private function handle(
        PackageEvent $event,
        TicketType $ticketType,
        int $quantity,
        array $participants,
        Model $buyer,
        array $agreement = [],
        ?string $discountCode = null,
        ?string $idempotencyKey = null,
        ?object $request = null,
    ): CheckoutSession {
        if (! (bool) config('events.features.commerce.checkout.enabled', true)) {
            throw new InvalidArgumentException('Event checkout is not available.');
        }

        $intent = new AdmissionCheckoutRequest($quantity, $participants, $agreement, $discountCode, $idempotencyKey);
        $supported = config('events.features.commerce.supported_currencies', ['MYR']);

        if (! is_array($supported)) {
            throw new RuntimeException('Supported event checkout currencies must be configured.');
        }

        return $event->getConnection()->transaction(function () use ($event, $ticketType, $buyer, $intent, $supported, $request): CheckoutSession {
            /** @var \App\Features\Events\Models\Event $locked */
            $locked = $event->newQuery()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isRegistrationAvailable()) {
                throw new InvalidArgumentException('Registration for this event is closed.');
            }

            $prepared = $this->prepareCheckout->handle(
                (string) $locked->getKey(),
                $ticketType,
                $buyer,
                $intent,
                (string) config('events.features.commerce.checkout.cart_instance', 'event-checkout'),
                array_values(array_filter($supported, is_string(...))),
                (string) config('checkout.defaults.currency', 'MYR'),
                EventCommerceModes::publicPaidCheckoutEnabled(),
                (int) config('events.features.commerce.checkout.max_participants', 10),
            );

            if ($prepared->intent instanceof CheckoutSession) {
                return $prepared->intent;
            }

            return $this->createCheckoutSession(
                $locked,
                $ticketType,
                $buyer,
                $intent,
                $prepared->intent,
                $prepared->currency,
                $prepared->fingerprint,
                $request,
            );
        }, 3);
    }

    private function createCheckoutSession(
        PackageEvent $event,
        TicketType $ticketType,
        Model $buyer,
        AdmissionCheckoutRequest $intent,
        Cart $cart,
        string $currency,
        string $fingerprint,
        ?object $request,
    ): CheckoutSession {
        $cartId = $cart->getId();

        if ($cartId === null) {
            throw new InvalidArgumentException('Unable to create the event checkout cart.');
        }

        $connectionIdentity = spl_object_id((new AffiliateAttribution)->getConnection());
        $affiliateAttribution = $this->attributionConversions->active(
            null,
            $cart->getIdentifier(),
            $cart->instance(),
            $connectionIdentity,
        );
        $commercialPurpose = false;
        if ($affiliateAttribution instanceof \AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionRecord) {
            $profile = $this->affiliateProfiles->find(
                $affiliateAttribution->affiliateId,
                $connectionIdentity,
                includeGlobal: true,
            );
            $commercialPurpose = $profile instanceof \AIArmada\Affiliates\Features\Identity\Api\AffiliateProfile && $profile->commercial;
        }
        $session = $this->checkoutService->startCheckout($cartId);

        $attributionId = $this->activeAttribution->resolveId($request);
        $occurredAt = $session->created_at instanceof CarbonInterface ? $session->created_at : now();

        $paymentData = [];
        $paymentData['event_checkout'] = [
            'event_id' => (string) $event->getKey(),
            'ticket_type_id' => (string) $ticketType->getKey(),
            'agreement' => $intent->agreement,
            'idempotency_key' => $intent->idempotencyKey,
            'fingerprint' => $fingerprint,
        ];
        $paymentData['share_provenance'] = [
            'intent_id' => (string) $session->getKey(),
            'attribution_id' => $attributionId,
            'occurred_at' => $occurredAt->toIso8601String(),
        ];
        $paymentData['affiliate_commission'] = [
            'strategy' => 'registration_lines',
            'attribution_id' => $affiliateAttribution?->id,
            'affiliate_id' => $affiliateAttribution?->affiliateId,
            'affiliate_program_id' => $affiliateAttribution?->affiliateProgramId,
            'owner_type' => $affiliateAttribution?->ownerType,
            'owner_id' => $affiliateAttribution?->ownerId,
            'commercial_purpose' => $commercialPurpose,
            'captured_at' => $occurredAt->toIso8601String(),
        ];

        $this->freezeIntent->handle($session, new CheckoutIntentData(
            actorType: $buyer->getMorphClass(),
            actorId: (string) $buyer->getKey(),
            currency: $currency,
            billing: array_filter([
                'name' => $buyer->getAttribute('name'),
                'email' => $buyer->getAttribute('email'),
                'phone' => $buyer->getAttribute('phone'),
            ], static fn (mixed $value): bool => is_string($value) && trim($value) !== ''),
            paymentGateway: (string) config('checkout.payment.default_gateway', 'cashier-chip'),
            context: $paymentData,
        ));

        return $session;
    }
}
