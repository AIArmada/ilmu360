<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Changes\Models\EventChangeLog;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Actions\Submission\EnsureSubmissionApprovalRequestAction;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * @return array{occurrence: EventOccurrence, session: EventSession, registration: Registration, participant: mixed, attendance: EventAttendance, change_log: EventChangeLog, pass: Pass}
 */
function urusBrowserEventGraph(Event $event, string $prefix): array
{
    $occurrence = EventOccurrence::factory()->for($event)->create([
        'title' => $prefix.' Occurrence',
        'slug' => Str::slug($prefix).'-occurrence-'.Str::lower(Str::random(5)),
    ]);

    $session = EventSession::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'title' => $prefix.' Session',
        'slug' => Str::slug($prefix).'-session-'.Str::lower(Str::random(5)),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'scheduled',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'sort_order' => 1,
    ]);

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant($prefix.' Participant', Str::slug($prefix).'@example.test')
        ->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();

    $attendance = EventAttendance::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'event_registration_id' => $registration->getKey(),
        'attendance_type' => 'in_person',
        'checked_in_at' => now(),
    ]);

    $changeLog = EventChangeLog::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'subject_type' => 'event',
        'subject_id' => (string) $event->getKey(),
        'change_type' => 'updated',
        'change_category' => 'details',
        'impact_level' => 'minor',
        'visibility' => 'public',
        'changed_at' => now(),
    ]);

    $pass = Pass::factory()->forHost($event)->create([
        'registration_type' => $registration->getMorphClass(),
        'registration_id' => $registration->getKey(),
    ]);

    PassHolder::factory()->create([
        'pass_id' => $pass->getKey(),
        'holder_type' => $participant->getMorphClass(),
        'holder_id' => $participant->getKey(),
    ]);

    return [
        'occurrence' => $occurrence,
        'session' => $session,
        'registration' => $registration,
        'participant' => $participant,
        'attendance' => $attendance,
        'change_log' => $changeLog,
        'pass' => $pass,
    ];
}

