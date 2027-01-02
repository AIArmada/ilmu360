<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Pending as SubmissionPending;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use App\Features\Events\Actions\Submission\EnsureSubmissionApprovalRequestAction;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Institutions\Models\Institution;
use App\Features\Moderation\Models\ModerationReview;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Carbon\CarbonInterface;
use Database\Seeders\AIArmada\EventTaxonomySeeder;
use Pest\Browser\Api\AwaitableWebpage;

/**
 * @return list<string>
 */
function reviewBrowserTableTitles(AwaitableWebpage $page): array
{
    $titles = $page->script("Array.from(document.querySelectorAll('.fi-ta-table tbody tr.fi-ta-row')).map((row) => (row.querySelector('.fi-ta-cell-title')?.textContent ?? '').trim())");

    if (! is_array($titles)) {
        throw new RuntimeException('Unable to read organization event table titles.');
    }

    return array_values(array_map(static fn (mixed $title): string => trim((string) $title), $titles));
}

function reviewBrowserLogin(User $user): AwaitableWebpage
{
    return visit('/urus/login')
        ->type('input[type="email"]', $user->email)
        ->type('input[type="password"]', 'password')
        ->submit()
        ->wait(2);
}

function reviewBrowserModerationRecord(Event $event, string $type, CarbonInterface $createdAt): void
{
    $actor = User::factory()->create();
    $review = ModerationReview::query()->create([
        'actionable_type' => $event->getMorphClass(),
        'actionable_id' => (string) $event->getKey(),
        'actioned_by_type' => (new User)->getMorphClass(),
        'actioned_by_id' => (string) $actor->getKey(),
        'type' => $type,
        'reason' => $type === 'approve' ? 'approved' : $type,
        'notes' => null,
    ]);
    $review->forceFill([
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ])->saveQuietly();
}

function reviewBrowserPublicLogin(User $user): AwaitableWebpage
{
    config()->set('fortify.email_authentication_enabled', true);

    return visit('/login')
        ->type('#email', $user->email)
        ->type('#password', 'password')
        ->submit()
        ->wait(2);
}

it('navigates from the public event Edit action to the editable direct event workspace in a real browser', function (): void {
    $viewer = User::factory()->create([
        'name' => 'Review Public Edit Viewer',
        'email' => 'review-public-edit@example.test',
    ]);
    $person = Person::factory()->create(['name' => 'Review Speaker Admin', 'status' => 'verified']);
    addTestMember($person, $viewer, MemberRole::Admin);

    $event = Event::factory()->create([
        'title' => 'Review Public Edit Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    OwnerContext::withOwner(null, fn () => $event->persons()->attach((string) $person->getKey(), ['sort_order' => 1]));
    addTestMember($event, $viewer, MemberRole::Owner);

    $eventTenant = urusTenantForSubject($event);
    $expectedPath = '/urus/'.$eventTenant->getKey().'/events/'.$event->getKey().'/edit';

    $page = reviewBrowserPublicLogin($viewer);
    $page->navigate(route('events.show', $event, absolute: false))
        ->waitForText('Review Public Edit Event')
        ->assertSee('Review Public Edit Event')
        ->assertNoJavaScriptErrors();

    $href = $page->attribute('[data-testid="event-admin-edit-button"]', 'href');
    expect($href)->not->toBeNull()
        ->and((string) $href)->toContain($expectedPath);

    $page->click('[data-testid="event-admin-edit-button"]')
        ->waitForText('Primary organizer')
        ->assertPathIs($expectedPath)
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'review-public-edit-direct-workspace');
});

it('deletes a direct draft event from the direct event workspace and returns home without a 404', function (): void {
    $owner = User::factory()->create([
        'name' => 'Review Draft Delete Owner',
        'email' => 'review-draft-delete@example.test',
    ]);
    $event = Event::factory()->create([
        'title' => 'Review Draft Delete Event',
        'status' => 'draft',
        'visibility' => 'public',
    ]);
    addTestMember($event, $owner, MemberRole::Owner);
    $eventTenant = urusTenantForSubject($event);

    $page = reviewBrowserLogin($owner);
    $page->navigate('/urus/'.$eventTenant->getKey().'/events/'.$event->getKey().'/edit')
        ->waitForText('Primary organizer')
        ->assertSee('Review Draft Delete Event')
        ->click('button[wire\\:click*="mountAction(\'delete\'"]')
        ->wait(1)
        ->click('.fi-modal-window:visible .fi-modal-footer-actions button[type="submit"]')
        ->wait(3)
        ->assertPathIs('/')
        ->assertSee('ilmu360')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'review-direct-draft-deletion-home');

    expect(Event::query()->withoutOwnerScope()->find($event->getKey()))->toBeNull();
});

