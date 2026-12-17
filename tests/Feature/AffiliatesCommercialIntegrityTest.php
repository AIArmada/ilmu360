<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active as AffiliateActive;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateBudgetCommitmentResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource;
use App\Features\Events\EntryPoints\Checkout\RecordTicketAffiliateCommissionsStep;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\TicketAffiliateCommissionFixture;

function commercialIntegrityAffiliate(User $owner): Affiliate
{
    $affiliate = new Affiliate;
    $affiliate->forceFill([
        'code' => 'CI-'.mb_strtoupper(Str::random(8)),
        'name' => 'Commercial Integrity Affiliate',
        'status' => AffiliateActive::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'MYR',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    return $affiliate;
}

it('creates the canonical commercial integrity tables on a fresh install', function (): void {
    foreach ([
        'program_policy_versions',
        'policy_acceptances',
        'customer_assignments',
        'conversion_lines',
        'budget_commitments',
        'conversion_decisions',
        'reconciliation_discrepancies',
    ] as $key) {
        expect(Schema::hasTable((string) config('affiliates.database.tables.'.$key)))->toBeTrue();
    }
});

it('keeps the paid buyer order intact when ticket policy acceptance is missing or late', function (): void {
    $fixture = TicketAffiliateCommissionFixture::create();
    $affiliate = $fixture['affiliate'];
    $registrationIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $fixture['registrations'],
    );
    $programId = (string) $fixture['session']->payment_data['affiliate_commission']['affiliate_program_id'];

    $policies = app(ProgramPolicyAdministration::class);
    $versionId = $policies->createDraft($programId, [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $policies->activate($versionId, CarbonImmutable::now()->subDay());

    $session = $fixture['session']->fresh();
    CheckoutSessionStore::setStepData($session, 'create_event_registrations', ['registration_ids' => $registrationIds]);

    $step = app(RecordTicketAffiliateCommissionsStep::class);

    expect($step->handle($session)->isSuccessful())->toBeTrue()
        ->and($fixture['order']->fresh()->isPaid())->toBeTrue()
        ->and(AffiliateConversion::query()->where('affiliate_id', $affiliate->getKey())->count())->toBe(0);

    $affiliateOwner = User::query()->findOrFail($affiliate->owner_id);
    $stranger = User::factory()->create();

    expect(fn () => OwnerContext::withOwner($stranger, fn () => $policies->accept(
        $programId,
        $versionId,
        (string) $affiliate->getKey(),
        (string) $affiliate->getKey(),
        'host-checkout',
    )))->toThrow(AuthorizationException::class);

    CarbonImmutable::setTestNow($fixture['order']->paid_at->addHour());

    try {
        OwnerContext::withOwner($affiliateOwner, fn () => $policies->accept(
            $programId,
            $versionId,
            (string) $affiliate->getKey(),
            (string) $affiliate->getKey(),
            'host-checkout',
        ));
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect($step->handle($session->fresh())->isSuccessful())->toBeTrue()
        ->and($fixture['order']->fresh()->isPaid())->toBeTrue()
        ->and(AffiliateConversion::query()->where('affiliate_id', $affiliate->getKey())->count())->toBe(0);
});

it('records ticket commissions at policy terms when acceptance precedes the purchase', function (): void {
    $fixture = TicketAffiliateCommissionFixture::create();
    $affiliate = $fixture['affiliate'];
    $registrationIds = array_map(
        static fn (Registration $registration): string => (string) $registration->getKey(),
        $fixture['registrations'],
    );
    $programId = (string) $fixture['session']->payment_data['affiliate_commission']['affiliate_program_id'];

    $policies = app(ProgramPolicyAdministration::class);
    $versionId = $policies->createDraft($programId, [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $policies->activate($versionId, CarbonImmutable::now()->subDay());

    AffiliateProgramMembership::query()
        ->where('affiliate_id', $affiliate->getKey())
        ->where('program_id', $programId)
        ->update(['approved_at' => $fixture['order']->paid_at->subHours(2)]);

    $affiliateOwner = User::query()->findOrFail($affiliate->owner_id);

    CarbonImmutable::setTestNow($fixture['order']->paid_at->subHour());

    try {
        OwnerContext::withOwner($affiliateOwner, fn () => $policies->accept(
            $programId,
            $versionId,
            (string) $affiliate->getKey(),
            (string) $affiliate->getKey(),
            'host-checkout',
        ));
    } finally {
        CarbonImmutable::setTestNow();
    }

    $session = $fixture['session']->fresh();
    CheckoutSessionStore::setStepData($session, 'create_event_registrations', ['registration_ids' => $registrationIds]);

    expect(app(RecordTicketAffiliateCommissionsStep::class)->handle($session)->isSuccessful())->toBeTrue();

    $conversions = AffiliateConversion::query()->where('affiliate_id', $affiliate->getKey())->get();

    expect($conversions)->toHaveCount(2);

    foreach ($conversions as $conversion) {
        expect($conversion->program_policy_version_id)->toBe($versionId)
            ->and($conversion->commission_minor)->toBe((int) round($conversion->subtotal_minor * 0.2));
    }
});

it('requires consent evidence and isolates customer assignments to the owning merchant', function (): void {
    config()->set('affiliates.owner.enabled', true);

    $owner = User::factory()->create();
    $foreignOwner = User::factory()->create();
    $customer = User::factory()->create();
    $affiliate = OwnerContext::withOwner($owner, fn (): Affiliate => commercialIntegrityAffiliate($owner));

    $assignmentId = OwnerContext::withOwner($owner, function () use ($affiliate, $customer): string {
        $admin = app(CustomerAssignmentAdministration::class);

        expect(fn (): string => $admin->assign((string) $affiliate->getKey(), null, User::class, (string) $customer->getKey()))
            ->toThrow(InvalidArgumentException::class);

        return $admin->assign((string) $affiliate->getKey(), null, User::class, (string) $customer->getKey(), [
            'consent' => [
                'given_at' => CarbonImmutable::now()->subDay()->toIso8601String(),
                'source' => 'host-checkout',
            ],
        ]);
    });

    $persisted = OwnerContext::withOwner($owner, fn (): AffiliateCustomerAssignment => AffiliateCustomerAssignment::query()->findOrFail($assignmentId));

    expect($persisted->owner_type)->toBe($owner->getMorphClass())
        ->and((string) $persisted->owner_id)->toBe((string) $owner->getKey())
        ->and(OwnerContext::withOwner($foreignOwner, static fn (): ?object => app(CustomerAssignmentReader::class)->activeFor(User::class, (string) $customer->getKey(), null)))->toBeNull()
        ->and(OwnerContext::withOwner($owner, static fn (): ?object => app(CustomerAssignmentReader::class)->activeFor(User::class, (string) $customer->getKey(), null))?->id)->toBe($assignmentId);
});

it('registers enabled commercial integrity resources on the admin panel for authorized staff only', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('admin');

    $this->actingAs($administrator)
        ->get(AffiliateCustomerAssignmentResource::getUrl(panel: 'admin'))
        ->assertOk();

    expect(array_values(Filament::getPanel('admin')->getResources()))
        ->toContain(AffiliateCustomerAssignmentResource::class)
        ->not->toContain(AffiliateProgramPolicyVersionResource::class)
        ->not->toContain(AffiliateReconciliationDiscrepancyResource::class)
        ->not->toContain(AffiliateBudgetCommitmentResource::class);

    $unauthorized = User::factory()->create();

    $this->actingAs($unauthorized)
        ->get(AffiliateCustomerAssignmentResource::getUrl(panel: 'admin'))
        ->assertForbidden();
});