it('walks a multi-membership user through scoped urus workspaces and views in a real browser', function (): void {
    $user = User::factory()->create([
        'name' => 'Workspace User',
        'email' => 'workspace-user@example.test',
    ]);
    $other = User::factory()->create();

    $alpha = Institution::factory()->create(['name' => 'Alpha Institute', 'status' => 'verified']);
    $beta = Institution::factory()->create(['name' => 'Beta Institute', 'status' => 'verified']);
    $speaker = Person::factory()->create(['name' => 'Dr Speaker', 'status' => 'verified']);
    $outside = Institution::factory()->create(['name' => 'Outside Institute', 'status' => 'verified']);

    addTestMember($alpha, $user, MemberRole::Owner);
    addTestMember($beta, $user, MemberRole::Viewer);
    addTestMember($speaker, $user, MemberRole::Admin);

    $reference = Reference::factory()->create(['title' => 'Browser Reference', 'slug' => 'browser-reference', 'status' => 'verified']);
    addTestMember($reference, $user, MemberRole::Admin);

    $organization = CreateOrganizationAction::make()->handle($user, ['name' => 'Browser Organization']);

    $alphaEvent = Event::factory()->create([
        'title' => 'Alpha Workspace Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
    ]);
    $alphaEvent->setPrimaryOrganizer($alpha);
    $alphaGraph = urusBrowserEventGraph($alphaEvent, 'Alpha');

    $betaEvent = Event::factory()->create([
        'title' => 'Beta Workspace Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'institution_id' => (string) $beta->getKey(),
    ]);

    $speakerEvent = Event::factory()->create([
        'title' => 'Speaker Workspace Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
    ]);
    $speakerEvent->setPrimaryOrganizer($speaker);

    $organizationEvent = Event::factory()->create([
        'title' => 'Organization Workspace Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'owner_type' => $organization->getMorphClass(),
        'owner_id' => (string) $organization->getKey(),
    ]);

    $outsideEvent = Event::factory()->create([
        'title' => 'Outside Workspace Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
    ]);
    $outsideEvent->setPrimaryOrganizer($outside);

    $alphaPending = Event::factory()->create([
        'title' => 'Alpha Pending Approval',
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $alphaPending->setPrimaryOrganizer($alpha);
    $alphaSubmission = EventSubmission::factory()->for($alphaPending)->create();
    OwnerContext::withOwner(null, fn () => app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $alphaSubmission->getKey()));

    $speakerPending = Event::factory()->create([
        'title' => 'Speaker Pending Approval',
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $speakerPending->setPrimaryOrganizer($speaker);
    EventSubmission::factory()->for($speakerPending)->create();

    $contribution = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $alphaEvent->getMorphClass(),
        'entity_id' => (string) $alphaEvent->getKey(),
        'proposer_id' => $other->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => ['title' => 'Alpha Workspace Event Updated'],
    ]);

    $alphaTenant = urusTenantForSubject($alpha);
    $betaTenant = urusTenantForSubject($beta);
    $speakerTenant = urusTenantForSubject($speaker);
    $organizationTenant = urusTenantForSubject($organization);
    $referenceTenant = urusTenantForSubject($reference);

    $page = visit('/urus/login')
        ->type('input[type="email"]', $user->email)
        ->type('input[type="password"]', 'password')
        ->submit()
        ->waitForText('Dashboard')
        ->assertPathIs('/urus/'.$alphaTenant->getKey().'/dashboard')
        ->assertSeeIn('nav.fi-topbar button.fi-tenant-menu-trigger', 'Alpha Institute')
        ->assertSee('Events Needing Approval')
        ->assertSee('Alpha Pending Approval')
        ->assertDontSee('Speaker Pending Approval')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-alpha-dashboard');

    $page->navigate('/urus/'.$alphaTenant->getKey().'/events/create')
        ->waitForText('Primary organizer')
        ->assertSee('Primary organizer')
        ->assertDontSee('From Template')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-alpha-create-event');

    $page->navigate('/urus/'.$alphaTenant->getKey().'/events')
        ->waitForText('Alpha Workspace Event')
        ->assertSee('Alpha Workspace Event')
        ->assertSee('Alpha Pending Approval')
        ->assertDontSee('Beta Workspace Event')
        ->assertDontSee('Speaker Workspace Event')
        ->assertDontSee('Organization Workspace Event')
        ->assertDontSee('Outside Workspace Event')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/events/'.$alphaEvent->getKey())
        ->waitForText('Alpha Workspace Event')
        ->assertSee('Alpha Workspace Event')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/events/'.$alphaEvent->getKey().'/edit')
        ->waitForText('Primary organizer')
        ->assertSee('Alpha Workspace Event')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/events/public-preview/'.$alphaEvent->getKey())
        ->waitForText('Alpha Workspace Event')
        ->assertSee('Event Details')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-alpha-public-preview');

    $page->navigate('/urus/'.$alphaTenant->getKey().'/event-occurrences')
        ->waitForText('Alpha Occurrence')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/event-sessions')
        ->waitForText('Alpha Session')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/event-registrations')
        ->waitForText($alphaGraph['registration']->registration_no)
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/event-registration-participants')
        ->waitForText('Alpha Participant')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/event-attendances')
        ->waitForText('Alpha Workspace Event')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/event-change-logs')
        ->waitForText('Alpha Workspace Event')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/events/approvals')
        ->waitForText((string) $alphaSubmission->getKey())
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/events/check-in')
        ->waitForText($alphaGraph['pass']->pass_no)
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/contribution-requests')
        ->waitForText('Alpha Workspace Event')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/contribution-requests/'.$contribution->getKey())
        ->waitForText('Alpha Workspace Event')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/institutions')
        ->waitForText('Alpha Institute')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/institutions/'.$alpha->getKey())
        ->waitForText('Alpha Institute')
        ->assertSee('Alpha Institute')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/institutions/'.$alpha->getKey().'/edit')
        ->waitForText('Alpha Institute')
        ->assertSee('Alpha Institute')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$alphaTenant->getKey().'/dashboard')
        ->click('nav.fi-topbar button.fi-tenant-menu-trigger')
        ->waitForText('Beta Institute')
        ->assertSeeIn('nav.fi-topbar button.fi-tenant-menu-trigger', 'Alpha Institute')
        ->assertSee('Dr Speaker')
        ->click('a.fi-dropdown-list-item:visible:has-text("Beta Institute")')
        ->assertPathIs('/urus/'.$betaTenant->getKey().'/dashboard')
        ->assertSeeIn('nav.fi-topbar button.fi-tenant-menu-trigger', 'Beta Institute')
        ->assertDontSee('Events Needing Approval')
        ->navigate('/urus/'.$betaTenant->getKey().'/events')
        ->waitForText('Beta Workspace Event')
        ->assertSee('Beta Workspace Event')
        ->assertDontSee('Alpha Workspace Event')
        ->assertDontSee('Speaker Workspace Event')
        ->assertDontSee('Outside Workspace Event')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-beta-events');

    $page->navigate('/urus/'.$betaTenant->getKey().'/dashboard')
        ->click('nav.fi-topbar button.fi-tenant-menu-trigger')
        ->click('a.fi-dropdown-list-item:visible:has-text("Dr Speaker")')
        ->assertPathIs('/urus/'.$speakerTenant->getKey().'/dashboard')
        ->assertSeeIn('nav.fi-topbar button.fi-tenant-menu-trigger', 'Dr Speaker')
        ->navigate('/urus/'.$speakerTenant->getKey().'/events')
        ->waitForText('Speaker Workspace Event')
        ->assertSee('Speaker Workspace Event')
        ->assertDontSee('Alpha Workspace Event')
        ->assertDontSee('Beta Workspace Event')
        ->assertDontSee('Clone')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-speaker-events');

    $page->navigate('/urus/'.$speakerTenant->getKey().'/persons')
        ->waitForText('Dr Speaker')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$speakerTenant->getKey().'/persons/'.$speaker->getKey())
        ->waitForText('Dr Speaker')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$speakerTenant->getKey().'/persons/'.$speaker->getKey().'/edit')
        ->waitForText('Dr Speaker')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-speaker-edit');

    $page->navigate('/urus/'.$speakerTenant->getKey().'/events/public-preview/'.$speakerEvent->getKey())
        ->waitForText('Speaker Workspace Event')
        ->assertSee('Event Details')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$speakerTenant->getKey().'/dashboard')
        ->click('nav.fi-topbar button.fi-tenant-menu-trigger')
        ->click('a.fi-dropdown-list-item:visible:has-text("Browser Organization")')
        ->assertPathIs('/urus/'.$organizationTenant->getKey().'/dashboard')
        ->assertSeeIn('nav.fi-topbar button.fi-tenant-menu-trigger', 'Browser Organization')
        ->navigate('/urus/'.$organizationTenant->getKey().'/workspace')
        ->waitForText('Organization Workspace Event')
        ->assertSee('Organization Workspace Event')
        ->assertDontSee('Alpha Workspace Event')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-organization-workspace');

    $page->navigate('/urus/'.$organizationTenant->getKey().'/organization')
        ->waitForText('Browser Organization')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$organizationTenant->getKey().'/organization/'.$organization->getKey().'/edit')
        ->waitForText('Browser Organization')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$organizationTenant->getKey().'/dashboard')
        ->click('nav.fi-topbar button.fi-tenant-menu-trigger')
        ->click('a.fi-dropdown-list-item:visible:has-text("Browser Reference")')
        ->assertPathIs('/urus/'.$referenceTenant->getKey().'/dashboard')
        ->assertSeeIn('nav.fi-topbar button.fi-tenant-menu-trigger', 'Browser Reference')
        ->navigate('/urus/'.$referenceTenant->getKey().'/references')
        ->waitForText('Browser Reference')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$referenceTenant->getKey().'/references/'.$reference->getRouteKey().'/edit')
        ->waitForText('Browser Reference')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-reference-edit');
});

