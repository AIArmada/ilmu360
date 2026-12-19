<?php

declare(strict_types=1);

namespace App\Features\ShareTracking;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Checkout\Runtime\StepContributor;
use AIArmada\Events\Events\EventCancelled;
use AIArmada\Events\Events\EventOccurrenceCancelled;
use AIArmada\Events\Events\EventRegistrationCancelled;
use AIArmada\Events\Events\EventRegistrationRefunded;
use AIArmada\Events\Events\EventRegistrationRejected;
use AIArmada\Events\Events\EventSessionCancelled;
use App\Features\Engagement\Api\EngagementShareOutcomes;
use App\Features\Identity\Api\SignupAttributionSourceResolver;
use App\Features\ShareTracking\Actions\BrowserSelection\LockBrowserSelectionAction;
use App\Features\ShareTracking\Actions\CommittedSignals\DrainCommittedShareSignalsAction;
use App\Features\ShareTracking\Actions\EffectReceipts\DispatchShareEffectReceiptsAction;
use App\Features\ShareTracking\Actions\GuestClaims\ClaimGuestProfileAction;
use App\Features\ShareTracking\Actions\GuestProfiles\PruneAbandonedGuestProfilesAction;
use App\Features\ShareTracking\Actions\LandingAttribution\CreateLandingAttributionAction;
use App\Features\ShareTracking\Actions\LandingAttribution\TouchPassiveNavigationAttributionAction;
use App\Features\ShareTracking\Actions\MemberProfiles\EnsureMemberAffiliateProfileAction;
use App\Features\ShareTracking\Actions\OutboundAttribution\CreateOutboundShareAttributionAction;
use App\Features\ShareTracking\Actions\Reversals\ReverseEventParticipationOutcomesAction;
use App\Features\ShareTracking\Actions\Reversals\ReverseShareOutcomeAction;
use App\Features\ShareTracking\Actions\Touchpoints\RecordOutboundShareTouchpointAction;
use App\Features\ShareTracking\Actions\Touchpoints\RecordVisitTouchpointAction;
use App\Features\ShareTracking\Api\ActiveAttribution;
use App\Features\ShareTracking\Api\ActiveGuestClaimants;
use App\Features\ShareTracking\Api\BrowserSelectionWriter;
use App\Features\ShareTracking\Api\CommittedShareSignals;
use App\Features\ShareTracking\Api\EffectReceipts;
use App\Features\ShareTracking\Api\FinancialObligationReader;
use App\Features\ShareTracking\Api\GuestClaims;
use App\Features\ShareTracking\Api\GuestProfilePruner;
use App\Features\ShareTracking\Api\GuestShareClaims;
use App\Features\ShareTracking\Api\LandingAttributionWriter;
use App\Features\ShareTracking\Api\MarkedShareAffiliateIds;
use App\Features\ShareTracking\Api\MemberAffiliateProfileWriter;
use App\Features\ShareTracking\Api\OutboundShareAttributionWriter;
use App\Features\ShareTracking\Api\OutboundShareTouchpointWriter;
use App\Features\ShareTracking\Api\OutcomeCorrections;
use App\Features\ShareTracking\Api\ParticipationAttribution;
use App\Features\ShareTracking\Api\ParticipationOutcomeReversals;
use App\Features\ShareTracking\Api\PassiveNavigationAttributionWriter;
use App\Features\ShareTracking\Api\PendingShareEffects;
use App\Features\ShareTracking\Api\SavedSearchShareOutcomes;
use App\Features\ShareTracking\Api\ShareAnalytics as ShareAnalyticsApi;
use App\Features\ShareTracking\Api\ShareOutcomeEvidenceReader;
use App\Features\ShareTracking\Api\ShareOutcomeReversals;
use App\Features\ShareTracking\Api\ShareTrackingAnalytics;
use App\Features\ShareTracking\Api\ShareTrackingContract;
use App\Features\ShareTracking\Api\SignupRecorder;
use App\Features\ShareTracking\Api\SourceAttributionReceipts;
use App\Features\ShareTracking\Api\SourceReceiptReader;
use App\Features\ShareTracking\Api\VisitTouchpointWriter;
use App\Features\ShareTracking\Contracts\ClaimRecipients;
use App\Features\ShareTracking\Contributors\ShareTrackingAccountLifecycleContributor;
use App\Features\ShareTracking\EntryPoints\Checkout\ShareCheckoutStepContributor;
use App\Features\ShareTracking\EntryPoints\Filament\Pages\ShareAnalytics;
use App\Features\ShareTracking\EntryPoints\Listeners\ReverseRegistrationShareOutcome;
use App\Features\ShareTracking\EntryPoints\Listeners\ReverseScheduleCancellationShareOutcome;
use App\Features\ShareTracking\EntryPoints\Observers\CommittedShareTouchpointObserver;
use App\Features\ShareTracking\Integrations\Auth\AffiliateSignupAttributionSourceResolver;
use App\Features\ShareTracking\Models\ShareBrowserSelection;
use App\Features\ShareTracking\Models\ShareCohortProjection;
use App\Features\ShareTracking\Models\ShareEffectReceipt;
use App\Features\ShareTracking\Models\ShareOutcomeCorrection;
use App\Features\ShareTracking\Models\ShareSignalReaderCursor;
use App\Features\ShareTracking\Models\ShareSignalReaderSkip;
use App\Features\ShareTracking\Models\ShareSourceAttributionReceipt;
use App\Features\ShareTracking\Observers\ShareOutcomeCorrectionObserver;
use App\Features\ShareTracking\Observers\ShareSourceAttributionReceiptObserver;
use App\Features\ShareTracking\Persistence\DatabaseEffectReceipts;
use App\Features\ShareTracking\Persistence\DatabaseOutcomeCorrections;
use App\Features\ShareTracking\Persistence\DatabaseSourceAttributionReceipts;
use App\Features\ShareTracking\Persistence\DatabaseSourceReceiptReader;
use App\Features\ShareTracking\Queries\AffiliateFinancialObligationReader as DatabaseFinancialObligationReader;
use App\Features\ShareTracking\Queries\ClaimRecipientLookup;
use App\Features\ShareTracking\Queries\DatabaseMarkedShareAffiliateIds;
use App\Features\ShareTracking\Queries\DatabaseShareOutcomeEvidenceReader;
use App\Features\ShareTracking\Queries\GuestClaimLookup;
use App\Features\ShareTracking\Queries\ShareAnalyticsReader;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\EngagementOutcomeRecorder;
use App\Features\ShareTracking\Services\GuestClaimScopeService;
use App\Features\ShareTracking\Services\SavedSearchOutcomeRecorder;
use App\Features\ShareTracking\Services\ShareTrackingActiveAttribution;
use App\Features\ShareTracking\Services\ShareTrackingAnalyticsService;
use App\Features\ShareTracking\Services\ShareTrackingParticipationAttribution;
use App\Features\ShareTracking\Services\ShareTrackingSignupRecorder;
use App\Platform\Admin\FilamentPageRegistry;
use App\Platform\FeatureModule;
use App\Shared\Auth\AccountLifecycleContributor;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event as EventFacade;

