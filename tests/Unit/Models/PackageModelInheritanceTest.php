<?php

declare(strict_types=1);

use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Models\MemberInvitation;
use App\Features\Moderation\Models\ModerationReview;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('resolves domain models to their canonical tables', function (): void {
    $tables = [
        Event::class => 'events',
        EventSubmission::class => 'event_submissions',
        Series::class => 'event_series',
        Institution::class => 'institutions',
        MemberInvitation::class => 'membership_invitations',
        ModerationReview::class => 'moderation_actions',
        Person::class => 'persons',
        Venue::class => 'venues',
        Reference::class => 'references',
        EventCheckin::class => 'event_attendances',
        Registration::class => 'event_registrations',
        User::class => 'users',
    ];

    foreach ($tables as $model => $table) {
        expect((new $model)->getTable())->toBe($table);
    }
});