it('cancels a direct event from the direct event workspace and closes pending approval requests', function (): void {
    $owner = User::factory()->create([
        'name' => 'Review Direct Cancel Owner',
        'email' => 'review-direct-cancel@example.test',
    ]);
    $event = Event::factory()->create([
        'title' => 'Review Direct Cancellation Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    addTestMember($event, $owner, MemberRole::Owner);
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $event->getKey(),
        'status' => 'draft',
        'visibility' => 'private',
    ]);
    $submission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $occurrence->getKey(),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Review Direct Cancel Submitter', 'submission_kind' => 'occurrence'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $request = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($request)->not->toBeNull();

    $eventTenant = urusTenantForSubject($event);
    $page = reviewBrowserLogin($owner);
    $page->navigate('/urus/'.$eventTenant->getKey().'/events/'.$event->getKey())
        ->waitForText('Review Direct Cancellation Event')
        ->click('button[wire\\:click*="mountAction(\'cancel\'"]')
        ->wait(2)
        ->fill('textarea[id="mountedActionSchema0.note"]', 'Cancelled by direct event owner in browser.')
        ->click('.fi-modal-window:visible .fi-modal-footer-actions button[type="submit"]')
        ->wait(3)
        ->waitForText('Event cancelled')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'review-direct-event-cancelled');

    expect((string) $event->fresh()->status)->toBe('cancelled')
        ->and($request->fresh()->status)->toBe('cancelled');
});

it('sorts organization workspace events by displayed effective occurrence dates in both directions', function (): void {
    $owner = User::factory()->create([
        'name' => 'Review Sort Owner',
        'email' => 'review-sort-owner@example.test',
    ]);
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Review Sort Organization']);

    $createEvent = static function (string $title, Carbon\CarbonImmutable $startsAt) use ($organization): Event {
        return Event::factory()->create([
            'title' => $title,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'owner_type' => $organization->getMorphClass(),
            'owner_id' => (string) $organization->getKey(),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHour(),
        ]);
    };

    $withPastOccurrence = $createEvent('Review Ten Day Event', now()->addDays(10)->toImmutable());
    EventOccurrence::factory()->create([
        'event_id' => (string) $withPastOccurrence->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->subDay()->addHour(),
    ]);
    $oneDay = $createEvent('Review One Day Event', now()->addDays(1)->toImmutable());
    $withHiddenDraft = $createEvent('Review Fifteen Day Event', now()->addDays(15)->toImmutable());
    EventOccurrence::factory()->create([
        'event_id' => (string) $withHiddenDraft->getKey(),
        'status' => 'draft',
        'visibility' => 'public',
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->subDays(2)->addHour(),
    ]);
    Event::factory()->create([
        'title' => 'Review Grouped Past Only Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'owner_type' => $organization->getMorphClass(),
        'owner_id' => (string) $organization->getKey(),
        'metadata' => ['public_submission_group' => ['key' => 'review-grouped-past-only']],
        'starts_at' => now()->subDays(5)->toImmutable(),
        'ends_at' => now()->subDays(5)->addHour()->toImmutable(),
    ]);

    $expectedAscending = [
        'Review One Day Event',
        'Review Ten Day Event',
        'Review Fifteen Day Event',
        'Review Grouped Past Only Event',
    ];

    $organizationTenant = urusTenantForSubject($organization);
    $page = reviewBrowserLogin($owner);
    $page->navigate('/urus/'.$organizationTenant->getKey().'/workspace')
        ->waitForText('Review One Day Event')
        ->click('button[wire\\:click*="sortTable(\'starts_at\')"]')
        ->wait(2);

    $firstOrder = reviewBrowserTableTitles($page);

    $page->click('button[wire\\:click*="sortTable(\'starts_at\')"]')
        ->wait(2);

    $secondOrder = reviewBrowserTableTitles($page);

    expect([$firstOrder, $secondOrder])->toBe([
        $expectedAscending,
        array_reverse($expectedAscending),
    ]);

    $groupedDateText = $page->script("(() => { const row = Array.from(document.querySelectorAll('.fi-ta-table tbody tr.fi-ta-row')).find((row) => (row.querySelector('.fi-ta-cell-title')?.textContent ?? '').includes('Review Grouped Past Only Event')); return row ? (row.querySelector('.fi-ta-cell-starts-at')?.textContent ?? '').trim() : null; })()");

    expect($groupedDateText)->toBe('');
    $page->assertNoJavaScriptErrors()
        ->screenshot(filename: 'review-organization-workspace-sort');
});

