<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Payouts\Actions\CreatePayout;
use AIArmada\Affiliates\Features\Payouts\Actions\UpdatePayoutStatus;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Events\EventRegistrationCancelled;
use AIArmada\Events\Events\EventRegistrationRefunded;
use AIArmada\Events\Events\EventRegistrationRejected;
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
use Tests\Support\TicketAffiliateCommissionFixture;

it('records one pending conversion per paid registration from the frozen commercial attribution', function (): void {
    $fixture = TicketAffiliateCommissionFixture::create();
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

    expect($fixture['order']->owner_type)->toBeNull()
        ->and($fixture['order']->owner_id)->toBeNull()
        ->and($fixture['affiliate']->owner_id)->not->toBeNull()
        ->and($result->isSuccessful())->toBeTrue()
        ->and($resultOnRetry->isSuccessful())->toBeTrue()
        ->and(AffiliateConversion::query()->count())->toBe(2)
        ->and($conversions)->toHaveCount(2);

    foreach ($conversions as $conversion) {
        expect($conversion->owner_type)->toBe($fixture['affiliate']->owner_type)
            ->and($conversion->owner_id)->toBe($fixture['affiliate']->owner_id)
            ->and($conversion->payer_reference)->toBe('ilmu360-test-payer')
            ->and($conversion->status)->toBeInstanceOf(AIArmada\Affiliates\Features\Conversions\States\PendingConversion::class)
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

it('requires an explicit payer before recording any paid ticket commission', function (): void {
    $fixture = TicketAffiliateCommissionFixture::create();
    $registrationIds = array_map(static fn (Registration $registration): string => (string) $registration->getKey(), $fixture['registrations']);
    $affiliateId = (string) $fixture['affiliate']->getKey();
    $commissions = app(TicketAffiliateCommissions::class);
    config()->set('affiliates.accounting.single_payer_reference');

    expect(fn (): array => $commissions->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))
        ->toThrow(LogicException::class, 'Commission posting requires an explicit host-approved payer authority.')
        ->and(AffiliateConversion::query()->where('affiliate_id', $affiliateId)->count())->toBe(0)
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliateId)->count())->toBe(0);

    config()->set('affiliates.accounting.single_payer_reference', 'ilmu360-test-payer');

    expect($commissions->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toHaveCount(2)
        ->and($commissions->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toHaveCount(2)
        ->and(AffiliateConversion::query()->where('affiliate_id', $affiliateId)->where('payer_reference', 'ilmu360-test-payer')->count())->toBe(2)
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliateId)->sole()->payer_reference)->toBe('ilmu360-test-payer');
});

it('blocks commission for affiliate-owner self purchases and free registrations', function (): void {
    $selfPurchase = TicketAffiliateCommissionFixture::create(selfPurchase: true);
    $selfIds = array_map(static fn (Registration $registration): string => (string) $registration->getKey(), $selfPurchase['registrations']);

    expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $selfPurchase['session']->getKey(), $selfIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $free = TicketAffiliateCommissionFixture::create(grandTotal: 0, unitPrice: 0, discountAmount: 0, taxAmount: 0);
    $freeIds = array_map(static fn (Registration $registration): string => (string) $registration->getKey(), $free['registrations']);

    expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $free['session']->getKey(), $freeIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

it('does not pay commercial commission for a share-purpose affiliate', function (): void {
    $fixture = TicketAffiliateCommissionFixture::create(affiliatePurpose: 'share_member');
    $registrationIds = array_map(static fn (Registration $registration): string => (string) $registration->getKey(), $fixture['registrations']);

    expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);
});

it('requires frozen commercial purpose and active program membership', function (): void {
    $share = TicketAffiliateCommissionFixture::create(affiliatePurpose: 'share_member');
    $share['affiliate']->forceFill(['purpose' => null])->save();
    $shareRegistrationIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $share['registrations'],
    );

    expect(app(TicketAffiliateCommissions::class)
        ->recordForCheckout((string) $share['session']->getKey(), $shareRegistrationIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $inactiveProgram = TicketAffiliateCommissionFixture::create();
    AffiliateProgram::query()->whereKey($inactiveProgram['session']->payment_data['affiliate_commission']['affiliate_program_id'])
        ->update(['status' => 'paused']);
    $inactiveProgramIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $inactiveProgram['registrations'],
    );

    expect(app(TicketAffiliateCommissions::class)
        ->recordForCheckout((string) $inactiveProgram['session']->getKey(), $inactiveProgramIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $inactiveMembership = TicketAffiliateCommissionFixture::create();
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
        $fixture = TicketAffiliateCommissionFixture::create();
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
    $fixture = TicketAffiliateCommissionFixture::create();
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
        $fixture = TicketAffiliateCommissionFixture::create();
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
    $fixture = TicketAffiliateCommissionFixture::create();
    $registrationIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $fixture['registrations'],
    );
    $event = Event::query()->findOrFail($fixture['registrations'][0]->event_id);
    $event->forceFill(['status' => EventApproved::class])->save();

    expect(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toHaveCount(2);

    $moderator = User::factory()->create();
    $moderator->assignRole(Role::findOrCreate('admin', 'web'));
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
    $fixture = TicketAffiliateCommissionFixture::create();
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
        ->where('payer_reference', $conversion->payer_reference)
        ->sole();
    $balance->forceFill([
        'holding_minor' => 0,
        'available_minor' => (int) $conversion->commission_minor,
        'lifetime_earnings_minor' => (int) $conversion->commission_minor,
    ])->save();
    $payout = app(CreatePayout::class)->handle([(string) $conversion->getKey()]);

    expect($payout->payer_reference)->toBe($conversion->payer_reference)
        ->and($balance->payer_reference)->toBe($conversion->payer_reference);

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
    $fixture = TicketAffiliateCommissionFixture::create();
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
    $fixture = TicketAffiliateCommissionFixture::create();
    $first = $fixture['registrations'][0];
    $second = $fixture['registrations'][1];
    app(RegistrationServiceInterface::class)->cancel((string) $first->getKey(), 'Cancelled before commission recording');

    $ids = [(string) $first->getKey(), (string) $second->getKey()];
    $recorded = app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $ids);

    expect($recorded)->toBe([(string) $second->getKey()])
        ->and(AffiliateConversion::query()->where('affiliate_id', $fixture['affiliate']->getKey())->sole()->subject_id)->toBe((string) $second->getKey());
});

it('rejects a ticket conversion with inconsistent subject provenance', function (string $field, string $value): void {
    $fixture = TicketAffiliateCommissionFixture::create();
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
    $fixture = TicketAffiliateCommissionFixture::create();
    $registrationIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $fixture['registrations'],
    );
    $event = Event::query()->findOrFail($fixture['registrations'][0]->event_id);
    $event->forceFill(['status' => EventApproved::class])->save();

    $moderator = User::factory()->create();
    $moderator->assignRole(Role::findOrCreate('admin', 'web'));
    new CancelEvent($event, $moderator)->handle();

    expect($event->fresh()->status->getValue())->toBe('cancelled')
        ->and($fixture['registrations'][0]->fresh()->status->getValue())->toBe('confirmed')
        ->and(app(TicketAffiliateCommissions::class)->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds))->toBeEmpty()
        ->and(AffiliateConversion::query()->where('affiliate_id', $fixture['affiliate']->getKey())->count())->toBe(0);
});