class FeatureServiceProvider extends FeatureModule
{
    public function boot(): void
    {
        parent::boot();

        Relation::morphMap([
            'share_browser_selection' => ShareBrowserSelection::class,
            'share_cohort_projection' => ShareCohortProjection::class,
            'share_effect_receipt' => ShareEffectReceipt::class,
            'share_signal_reader_cursor' => ShareSignalReaderCursor::class,
            'share_signal_reader_skip' => ShareSignalReaderSkip::class,
            'share_outcome_correction' => ShareOutcomeCorrection::class,
            'share_source_attribution_receipt' => ShareSourceAttributionReceipt::class,
        ]);

        AffiliateTouchpoint::observe(CommittedShareTouchpointObserver::class);
        ShareSourceAttributionReceipt::observe(ShareSourceAttributionReceiptObserver::class);
        ShareOutcomeCorrection::observe(ShareOutcomeCorrectionObserver::class);

        if (! app()->bound('share.registration_reversal.listeners.registered')) {
            EventFacade::listen(EventRegistrationCancelled::class, [ReverseRegistrationShareOutcome::class, 'handle']);
            EventFacade::listen(EventRegistrationRejected::class, [ReverseRegistrationShareOutcome::class, 'handle']);
            EventFacade::listen(EventRegistrationRefunded::class, [ReverseRegistrationShareOutcome::class, 'handle']);

            app()->instance('share.registration_reversal.listeners.registered', true);
        }

        if (! app()->bound('share.schedule_reversal.listeners.registered')) {
            EventFacade::listen(EventCancelled::class, [ReverseScheduleCancellationShareOutcome::class, 'handle']);
            EventFacade::listen(EventOccurrenceCancelled::class, [ReverseScheduleCancellationShareOutcome::class, 'handle']);
            EventFacade::listen(EventSessionCancelled::class, [ReverseScheduleCancellationShareOutcome::class, 'handle']);

            app()->instance('share.schedule_reversal.listeners.registered', true);
        }
    }