it('renders the urus workspace dashboard, switcher, and organization workspace on mobile', function (): void {
    $user = User::factory()->create([
        'name' => 'Mobile Workspace User',
        'email' => 'mobile-workspace-user@example.test',
    ]);
    $alpha = Institution::factory()->create(['name' => 'Mobile Alpha Institute', 'status' => 'verified']);
    $beta = Institution::factory()->create(['name' => 'Mobile Beta Institute', 'status' => 'verified']);

    addTestMember($alpha, $user, MemberRole::Owner);
    addTestMember($beta, $user, MemberRole::Viewer);

    $organization = CreateOrganizationAction::make()->handle($user, ['name' => 'Mobile Browser Organization']);
    $organizationEvent = Event::factory()->create([
        'title' => 'Mobile Organization Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subHour(),
        'owner_type' => $organization->getMorphClass(),
        'owner_id' => (string) $organization->getKey(),
    ]);

    $alphaTenant = urusTenantForSubject($alpha);
    $betaTenant = urusTenantForSubject($beta);
    $organizationTenant = urusTenantForSubject($organization);

    $page = visit('/urus/login')
        ->on()
        ->iPhone14Pro()
        ->type('input[type="email"]', $user->email)
        ->type('input[type="password"]', 'password')
        ->submit()
        ->waitForText('Dashboard')
        ->assertPathIs('/urus/'.$alphaTenant->getKey().'/dashboard')
        ->assertSee('Mobile Alpha Institute')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-mobile-dashboard');

    $page->click('.fi-topbar-open-sidebar-btn')
        ->waitForText('Mobile Alpha Institute')
        ->click('#fi-main-sidebar button.fi-tenant-menu-trigger')
        ->waitForText('Mobile Beta Institute')
        ->screenshot(filename: 'urus-mobile-tenant-menu')
        ->click('a.fi-dropdown-list-item:visible:has-text("Mobile Beta Institute")')
        ->assertPathIs('/urus/'.$betaTenant->getKey().'/dashboard')
        ->assertNoJavaScriptErrors();

    $page->navigate('/urus/'.$betaTenant->getKey().'/institutions')
        ->waitForText('Mobile Beta Institute')
        ->assertSee('Mobile Beta Institute')
        ->assertDontSee('Mobile Alpha Institute')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-mobile-institutions');

    $page->navigate('/urus/'.$betaTenant->getKey().'/dashboard')
        ->click('.fi-topbar-open-sidebar-btn')
        ->waitForText('Mobile Beta Institute')
        ->click('#fi-main-sidebar button.fi-tenant-menu-trigger')
        ->waitForText('Mobile Browser Organization')
        ->click('a.fi-dropdown-list-item:visible:has-text("Mobile Browser Organization")')
        ->assertPathIs('/urus/'.$organizationTenant->getKey().'/dashboard')
        ->navigate('/urus/'.$organizationTenant->getKey().'/workspace')
        ->waitForText('Mobile Organization Event')
        ->assertSee('Mobile Organization Event')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'urus-mobile-organization-workspace');
});
