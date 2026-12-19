<?php

declare(strict_types=1);

namespace App\Features\Rewards;

use AIArmada\Affiliates\Events\AffiliateConversionFraudConfirmed;
use AIArmada\Rewards\Contracts\RewardBenefitCatalog;
use AIArmada\Rewards\Contracts\RewardBenefitCouponFulfillment;
use AIArmada\Rewards\Contracts\RewardCorrectionKeySource;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardReadinessChecker;
use AIArmada\Rewards\Contracts\RewardReservationResolver;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Drivers\CompositeRewardSourceFactReader;
use AIArmada\Rewards\Drivers\VouchersRewardBenefitCouponFulfillment;
use AIArmada\Rewards\Features\Benefits\Actions\RewardBenefitCatalogService;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitGrant;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitItem;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAppeal;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardRecovery;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingEntry;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingSource;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use AIArmada\Rewards\Features\Finance\Queries\FundedRewardFinancialReadinessChecker;
use AIArmada\Rewards\Features\Finance\Queries\FundedRewardReadinessChecker;
use AIArmada\Rewards\Features\Points\Queries\PointLedgerRewardReservationResolver;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;
use App\Features\Rewards\Actions\Enrollment\EnrollRewardProgramMemberAction;
use App\Features\Rewards\Actions\GratitudeDigests\GratitudeDigestAction;
use App\Features\Rewards\Api\GratitudeDigest;
use App\Features\Rewards\Api\MemberEnrollment;
use App\Features\Rewards\Api\PublishedProgramVersions;
use App\Features\Rewards\EntryPoints\Listeners\QueueConfirmedShareFraudRecheck;
use App\Features\Rewards\Models\RewardDigestSlot;
use App\Features\Rewards\Policies\RewardAppealPolicy;
use App\Features\Rewards\Policies\RewardAwardPolicy;
use App\Features\Rewards\Policies\RewardBenefitGrantPolicy;
use App\Features\Rewards\Policies\RewardBenefitItemPolicy;
use App\Features\Rewards\Policies\RewardFundingEntryPolicy;
use App\Features\Rewards\Policies\RewardFundingSourcePolicy;
use App\Features\Rewards\Policies\RewardPayeePolicy;
use App\Features\Rewards\Policies\RewardPayoutRequestPolicy;
use App\Features\Rewards\Policies\RewardProgramPolicy;
use App\Features\Rewards\Policies\RewardRecoveryPolicy;
use App\Features\Rewards\Queries\ActivityRewardSourceFactReader;
use App\Features\Rewards\Queries\ReferralRewardSourceFactReader;
use App\Features\Rewards\Queries\ShareAttributionRewardSourceFactReader;
use App\Features\Rewards\Services\ShareCorrectionKeySource;
use App\Features\Rewards\Support\DigestRewardGratitudePlanner;
use App\Features\Rewards\Support\PublishedProgramVersionsAdapter;
use App\Features\Rewards\Support\Telemetry\RewardsSignalSchemaContributor;
use App\Platform\FeatureModule;
use App\Platform\Telemetry\ProductSignalsClientContext;
use App\Shared\Auth\AccountActor;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class FeatureServiceProvider extends FeatureModule
{
    public function register(): void
    {
        $this->app->singleton(
            RewardSourceFactReader::class,
            static fn (Container $app): CompositeRewardSourceFactReader => new CompositeRewardSourceFactReader([
                'activity:' => $app->make(ActivityRewardSourceFactReader::class),
                'share-outcome:' => $app->make(ShareAttributionRewardSourceFactReader::class),
                'referrals:' => $app->make(ReferralRewardSourceFactReader::class),
            ]),
        );
        $this->app->singleton(RewardCorrectionKeySource::class, ShareCorrectionKeySource::class);
        $this->commands([
            EntryPoints\Console\Commands\DispatchRewardDigestsCommand::class,
        ]);

        $this->app->bind(GratitudeDigest::class, GratitudeDigestAction::class);
        $this->app->bind(MemberEnrollment::class, EnrollRewardProgramMemberAction::class);
        $this->app->bind(PublishedProgramVersions::class, PublishedProgramVersionsAdapter::class);

        $this->app->singleton(RewardReservationResolver::class, PointLedgerRewardReservationResolver::class);
        $this->app->singleton(RewardReadinessChecker::class, FundedRewardReadinessChecker::class);
        $this->app->singleton(RewardFinancialReadinessChecker::class, FundedRewardFinancialReadinessChecker::class);
        $this->app->singleton(RewardBenefitCatalog::class, RewardBenefitCatalogService::class);
        $this->app->singleton(RewardBenefitCouponFulfillment::class, VouchersRewardBenefitCouponFulfillment::class);
        $this->app->singleton(RewardGratitudePlanner::class, DigestRewardGratitudePlanner::class);
    }

    public function boot(): void
    {
        Relation::morphMap([
            'reward_digest_slot' => RewardDigestSlot::class,
        ]);

        parent::boot();

        Event::listen(AffiliateConversionFraudConfirmed::class, QueueConfirmedShareFraudRecheck::class);

        $this->app->make(EventCatalog::class)->register('ilmu360.rewards', ['trusted'], (new RewardsSignalSchemaContributor)->schemas(), ProductSignalsClientContext::catalogProperties());

        Gate::policy(RewardAppeal::class, RewardAppealPolicy::class);
        Gate::policy(RewardAward::class, RewardAwardPolicy::class);
        Gate::policy(RewardBenefitGrant::class, RewardBenefitGrantPolicy::class);
        Gate::policy(RewardBenefitItem::class, RewardBenefitItemPolicy::class);
        Gate::policy(RewardFundingEntry::class, RewardFundingEntryPolicy::class);
        Gate::policy(RewardFundingSource::class, RewardFundingSourcePolicy::class);
        Gate::policy(RewardPayee::class, RewardPayeePolicy::class);
        Gate::policy(RewardPayoutRequest::class, RewardPayoutRequestPolicy::class);
        Gate::policy(RewardProgram::class, RewardProgramPolicy::class);
        Gate::policy(RewardRecovery::class, RewardRecoveryPolicy::class);

        Gate::define('reward-platform', static fn (mixed $actor): bool => $actor instanceof AccountActor
            && $actor->hasAnyGlobalRole(['super_admin', 'admin']));

        Gate::define('reward-fraud-steward', static fn (mixed $actor): bool => $actor instanceof AccountActor
            && $actor->hasAnyGlobalRole(['super_admin', 'moderator']));
    }
}
