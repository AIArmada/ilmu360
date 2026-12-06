<?php

use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\DonationChannels\Models\DonationBank;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Models\MediaLink;
use App\Features\Events\Models\Series;
use App\Features\Feedback\Models\AppFeedback;
use App\Features\Feedback\Models\AppFeedbackMessage;
use App\Features\Identity\Models\SignupAttribution;
use App\Features\Identity\Models\SocialAccount;
use App\Features\Inspirations\Models\Inspiration;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Moderation\Models\ModerationReview;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Features\Reports\Models\Report;
use App\Features\ShareTracking\Models\ShareBrowserSelection;
use App\Features\ShareTracking\Models\ShareEffectReceipt;
use App\Features\ShareTracking\Models\ShareOutcomeCorrection;
use App\Features\ShareTracking\Models\ShareSourceAttributionReceipt;
use Database\Factories\AppFeedbackFactory;
use Database\Factories\AppFeedbackMessageFactory;
use Database\Factories\ContributionRequestFactory;
use Database\Factories\DonationBankFactory;
use Database\Factories\DonationChannelFactory;
use Database\Factories\EventChangeAnnouncementFactory;
use Database\Factories\EventCheckinFactory;
use Database\Factories\EventFactory;
use Database\Factories\EventSubmissionFactory;
use Database\Factories\InspirationFactory;
use Database\Factories\InstitutionFactory;
use Database\Factories\MediaLinkFactory;
use Database\Factories\MembershipApplicationFactory;
use Database\Factories\ModerationReviewFactory;
use Database\Factories\PersonFactory;
use Database\Factories\ReferenceFactory;
use Database\Factories\RegistrationFactory;
use Database\Factories\ReportFactory;
use Database\Factories\SavedSearchFactory;
use Database\Factories\SeriesFactory;
use Database\Factories\ShareBrowserSelectionFactory;
use Database\Factories\ShareEffectReceiptFactory;
use Database\Factories\ShareOutcomeCorrectionFactory;
use Database\Factories\ShareSourceAttributionReceiptFactory;
use Database\Factories\SignupAttributionFactory;
use Database\Factories\SocialAccountFactory;
use Database\Factories\VenueFactory;

it('resolves application factories for Commerce model subclasses', function (): void {
    expect(Event::factory())->toBeInstanceOf(EventFactory::class)
        ->and(EventChangeAnnouncement::factory())->toBeInstanceOf(EventChangeAnnouncementFactory::class)
        ->and(EventSubmission::factory())->toBeInstanceOf(EventSubmissionFactory::class)
        ->and(Series::factory())->toBeInstanceOf(SeriesFactory::class)
        ->and(MembershipApplication::factory())->toBeInstanceOf(MembershipApplicationFactory::class)
        ->and(ModerationReview::factory())->toBeInstanceOf(ModerationReviewFactory::class)
        ->and(Person::factory())->toBeInstanceOf(PersonFactory::class)
        ->and(Venue::factory())->toBeInstanceOf(VenueFactory::class)
        ->and(Reference::factory())->toBeInstanceOf(ReferenceFactory::class)
        ->and(EventCheckin::factory())->toBeInstanceOf(EventCheckinFactory::class)
        ->and(Registration::factory())->toBeInstanceOf(RegistrationFactory::class)
        ->and(Report::factory())->toBeInstanceOf(ReportFactory::class)
        ->and(SavedSearchFactory::new()->modelName())->toBe(SavedSearch::class);
});

it('resolves model and factory classes for standalone model attributes', function (): void {
    expect(ContributionRequest::factory())->toBeInstanceOf(ContributionRequestFactory::class)
        ->and(ContributionRequest::factory()->modelName())->toBe(ContributionRequest::class)
        ->and(DonationBank::factory())->toBeInstanceOf(DonationBankFactory::class)
        ->and(DonationBank::factory()->modelName())->toBe(DonationBank::class)
        ->and(DonationChannel::factory())->toBeInstanceOf(DonationChannelFactory::class)
        ->and(DonationChannel::factory()->modelName())->toBe(DonationChannel::class)
        ->and(MediaLink::factory())->toBeInstanceOf(MediaLinkFactory::class)
        ->and(MediaLink::factory()->modelName())->toBe(MediaLink::class)
        ->and(AppFeedback::factory())->toBeInstanceOf(AppFeedbackFactory::class)
        ->and(AppFeedback::factory()->modelName())->toBe(AppFeedback::class)
        ->and(AppFeedbackMessage::factory())->toBeInstanceOf(AppFeedbackMessageFactory::class)
        ->and(AppFeedbackMessage::factory()->modelName())->toBe(AppFeedbackMessage::class)
        ->and(SignupAttribution::factory())->toBeInstanceOf(SignupAttributionFactory::class)
        ->and(SignupAttribution::factory()->modelName())->toBe(SignupAttribution::class)
        ->and(SocialAccount::factory())->toBeInstanceOf(SocialAccountFactory::class)
        ->and(SocialAccount::factory()->modelName())->toBe(SocialAccount::class)
        ->and(Inspiration::factory())->toBeInstanceOf(InspirationFactory::class)
        ->and(Inspiration::factory()->modelName())->toBe(Inspiration::class)
        ->and(Institution::factory())->toBeInstanceOf(InstitutionFactory::class)
        ->and(Institution::factory()->modelName())->toBe(Institution::class)
        ->and(ShareBrowserSelection::factory())->toBeInstanceOf(ShareBrowserSelectionFactory::class)
        ->and(ShareBrowserSelection::factory()->modelName())->toBe(ShareBrowserSelection::class)
        ->and(ShareEffectReceipt::factory())->toBeInstanceOf(ShareEffectReceiptFactory::class)
        ->and(ShareEffectReceipt::factory()->modelName())->toBe(ShareEffectReceipt::class)
        ->and(ShareOutcomeCorrection::factory())->toBeInstanceOf(ShareOutcomeCorrectionFactory::class)
        ->and(ShareOutcomeCorrection::factory()->modelName())->toBe(ShareOutcomeCorrection::class)
        ->and(ShareSourceAttributionReceipt::factory())->toBeInstanceOf(ShareSourceAttributionReceiptFactory::class)
        ->and(ShareSourceAttributionReceipt::factory()->modelName())->toBe(ShareSourceAttributionReceipt::class);
});