it('shows a timezone validation error in the organization workspace and creates the event once corrected', function (): void {
    app(EventTaxonomySeeder::class)->run();

    $owner = User::factory()->create([
        'name' => 'Review Timezone Owner',
        'email' => 'review-timezone-owner@example.test',
    ]);
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Review Timezone Organization']);
    $organizationTenant = urusTenantForSubject($organization);
    $title = 'Review Invalid Timezone Browser Event';

    $page = reviewBrowserLogin($owner);
    $page->navigate('/urus/'.$organizationTenant->getKey().'/workspace')
        ->waitForText('Create organization event')
        ->click('button[wire\\:click*="mountAction(\'createOrganizationEvent\'"]')
        ->wait(1)
        ->fill('input[id="mountedActionSchema0.title"]', $title)
        ->fill('input[id="mountedActionSchema0.timezone"]', 'Asia/Kuala_')
        ->click('button[id="mountedActionSchema0.event_category_ids"]')
        ->wait(1)
        ->click('.fi-select-input-option:visible:has-text("Lain-lain")')
        ->wait(1)
        ->click('.fi-modal-window:visible .fi-modal-footer-actions button[type="submit"]')
        ->wait(2);

    $errors = $page->script("Array.from(document.querySelectorAll('.fi-fo-field-wrp-error-message')).map((element) => (element.textContent ?? '').trim()).filter(Boolean)");

    expect(is_array($errors) ? implode(' ', $errors) : (string) $errors)
        ->toContain('timezone')
        ->and(Event::query()->withoutOwnerScope()->where('title', $title)->exists())->toBeFalse();
    $page->assertSee('Create organization event');

    $page->fill('input[id="mountedActionSchema0.timezone"]', 'Asia/Kuala_Lumpur')
        ->wait(1)
        ->click('.fi-modal-window:visible .fi-modal-footer-actions button[type="submit"]')
        ->wait(3)
        ->waitForText($title)
        ->assertSee($title)
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'review-organization-workspace-timezone-created');

    $event = Event::query()->withoutOwnerScope()->where('title', $title)->sole();

    expect((string) $event->timezone)->toBe('Asia/Kuala_Lumpur');
});

