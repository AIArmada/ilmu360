<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\Affiliates\States\Active as AffiliateActive;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateBudgetCommitmentResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource;
use App\Features\Events\Api\TicketAffiliateCommissions;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Carbon\CarbonImmutable;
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

it('blocks ticket affiliate commissions when acceptance postdates the purchase', function (): void {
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

    $commissions = app(TicketAffiliateCommissions::class);
    $record = fn (): array => $commissions->recordForCheckout((string) $fixture['session']->getKey(), $registrationIds);

    expect($record)
        ->toThrow(LogicException::class)
        ->and(AffiliateConversion::query()->where('affiliate_id', $affiliate->getKey())->count())->toBe(0);

    $policies->accept($programId, $versionId, (string) $affiliate->getKey(), (string) $affiliate->getKey(), 'host-checkout');

    expect($record)
        ->toThrow(LogicException::class)
        ->and(AffiliateConversion::query()->where('affiliate_id', $affiliate->getKey())->count())->toBe(0);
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

it('keeps the new affiliate admin resources behind native permissions for guests', function (): void {
    expect(AffiliateProgramPolicyVersionResource::canViewAny())->toBeFalse()
        ->and(AffiliateProgramPolicyVersionResource::canCreate())->toBeFalse()
        ->and(AffiliateProgramPolicyVersionResource::canEdit(new AffiliateProgramPolicyVersion))->toBeFalse()
        ->and(AffiliateProgramPolicyVersionResource::canDelete(new AffiliateProgramPolicyVersion))->toBeFalse()
        ->and(AffiliateCustomerAssignmentResource::canViewAny())->toBeFalse()
        ->and(AffiliateCustomerAssignmentResource::canCreate())->toBeFalse()
        ->and(AffiliateCustomerAssignmentResource::canEdit(new AffiliateCustomerAssignment))->toBeFalse()
        ->and(AffiliateCustomerAssignmentResource::canDelete(new AffiliateCustomerAssignment))->toBeFalse()
        ->and(AffiliateBudgetCommitmentResource::canViewAny())->toBeFalse()
        ->and(AffiliateBudgetCommitmentResource::canCreate())->toBeFalse()
        ->and(AffiliateReconciliationDiscrepancyResource::canViewAny())->toBeFalse()
        ->and(AffiliateReconciliationDiscrepancyResource::canCreate())->toBeFalse();
});
