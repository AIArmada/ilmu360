<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Queries;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutHold;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutMethod;
use App\Features\ShareTracking\Api\FinancialObligationReader as FinancialObligationReaderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

final readonly class AffiliateFinancialObligationReader implements FinancialObligationReaderContract
{
    public function hasNonConversionFinancialRecords(string $affiliateId): bool
    {
        foreach ($this->financialQueries() as [$query, $column]) {
            if ($query->where($column, $affiliateId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Builder<Affiliate>  $affiliates
     * @return Builder<Affiliate>
     */
    public function withoutNonConversionFinancialRecords(Builder $affiliates): Builder
    {
        $affiliateKey = $affiliates->getModel()->getQualifiedKeyName();

        foreach ($this->financialQueries() as [$query, $column]) {
            $affiliates->whereNotExists($query->selectRaw('1')->whereColumn($column, $affiliateKey));
        }

        return $affiliates;
    }

    /** @return list<array{QueryBuilder, string}> */
    private function financialQueries(): array
    {
        $payouts = AffiliatePayout::query()
            ->where('payee_type', (new Affiliate)->getMorphClass());
        $methods = AffiliatePayoutMethod::query();
        $holds = AffiliatePayoutHold::query();
        $balances = AffiliateBalance::query()
            ->where(function (Builder $query): void {
                $query->where('holding_minor', '!=', 0)
                    ->orWhere('available_minor', '!=', 0)
                    ->orWhere('lifetime_earnings_minor', '!=', 0);
            });

        return [
            [$payouts->toBase(), $payouts->getModel()->qualifyColumn('payee_id')],
            [$methods->toBase(), $methods->getModel()->qualifyColumn('affiliate_id')],
            [$holds->toBase(), $holds->getModel()->qualifyColumn('affiliate_id')],
            [$balances->toBase(), $balances->getModel()->qualifyColumn('affiliate_id')],
        ];
    }
}