it('removes migrated historical auto-published grouped submissions from the approval queue in the browser', function (): void {
    $moderator = User::factory()->create([
        'name' => 'Review Queue Moderator',
        'email' => 'review-queue-moderator@example.test',
    ]);
    $institution = Institution::factory()->create(['name' => 'Review Queue Institution', 'status' => 'verified']);
    addTestMember($institution, $moderator, MemberRole::Owner);

    $groupedEvent = Event::factory()->create([
        'title' => 'Review Legacy Grouped Queue Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => ['public_submission_group' => ['key' => 'review-queue-group']],
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
    ]);
    $groupedEvent->setPrimaryOrganizer($institution);
    $groupedOccurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $groupedEvent->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3)->addHour(),
    ]);
    reviewBrowserModerationRecord($groupedEvent, 'approve', now()->subMinutes(5));
    $legacySubmission = EventSubmission::query()->create([
        'event_id' => (string) $groupedEvent->getKey(),
        'event_occurrence_id' => (string) $groupedOccurrence->getKey(),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Legacy Grouped Queue Submitter', 'submission_group_key' => 'review-queue-group'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $legacyRequest = EventApprovalRequest::query()->create([
        'approvable_type' => (new (ModelResolver::submissionClass()))->getMorphClass(),
        'approvable_id' => (string) $legacySubmission->getKey(),
        'requested_by_type' => $legacySubmission->submitter_type,
        'requested_by_id' => $legacySubmission->submitter_id,
        'status' => 'pending',
        'metadata' => ['legacy' => true],
    ]);

    $controlEvent = Event::factory()->create([
        'title' => 'Review Control Pending Queue Event',
        'status' => 'pending',
        'visibility' => 'public',
        'starts_at' => now()->addDays(4),
        'ends_at' => now()->addDays(4)->addHour(),
    ]);
    $controlEvent->setPrimaryOrganizer($institution);
    $controlSubmission = EventSubmission::query()->create([
        'event_id' => (string) $controlEvent->getKey(),
        'event_occurrence_id' => (string) $controlEvent->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Control Queue Submitter', 'submission_kind' => 'event'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $controlRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $controlSubmission->getKey());
    expect($controlRequest)->not->toBeNull();

    $migration = require database_path('migrations/2027_01_01_000001_backfill_legacy_event_submission_kinds.php');
    $migration->up();

    expect((string) $legacySubmission->fresh()->status)->toBe('approved')
        ->and($legacyRequest->fresh()->status)->toBe('approved');

    $institutionTenant = urusTenantForSubject($institution);
    $page = reviewBrowserLogin($moderator);
    $page->navigate('/urus/'.$institutionTenant->getKey().'/events/approvals')
        ->waitForText((string) $controlSubmission->getKey())
        ->waitForText((string) $legacySubmission->getKey())
        ->assertSee((string) $controlSubmission->getKey())
        ->assertSee((string) $legacySubmission->getKey())
        ->assertNoJavaScriptErrors();

    $legacyId = json_encode((string) $legacySubmission->getKey());
    $controlId = json_encode((string) $controlSubmission->getKey());
    $rows = $page->script("(() => { const rows = Array.from(document.querySelectorAll('.fi-ta-table tbody tr.fi-ta-row')); const inspect = (id) => { const row = rows.find((candidate) => (candidate.textContent ?? '').includes(id)); if (! row) return null; const buttons = Array.from(row.querySelectorAll('button')).map((button) => (button.textContent ?? '').trim().toLowerCase()); return { status: (row.querySelector('.fi-ta-cell-status')?.textContent ?? '').trim(), approve: buttons.includes('approve') }; }; return { legacy: inspect({$legacyId}), control: inspect({$controlId}) }; })()");

    expect($rows)->toBeArray()
        ->and($rows['legacy']['status'] ?? null)->toBe('approved')
        ->and($rows['legacy']['approve'] ?? null)->toBeFalse()
        ->and($rows['control']['status'] ?? null)->toBe('pending')
        ->and($rows['control']['approve'] ?? null)->toBeTrue();

    $page->screenshot(filename: 'review-approval-queue-migrated-grouped');
});

it('links a replacement through the event change UI and closes the source event approval requests', function (): void {
    $owner = User::factory()->create([
        'name' => 'Review Replacement Owner',
        'email' => 'review-replacement-owner@example.test',
    ]);
    $institution = Institution::factory()->create(['name' => 'Review Replacement Institution', 'status' => 'verified']);
    addTestMember($institution, $owner, MemberRole::Owner);

    $source = Event::factory()->create([
        'title' => 'Review Replacement Source Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
    ]);
    $source->setPrimaryOrganizer($institution);
    $draftOccurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $source->getKey(),
        'status' => 'draft',
        'visibility' => 'private',
    ]);
    $submission = EventSubmission::query()->create([
        'event_id' => (string) $source->getKey(),
        'event_occurrence_id' => (string) $draftOccurrence->getKey(),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Replacement Pending Submitter', 'submission_kind' => 'occurrence'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $request = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($request)->not->toBeNull();

    $replacement = Event::factory()->create([
        'title' => 'Review Replacement Target Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(5),
        'ends_at' => now()->addDays(5)->addHour(),
    ]);
    $replacement->setPrimaryOrganizer($institution);

    $institutionTenant = urusTenantForSubject($institution);
    $page = reviewBrowserLogin($owner);
    $page->navigate('/urus/'.$institutionTenant->getKey().'/events/'.$source->getKey().'/edit')
        ->waitForText('Review Replacement Source Event')
        ->click('button[aria-label="Changes"]')
        ->wait(1)
        ->click('button[role="menuitem"]:visible:has-text("Link existing replacement")')
        ->wait(1)
        ->click('button[id="mountedActionSchema0.replacement_event_id"]')
        ->wait(1)
        ->click('.fi-select-input-option:visible:has-text("Review Replacement Target Event")')
        ->wait(1)
        ->click('.fi-modal-window:visible .fi-modal-footer-actions button[type="submit"]')
        ->wait(3)
        ->assertPathIs('/urus/'.$institutionTenant->getKey().'/events/'.$source->getKey())
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'review-replacement-linked-cancelled-source');

    expect((string) $source->fresh()->status)->toBe('cancelled')
        ->and($request->fresh()->status)->toBe('cancelled');
});
