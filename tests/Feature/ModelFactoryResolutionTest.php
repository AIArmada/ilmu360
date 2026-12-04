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
    expect(Event::factory())->toBeInstanceOf(EventFactory::class);
    expect(EventChangeAnnouncement::factory())->toBeInstanceOf(EventChangeAnnouncementFactory::class);
    expect(EventSubmission::factory())->toBeInstanceOf(EventSubmissionFactory::class);
    expect(Series::factory())->toBeInstanceOf(SeriesFactory::class);
    expect(MembershipApplication::factory())->toBeInstanceOf(MembershipApplicationFactory::class);
    expect(ModerationReview::factory())->toBeInstanceOf(ModerationReviewFactory::class);
    expect(Person::factory())->toBeInstanceOf(PersonFactory::class);
    expect(Venue::factory())->toBeInstanceOf(VenueFactory::class);
    expect(Reference::factory())->toBeInstanceOf(ReferenceFactory::class);
    expect(EventCheckin::factory())->toBeInstanceOf(EventCheckinFactory::class);
    expect(Registration::factory())->toBeInstanceOf(RegistrationFactory::class);
    expect(Report::factory())->toBeInstanceOf(ReportFactory::class);
    expect(SavedSearch::factory())->toBeInstanceOf(SavedSearchFactory::class);
});
