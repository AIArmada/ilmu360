<?php

use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Models\Series;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Moderation\Models\ModerationReview;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Features\Reports\Models\Report;
use App\Features\SavedSearches\Models\SavedSearch;
use Database\Factories\EventChangeAnnouncementFactory;
use Database\Factories\EventCheckinFactory;
use Database\Factories\EventFactory;
use Database\Factories\EventSubmissionFactory;
use Database\Factories\MembershipApplicationFactory;
use Database\Factories\ModerationReviewFactory;
use Database\Factories\PersonFactory;
use Database\Factories\ReferenceFactory;
use Database\Factories\RegistrationFactory;
use Database\Factories\ReportFactory;
use Database\Factories\SavedSearchFactory;
use Database\Factories\SeriesFactory;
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
        ->and(SavedSearch::factory())->toBeInstanceOf(SavedSearchFactory::class);
});