    public function register(): void
    {
        $this->app->bind(SignupAttributionSourceResolver::class, AffiliateSignupAttributionSourceResolver::class);
        $this->app->bind(GuestClaims::class, GuestClaimLookup::class);
        $this->app->bind(ClaimRecipients::class, ClaimRecipientLookup::class);
        $this->app->bind(SignupRecorder::class, ShareTrackingSignupRecorder::class);
        $this->app->bind(ParticipationAttribution::class, ShareTrackingParticipationAttribution::class);
        $this->app->bind(ActiveAttribution::class, ShareTrackingActiveAttribution::class);
        $this->app->bind(ShareAnalyticsApi::class, ShareAnalyticsReader::class);
        $this->app->bind(SavedSearchShareOutcomes::class, SavedSearchOutcomeRecorder::class);
        $this->app->bind(EngagementShareOutcomes::class, EngagementOutcomeRecorder::class);
        $this->app->singleton(ShareTrackingContract::class, AffiliatesShareTrackingService::class);
        $this->app->tag([ShareTrackingAccountLifecycleContributor::class], AccountLifecycleContributor::TAG);

        if (interface_exists(StepContributor::class)) {
            $this->app->tag(ShareCheckoutStepContributor::class, 'checkout.steps');
        }

        $this->app->make(FilamentPageRegistry::class)->register(ShareAnalytics::class);

        $this->commands([
            EntryPoints\Console\Commands\DispatchShareEffectReceiptsCommand::class,
            EntryPoints\Console\Commands\DrainCommittedShareSignalsCommand::class,
            EntryPoints\Console\Commands\PruneGuestShareProfilesCommand::class,
        ]);

        $this->app->bind(BrowserSelectionWriter::class, LockBrowserSelectionAction::class);
        $this->app->bind(CommittedShareSignals::class, DrainCommittedShareSignalsAction::class);
        $this->app->bind(EffectReceipts::class, DatabaseEffectReceipts::class);
        $this->app->bind(PendingShareEffects::class, DispatchShareEffectReceiptsAction::class);
        $this->app->bind(FinancialObligationReader::class, DatabaseFinancialObligationReader::class);
        $this->app->bind(GuestProfilePruner::class, PruneAbandonedGuestProfilesAction::class);
        $this->app->bind(GuestShareClaims::class, ClaimGuestProfileAction::class);
        $this->app->bind(ActiveGuestClaimants::class, GuestClaimScopeService::class);
        $this->app->bind(LandingAttributionWriter::class, CreateLandingAttributionAction::class);
        $this->app->bind(MarkedShareAffiliateIds::class, DatabaseMarkedShareAffiliateIds::class);
        $this->app->bind(MemberAffiliateProfileWriter::class, EnsureMemberAffiliateProfileAction::class);
        $this->app->bind(OutboundShareAttributionWriter::class, CreateOutboundShareAttributionAction::class);
        $this->app->bind(OutcomeCorrections::class, DatabaseOutcomeCorrections::class);
        $this->app->bind(ShareOutcomeReversals::class, ReverseShareOutcomeAction::class);
        $this->app->bind(ParticipationOutcomeReversals::class, ReverseEventParticipationOutcomesAction::class);
        $this->app->bind(ShareOutcomeEvidenceReader::class, DatabaseShareOutcomeEvidenceReader::class);
        $this->app->bind(SourceAttributionReceipts::class, DatabaseSourceAttributionReceipts::class);
        $this->app->bind(SourceReceiptReader::class, DatabaseSourceReceiptReader::class);
        $this->app->bind(ShareTrackingAnalytics::class, ShareTrackingAnalyticsService::class);
        $this->app->bind(OutboundShareTouchpointWriter::class, RecordOutboundShareTouchpointAction::class);
        $this->app->bind(PassiveNavigationAttributionWriter::class, TouchPassiveNavigationAttributionAction::class);
        $this->app->bind(VisitTouchpointWriter::class, RecordVisitTouchpointAction::class);
    }
}
