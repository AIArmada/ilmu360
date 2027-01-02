<?php

declare(strict_types=1);

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Approved as SubmissionApproved;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Pending as SubmissionPending;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Rejected as SubmissionRejected;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\FilamentEvents\Pages\ApprovalQueue;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Communications\Api\NotificationDispatch;
use App\Features\Events\Actions\Submission\EnsureSubmissionApprovalRequestAction;
use App\Features\Events\Api\AdminEventModeration;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\EventChangePublisher;
use App\Features\Events\EntryPoints\Filament\Resources\Events\Pages\ViewEvent;
use App\Features\Events\EntryPoints\Http\SubmitEventRequestHandler;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Notifications\EventNotificationService;
use App\Features\Events\Services\ModerationService;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeReversals;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function (): void {
    fakePrayerTimesApi();
    Notification::fake();
    $this->seed(EventRoleSeeder::class);
    $this->domainTag = submitEventTerm('domain');
    $this->disciplineTag = submitEventTerm('discipline');
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function approvalWorkflowPayload(EventTerm $domainTag, EventTerm $disciplineTag, Person $organizer, Venue $venue, array $overrides = []): array
{
    return array_merge([
        'title' => 'Approval Workflow Submission',
        'description' => 'Approval workflow test.',
        'event_date' => now()->addDays(5)->format('Y-m-d'),
        'prayer_time' => EventPrayerTime::LainWaktu->value,
        'custom_time' => '20:00',
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'event_format' => EventFormat::InPerson->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'languages' => [languageId('ms')],
        'domain_tags' => [$domainTag->id],
        'discipline_tags' => [$disciplineTag->id],
        'primary_organizer_id' => (string) $organizer->getKey(),
        'persons' => [(string) $organizer->getKey()],
        'location_type' => 'venue',
        'location_venue_id' => (string) $venue->getKey(),
        'submission_country_id' => (string) ensureTestMalaysiaCountry()->getKey(),
        'submitter_name' => 'Approval Submitter',
        'submitter_email' => 'approval-submitter@example.com',
    ], $overrides);
}

function approvalWorkflowRequest(): Request
{
    return Request::create('/tambah-majlis', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
}

function grantApprovalWorkflowGlobalRole(User $user, string $roleName): void
{
    Authz::withScope(null, function () use ($user, $roleName): void {
        Role::findOrCreate($roleName, 'web');
        $user->syncRoles([$roleName]);
    }, $user);
}

it('creates a pending approval request for a public submission and approves it end to end', function (): void {
    $submitter = User::factory()->create();
    $organizer = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $venue = Venue::factory()->create(['status' => 'verified']);
    $reviewer = User::factory()->create();
    addTestMember($organizer, $reviewer, MemberRole::Admin);

    $result = app(SubmitEventRequestHandler::class)->handle(
        state: approvalWorkflowPayload($this->domainTag, $this->disciplineTag, $organizer, $venue, [
            'title' => 'Approval Lifecycle Submission',
        ]),
        request: approvalWorkflowRequest(),
        submitter: $submitter,
    );

    $event = $result['event'];
    $submission = $result['submission'];
    $morphType = (new (ModelResolver::submissionClass()))->getMorphClass();
    $approvalRequest = EventApprovalRequest::query()
        ->where('approvable_type', $morphType)
        ->where('approvable_id', (string) $submission->getKey())
        ->sole();

    expect((string) $event->fresh()->status)->toBe('pending')
        ->and((string) $submission->fresh()->status)->toBe('pending')
        ->and($approvalRequest->status)->toBe('pending')
        ->and(Gate::forUser($reviewer)->allows('update', $submission))->toBeTrue()
        ->and(Gate::forUser($submitter)->allows('update', $submission))->toBeFalse();

    app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve(
        (string) $approvalRequest->getKey(),
        $reviewer,
        'Approved by scoped reviewer.',
    );

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and($event->fresh()->published_at)->not->toBeNull()
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and($approvalRequest->fresh()->status)->toBe('approved')
        ->and($approvalRequest->fresh()->approved_at)->not->toBeNull()
        ->and($approvalRequest->fresh()->notes)->toBe('Approved by scoped reviewer.');
});

it('rejects a public submission and synchronizes event, submission, and approval request state', function (): void {
    $submitter = User::factory()->create();
    $organizer = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $venue = Venue::factory()->create(['status' => 'verified']);
    $moderator = User::factory()->create();
    grantApprovalWorkflowGlobalRole($moderator, 'moderator');

    $result = app(SubmitEventRequestHandler::class)->handle(
        state: approvalWorkflowPayload($this->domainTag, $this->disciplineTag, $organizer, $venue, [
            'title' => 'Approval Rejection Submission',
        ]),
        request: approvalWorkflowRequest(),
        submitter: $submitter,
    );

    $event = $result['event'];
    $submission = $result['submission'];
    $approvalRequest = EventApprovalRequest::query()
        ->where('approvable_id', (string) $submission->getKey())
        ->sole();

    app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->reject(
        (string) $approvalRequest->getKey(),
        $moderator,
        'inappropriate',
        'Not suitable for publication.',
    );

    expect((string) $event->fresh()->status)->toBe('rejected')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionRejected::name())
        ->and($approvalRequest->fresh()->status)->toBe('rejected')
        ->and($approvalRequest->fresh()->rejected_at)->not->toBeNull()
        ->and($approvalRequest->fresh()->reason)->toBe('inappropriate')
        ->and($approvalRequest->fresh()->notes)->toBe('Not suitable for publication.');
});

it('does not create an approval request for an auto-approved submission', function (): void {
    $submitter = User::factory()->create();
    $organizer = Person::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    $venue = Venue::factory()->create(['status' => 'verified']);
    $institution = Institution::factory()->create(['status' => 'verified', 'allow_public_event_submission' => true]);
    addTestMember($institution, $submitter, MemberRole::Admin);

    $result = app(SubmitEventRequestHandler::class)->handle(
        state: approvalWorkflowPayload($this->domainTag, $this->disciplineTag, $organizer, $venue, [
            'title' => 'Auto Approved Approval Request Test',
        ]),
        request: approvalWorkflowRequest(),
        submitter: $submitter,
        scopedInstitutionId: (string) $institution->getKey(),
    );

    $event = $result['event'];
    $submission = $result['submission'];

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and(EventApprovalRequest::query()->where('approvable_id', (string) $submission->getKey())->exists())->toBeFalse();
});

it('approves and rejects occurrence submissions through the approval request workflow', function (): void {
    $organizer = Institution::factory()->create(['status' => 'verified']);
    $reviewer = User::factory()->create();
    addTestMember($organizer, $reviewer, MemberRole::Admin);

    foreach (['approve', 'reject'] as $decision) {
        $event = Event::factory()->create([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'institution_id' => (string) $organizer->getKey(),
        ]);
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
            'submission_data' => ['submitter_name' => 'Occurrence Submitter', 'submission_kind' => 'occurrence'],
            'submitter_type' => (new User)->getMorphClass(),
            'submitter_id' => (string) User::factory()->create()->getKey(),
        ]);

        $approvalRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());

        expect($approvalRequest)->not->toBeNull()
            ->and($approvalRequest->status)->toBe('pending');

        if ($decision === 'approve') {
            app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve((string) $approvalRequest->getKey(), $reviewer, 'Occurrence approved.');
            expect((string) $occurrence->fresh()->status)->toBe(EventOccurrence::SCHEDULED)
                ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
                ->and($approvalRequest->fresh()->status)->toBe('approved');
        } else {
            app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->reject((string) $approvalRequest->getKey(), $reviewer, 'duplicate', 'Occurrence rejected.');
            expect((string) $occurrence->fresh()->status)->toBe(EventOccurrence::ARCHIVED)
                ->and((string) $submission->fresh()->status)->toBe(SubmissionRejected::name())
                ->and($approvalRequest->fresh()->status)->toBe('rejected')
                ->and($approvalRequest->fresh()->reason)->toBe('duplicate');
        }
    }
});

it('uses one review permission contract across submission review actors', function (): void {
    $organizerInstitution = Institution::factory()->create(['status' => 'verified']);
    $listedPerson = Person::factory()->create(['status' => 'verified']);
    $organizerPerson = Person::factory()->create(['status' => 'verified']);
    $event = Event::factory()->create([
        'status' => 'pending',
        'visibility' => 'public',
        'institution_id' => (string) $organizerInstitution->getKey(),
    ]);
    $event->setPrimaryOrganizer($organizerPerson);
    EventKeyPerson::query()->create([
        'event_id' => (string) $event->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => (string) $listedPerson->getKey(),
        'role_code' => 'speaker',
        'sort_order' => 1,
        'visibility' => 'public',
    ]);
    $submitter = User::factory()->create();
    $submission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Matrix Submitter', 'submission_kind' => 'event'],
        'submitter_type' => $submitter->getMorphClass(),
        'submitter_id' => (string) $submitter->getKey(),
    ]);

    $institutionAdmin = User::factory()->create();
    $institutionEditor = User::factory()->create();
    addTestMember($organizerInstitution, $institutionAdmin, MemberRole::Admin);
    addTestMember($organizerInstitution, $institutionEditor, MemberRole::Editor);

    $listedAdmin = User::factory()->create();
    $listedEditor = User::factory()->create();
    addTestMember($listedPerson, $listedAdmin, MemberRole::Admin);
    addTestMember($listedPerson, $listedEditor, MemberRole::Editor);

    $organizerPersonAdmin = User::factory()->create();
    addTestMember($organizerPerson, $organizerPersonAdmin, MemberRole::Admin);

    $directEventOwner = User::factory()->create();
    addTestMember($event, $directEventOwner, MemberRole::Owner);

    $globalSuper = User::factory()->create();
    $globalAdmin = User::factory()->create();
    $globalModerator = User::factory()->create();
    $globalEditor = User::factory()->create();
    grantApprovalWorkflowGlobalRole($globalSuper, 'super_admin');
    grantApprovalWorkflowGlobalRole($globalAdmin, 'admin');
    grantApprovalWorkflowGlobalRole($globalModerator, 'moderator');
    grantApprovalWorkflowGlobalRole($globalEditor, 'editor');

    $outsider = User::factory()->create();

    foreach ([
        'institution admin' => [$institutionAdmin, true],
        'institution editor' => [$institutionEditor, false],
        'listed person admin' => [$listedAdmin, true],
        'listed person editor' => [$listedEditor, false],
        'organizer person admin' => [$organizerPersonAdmin, true],
        'direct event owner' => [$directEventOwner, false],
        'global super' => [$globalSuper, true],
        'global admin' => [$globalAdmin, true],
        'global moderator' => [$globalModerator, true],
        'global editor' => [$globalEditor, false],
        'outsider' => [$outsider, false],
    ] as $label => [$actor, $expected]) {
        expect(Gate::forUser($actor)->allows('update', $submission))->toBe($expected, "update {$label}")
            ->and(Gate::forUser($actor)->allows('viewAny', ModelResolver::submissionClass()))->toBe($expected, "viewAny {$label}");
    }

    $selfReviewer = User::factory()->create();
    addTestMember($listedPerson, $selfReviewer, MemberRole::Admin);
    $selfSubmission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Self Reviewer', 'submission_kind' => 'event'],
        'submitter_type' => $selfReviewer->getMorphClass(),
        'submitter_id' => (string) $selfReviewer->getKey(),
    ]);

    expect(Gate::forUser($selfReviewer)->allows('update', $selfSubmission))->toBeFalse()
        ->and(Gate::forUser($selfReviewer)->allows('view', $selfSubmission))->toBeTrue();
});

it('approves a pending submission from the event view page as a scoped reviewer', function (): void {
    $reviewer = User::factory()->create();
    $organizer = Person::factory()->create(['status' => 'verified']);
    addTestMember($organizer, $reviewer, MemberRole::Admin);

    $event = Event::factory()->create([
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $event->setPrimaryOrganizer($organizer);

    $submission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'View Reviewer Submitter', 'submission_kind' => 'event'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $approvalRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($approvalRequest)->not->toBeNull();

    activateUrusTenant($organizer);

    Livewire::actingAs($reviewer)
        ->test(ViewEvent::class, ['record' => $event->getRouteKey()])
        ->assertActionVisible('approve')
        ->callAction('approve', ['note' => 'Approved from view.'])
        ->assertNotified('Event approved');

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and($approvalRequest->fresh()->status)->toBe('approved');
});

it('allows a listed speaker admin to approve a pending event through the Urus review workflow', function (): void {
    $reviewer = User::factory()->create();
    $speaker = Person::factory()->create(['status' => 'verified']);
    $organizer = Institution::factory()->create(['status' => 'verified']);
    addTestMember($speaker, $reviewer, MemberRole::Admin);

    $event = Event::factory()->create([
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $event->setPrimaryOrganizer($organizer);
    EventKeyPerson::query()->create([
        'event_id' => (string) $event->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => (string) $speaker->getKey(),
        'role_code' => 'speaker',
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $submission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Listed Speaker Review Submitter', 'submission_kind' => 'event'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $approvalRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($approvalRequest)->not->toBeNull();

    $this->actingAs($reviewer);
    activateUrusTenant($speaker);

    app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve(
        (string) $approvalRequest->getKey(),
        $reviewer,
        'Approved by listed speaker admin.',
    );

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and($approvalRequest->fresh()->status)->toBe('approved');
});

it('allows a listed speaker admin to approve an occurrence submission through the Urus review workflow', function (): void {
    $reviewer = User::factory()->create();
    $speaker = Person::factory()->create(['status' => 'verified']);
    $organizer = Institution::factory()->create(['status' => 'verified']);
    addTestMember($speaker, $reviewer, MemberRole::Admin);

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
    ]);
    $event->setPrimaryOrganizer($organizer);
    EventKeyPerson::query()->create([
        'event_id' => (string) $event->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => (string) $speaker->getKey(),
        'role_code' => 'speaker',
        'sort_order' => 1,
        'visibility' => 'public',
    ]);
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
        'submission_data' => ['submitter_name' => 'Listed Speaker Occurrence Submitter', 'submission_kind' => 'occurrence'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $approvalRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($approvalRequest)->not->toBeNull();

    $this->actingAs($reviewer);
    activateUrusTenant($speaker);

    app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve(
        (string) $approvalRequest->getKey(),
        $reviewer,
        'Occurrence approved by listed speaker admin.',
    );

    expect((string) $occurrence->fresh()->status)->toBe(EventOccurrence::SCHEDULED)
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and($approvalRequest->fresh()->status)->toBe('approved');
});

it('does not approve independent occurrence submissions when a remoderated parent event is approved', function (): void {
    $moderator = User::factory()->create();
    grantApprovalWorkflowGlobalRole($moderator, 'moderator');
    $organizer = Institution::factory()->create(['status' => 'verified']);

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
    ]);
    $event->setPrimaryOrganizer($organizer);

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
        'submission_data' => ['submitter_name' => 'Independent Occurrence Submitter', 'submission_kind' => 'occurrence'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $approvalRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($approvalRequest)->not->toBeNull();

    app(ModerationService::class)->remoderate($event->fresh(), $moderator, 'Recheck the parent event.');
    expect((string) $event->fresh()->status)->toBe('pending');

    app(ModerationService::class)->approve($event->fresh(), $moderator, 'Parent approved again.');

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionPending::name())
        ->and((string) $occurrence->fresh()->status)->toBe('draft')
        ->and($approvalRequest->fresh()->status)->toBe('pending');

    $pendingEvent = Event::factory()->create(['status' => 'pending', 'visibility' => 'public']);
    $pendingOccurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $pendingEvent->getKey(),
        'status' => 'draft',
        'visibility' => 'private',
    ]);
    $pendingSubmission = EventSubmission::query()->create([
        'event_id' => (string) $pendingEvent->getKey(),
        'event_occurrence_id' => (string) $pendingOccurrence->getKey(),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Pending Parent Occurrence Submitter', 'submission_kind' => 'occurrence'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);

    expect(app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $pendingSubmission->getKey()))->toBeNull();
});

it('reopens the initial submission and creates a fresh approval request when a rejected event is reconsidered', function (): void {
    $moderator = User::factory()->create();
    grantApprovalWorkflowGlobalRole($moderator, 'moderator');

    $event = Event::factory()->create([
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $submission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Reconsider Submitter', 'submission_kind' => 'event'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $originalRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($originalRequest)->not->toBeNull();

    app(ModerationService::class)->reject($event->fresh(), $moderator, 'inappropriate', 'Rejected.');
    expect((string) $submission->fresh()->status)->toBe(SubmissionRejected::name())
        ->and($originalRequest->fresh()->status)->toBe('rejected');

    app(ModerationService::class)->reconsider($event->fresh(), $moderator, 'Reconsidering.');

    $pendingRequests = EventApprovalRequest::query()
        ->where('approvable_type', (new (ModelResolver::submissionClass()))->getMorphClass())
        ->where('approvable_id', (string) $submission->getKey())
        ->where('status', 'pending')
        ->get();

    expect((string) $event->fresh()->status)->toBe('pending')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionPending::name())
        ->and($pendingRequests)->toHaveCount(1);

    app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve(
        (string) $pendingRequests->firstOrFail()->getKey(),
        $moderator,
        'Approved after reconsideration.',
    );

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name());
});

it('blocks self-review through admin HTTP and MCP moderation while allowing another moderator', function (): void {
    $submitter = User::factory()->create();
    grantApprovalWorkflowGlobalRole($submitter, 'moderator');

    $event = Event::factory()->create([
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $submission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Admin Self Review Submitter', 'submission_kind' => 'event'],
        'submitter_type' => $submitter->getMorphClass(),
        'submitter_id' => (string) $submitter->getKey(),
    ]);

    $moderation = app(AdminEventModeration::class);
    $ownSchema = $moderation->schema((string) $event->getRouteKey(), $submitter);
    $ownActions = collect($ownSchema['data']['schema']['available_actions'])->pluck('key')->all();

    expect($ownActions)->not->toContain('approve', 'request_changes', 'reject')
        ->and(fn () => $moderation->moderate((string) $event->getRouteKey(), [
            'action' => 'approve',
            'note' => 'Self approval.',
        ], $submitter))->toThrow(AuthorizationException::class)
        ->and((string) $event->fresh()->status)->toBe('pending');

    $otherModerator = User::factory()->create();
    grantApprovalWorkflowGlobalRole($otherModerator, 'moderator');
    $otherSchema = $moderation->schema((string) $event->getRouteKey(), $otherModerator);
    $otherActions = collect($otherSchema['data']['schema']['available_actions'])->pluck('key')->all();

    expect($otherActions)->toContain('approve');

    $moderation->moderate((string) $event->getRouteKey(), [
        'action' => 'approve',
        'note' => 'Reviewed by another moderator.',
    ], $otherModerator);

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name());
});

it('keeps decided occurrence proposals unchanged when the parent event is remoderated', function (string $decision): void {
    $moderator = User::factory()->create();
    grantApprovalWorkflowGlobalRole($moderator, 'moderator');
    $organizer = Institution::factory()->create(['status' => 'verified']);

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
    ]);
    $event->setPrimaryOrganizer($organizer);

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
        'submission_data' => ['submitter_name' => 'Decided Occurrence Submitter', 'submission_kind' => 'occurrence'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $approvalRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($approvalRequest)->not->toBeNull();

    if ($decision === 'approve') {
        app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve((string) $approvalRequest->getKey(), $moderator, 'Occurrence approved.');
    } else {
        app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->reject((string) $approvalRequest->getKey(), $moderator, 'duplicate', 'Occurrence rejected.');
    }

    $expectedSubmissionStatus = $decision === 'approve' ? SubmissionApproved::name() : SubmissionRejected::name();
    $expectedOccurrenceStatus = $decision === 'approve' ? EventOccurrence::SCHEDULED : EventOccurrence::ARCHIVED;
    $expectedRequestStatus = $decision === 'approve' ? 'approved' : 'rejected';

    app(ModerationService::class)->remoderate($event->fresh(), $moderator, 'Recheck the parent event.');
    expect((string) $event->fresh()->status)->toBe('pending')
        ->and((string) $submission->fresh()->status)->toBe($expectedSubmissionStatus)
        ->and((string) $occurrence->fresh()->status)->toBe($expectedOccurrenceStatus)
        ->and($approvalRequest->fresh()->status)->toBe($expectedRequestStatus);

    app(ModerationService::class)->approve($event->fresh(), $moderator, 'Parent approved again.');

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $submission->fresh()->status)->toBe($expectedSubmissionStatus)
        ->and((string) $occurrence->fresh()->status)->toBe($expectedOccurrenceStatus)
        ->and($approvalRequest->fresh()->status)->toBe($expectedRequestStatus)
        ->and(EventApprovalRequest::query()->where('approvable_id', (string) $submission->getKey())->where('status', 'pending')->exists())->toBeFalse();
})->with(['approve', 'reject']);

it('blocks indirect self-review when a reviewer submitted another initial submission on the same event', function (): void {
    $reviewer = User::factory()->create();
    grantApprovalWorkflowGlobalRole($reviewer, 'moderator');
    $otherSubmitter = User::factory()->create();

    $event = Event::factory()->create([
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $occurrenceId = (string) $event->primaryOccurrence()->value('id');

    $reviewerSubmission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => $occurrenceId,
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Reviewer Submission', 'submission_kind' => 'event'],
        'submitter_type' => $reviewer->getMorphClass(),
        'submitter_id' => (string) $reviewer->getKey(),
    ]);
    $otherSubmission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => $occurrenceId,
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Other Submission', 'submission_kind' => 'event'],
        'submitter_type' => $otherSubmitter->getMorphClass(),
        'submitter_id' => (string) $otherSubmitter->getKey(),
    ]);
    $reviewerRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $reviewerSubmission->getKey());
    $otherRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $otherSubmission->getKey());
    expect($reviewerRequest)->not->toBeNull()
        ->and($otherRequest)->not->toBeNull()
        ->and(fn () => app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve(
            (string) $otherRequest->getKey(),
            $reviewer,
            'Indirect self review.',
        ))->toThrow(AuthorizationException::class)
        ->and((string) $event->fresh()->status)->toBe('pending')
        ->and((string) $reviewerSubmission->fresh()->status)->toBe(SubmissionPending::name())
        ->and((string) $otherSubmission->fresh()->status)->toBe(SubmissionPending::name())
        ->and($reviewerRequest->fresh()->status)->toBe('pending')
        ->and($otherRequest->fresh()->status)->toBe('pending');

    $otherModerator = User::factory()->create();
    grantApprovalWorkflowGlobalRole($otherModerator, 'moderator');

    app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve(
        (string) $otherRequest->getKey(),
        $otherModerator,
        'Approved by another moderator.',
    );

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $reviewerSubmission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and((string) $otherSubmission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and($reviewerRequest->fresh()->status)->toBe('approved')
        ->and($otherRequest->fresh()->status)->toBe('approved');
});

it('scopes parent rejection notifications and share outcome reversals to initial event submissions', function (): void {
    $moderator = User::factory()->create();
    grantApprovalWorkflowGlobalRole($moderator, 'moderator');
    $initialSubmitter = User::factory()->create();
    $occurrenceSubmitter = User::factory()->create();

    $event = Event::factory()->create([
        'status' => 'pending',
        'visibility' => 'public',
        'institution_id' => null,
    ]);
    $initialSubmission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Initial Submitter', 'submission_kind' => 'event'],
        'submitter_type' => $initialSubmitter->getMorphClass(),
        'submitter_id' => (string) $initialSubmitter->getKey(),
    ]);
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $event->getKey(),
        'status' => 'draft',
        'visibility' => 'private',
    ]);
    $occurrenceSubmission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $occurrence->getKey(),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Occurrence Submitter', 'submission_kind' => 'occurrence'],
        'submitter_type' => $occurrenceSubmitter->getMorphClass(),
        'submitter_id' => (string) $occurrenceSubmitter->getKey(),
    ]);

    $received = [];
    $dispatch = Mockery::mock(NotificationDispatch::class);
    $dispatch->shouldReceive('sendInAppToAccount')->andReturnUsing(function ($recipient, $payload) use (&$received): void {
        $received[] = (string) $recipient->getKey();
    });
    $this->app->instance(NotificationDispatch::class, $dispatch);

    app(EventNotificationService::class)->notifySubmissionRejected($event->fresh(), 'Rejected.');

    expect($received)->toContain((string) $initialSubmitter->getKey())
        ->and($received)->not->toContain((string) $occurrenceSubmitter->getKey());

    $reversed = [];
    $reversals = Mockery::mock(ShareOutcomeReversals::class);
    $reversals->shouldReceive('reverse')->andReturnUsing(function (string $businessKey) use (&$reversed) {
        $reversed[] = $businessKey;

        return null;
    });
    $this->app->instance(ShareOutcomeReversals::class, $reversals);
    $this->mock(EventNotificationService::class)->shouldReceive('notifySubmissionRejected')->once();

    app(ModerationService::class)->reject($event->fresh(), $moderator, 'inappropriate', 'Rejected.');

    expect($reversed)->toContain(ShareOutcomeBusinessKey::eventSubmission((string) $initialSubmission->getKey()))
        ->and($reversed)->not->toContain(ShareOutcomeBusinessKey::eventSubmission((string) $occurrenceSubmission->getKey()));
});

it('keeps session submissions isolated from parent approval and remoderation', function (): void {
    $moderator = User::factory()->create();
    grantApprovalWorkflowGlobalRole($moderator, 'moderator');

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
    ]);
    $occurrence = $event->primaryOccurrence;
    $session = app(AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Session Submission Target',
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
        'status' => 'scheduled',
        'visibility' => 'public',
    ]);
    $submission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $occurrence->getKey(),
        'event_session_id' => (string) $session->getKey(),
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Session Submitter', 'submission_kind' => 'session'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $approvalRequest = EventApprovalRequest::query()->create([
        'approvable_type' => (new (ModelResolver::submissionClass()))->getMorphClass(),
        'approvable_id' => (string) $submission->getKey(),
        'status' => 'pending',
    ]);

    expect(app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey()))->toBeNull();

    app(ModerationService::class)->remoderate($event->fresh(), $moderator, 'Recheck parent.');
    app(ModerationService::class)->approve($event->fresh(), $moderator, 'Parent approved.');

    expect((string) $submission->fresh()->status)->toBe(SubmissionPending::name())
        ->and($approvalRequest->fresh()->status)->toBe('pending');

    app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve(
        (string) $approvalRequest->getKey(),
        $moderator,
        'Session approved explicitly.',
    );

    expect((string) $submission->fresh()->status)->toBe(SubmissionApproved::name())
        ->and($approvalRequest->fresh()->status)->toBe('approved')
        ->and((string) $event->fresh()->status)->toBe('approved');
});

it('shows only reviewable scoped approval requests in the Urus approval queue', function (): void {
    $reviewer = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    $unrelatedInstitution = Institution::factory()->create(['status' => 'verified']);
    $viewerInstitution = Institution::factory()->create(['status' => 'verified']);
    $incidentalPerson = Person::factory()->create(['status' => 'verified']);
    addTestMember($institution, $reviewer, MemberRole::Admin);
    addTestMember($viewerInstitution, $reviewer, MemberRole::Viewer);
    addTestMember($incidentalPerson, $reviewer, MemberRole::Viewer);

    $visibleEvent = Event::factory()->create(['status' => 'pending', 'institution_id' => (string) $institution->getKey()]);
    $incidentalEvent = Event::factory()->create(['status' => 'pending', 'institution_id' => (string) $unrelatedInstitution->getKey()]);
    $hiddenEvent = Event::factory()->create(['status' => 'pending', 'institution_id' => (string) $unrelatedInstitution->getKey()]);
    $viewerEvent = Event::factory()->create(['status' => 'pending', 'institution_id' => (string) $viewerInstitution->getKey()]);
    EventKeyPerson::query()->create([
        'event_id' => (string) $incidentalEvent->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => (string) $incidentalPerson->getKey(),
        'role_code' => 'moderator',
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $requests = [];
    $submissions = [];
    foreach ([
        'visible' => $visibleEvent,
        'incidental' => $incidentalEvent,
        'hidden' => $hiddenEvent,
        'viewer' => $viewerEvent,
    ] as $key => $event) {
        $submissions[$key] = EventSubmission::query()->create([
            'event_id' => (string) $event->getKey(),
            'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
            'event_session_id' => null,
            'status' => SubmissionPending::class,
            'submitted_at' => now(),
            'submission_data' => ['submitter_name' => 'Queue Submitter', 'submission_kind' => 'event'],
            'submitter_type' => (new User)->getMorphClass(),
            'submitter_id' => (string) User::factory()->create()->getKey(),
        ]);
        $requests[$key] = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submissions[$key]->getKey());
    }

    expect($requests['visible'])->not->toBeNull()
        ->and($requests['incidental'])->not->toBeNull()
        ->and($requests['hidden'])->not->toBeNull()
        ->and($requests['viewer'])->not->toBeNull();

    $this->actingAs($reviewer);
    activateUrusTenant($institution);

    expect(ApprovalQueue::canAccess())->toBeTrue()
        ->and(Gate::forUser($reviewer)->allows('update', $submissions['viewer']))->toBeFalse();

    Livewire::actingAs($reviewer)
        ->test(ApprovalQueue::class)
        ->assertCanSeeTableRecords([$requests['visible']])
        ->assertCanNotSeeTableRecords([$requests['incidental'], $requests['hidden'], $requests['viewer']]);
});

it('closes pending approval requests on cancellation and creates a fresh request on remoderation', function (): void {
    $moderator = User::factory()->create();
    grantApprovalWorkflowGlobalRole($moderator, 'moderator');

    $event = Event::factory()->create([
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    $submission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Cancelled Submitter', 'submission_kind' => 'event'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $request = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($request)->not->toBeNull();

    app(ModerationService::class)->cancel($event->fresh(), $moderator, 'Cancelled before review.');

    expect((string) $event->fresh()->status)->toBe('cancelled')
        ->and($request->fresh()->status)->toBe('cancelled')
        ->and(fn () => app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve(
            (string) $request->getKey(),
            $moderator,
            'Should not approve a cancelled event.',
        ))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->reject(
            (string) $request->getKey(),
            $moderator,
            'inappropriate',
            'Should not reject a cancelled event.',
        ))->toThrow(InvalidArgumentException::class);

    app(ModerationService::class)->remoderate($event->fresh(), $moderator, 'Returning cancelled event to review.');

    $pendingRequests = EventApprovalRequest::query()
        ->where('approvable_type', $morphType = (new (ModelResolver::submissionClass()))->getMorphClass())
        ->where('approvable_id', (string) $submission->getKey())
        ->where('status', 'pending')
        ->get();

    expect((string) $event->fresh()->status)->toBe('pending')
        ->and($request->fresh()->status)->toBe('cancelled')
        ->and($pendingRequests)->toHaveCount(1);

    app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve(
        (string) $pendingRequests->firstOrFail()->getKey(),
        $moderator,
        'Approved after remoderation.',
    );

    expect((string) $event->fresh()->status)->toBe('approved')
        ->and((string) $submission->fresh()->status)->toBe(SubmissionApproved::name());
});

it('closes pending approval requests when a direct event owner cancels in the urus workspace', function (): void {
    $owner = User::factory()->create();
    $event = Event::factory()->create([
        'title' => 'Direct Cancel Event Workspace',
        'status' => 'pending',
        'visibility' => 'public',
    ]);
    addTestMember($event, $owner, MemberRole::Owner);

    $submission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Direct Cancel Submitter', 'submission_kind' => 'event'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $request = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($request)->not->toBeNull();

    activateUrusTenant($event);
    $this->actingAs($owner);

    Livewire::actingAs($owner)
        ->test(ViewEvent::class, ['record' => $event->getRouteKey()])
        ->callAction('cancel', ['note' => 'Cancelled by direct owner'])
        ->assertHasNoActionErrors();

    expect((string) $event->fresh()->status)->toBe('cancelled')
        ->and($request->fresh()->status)->toBe('cancelled')
        ->and(EventApprovalRequest::query()
            ->withoutGlobalScopes()
            ->where('approvable_type', (new (ModelResolver::submissionClass()))->getMorphClass())
            ->where('approvable_id', (string) $submission->getKey())
            ->where('status', 'pending')
            ->exists())->toBeFalse();
});

it('closes pending approval requests when replacement linking cancels the source event', function (): void {
    $admin = User::factory()->create();
    grantApprovalWorkflowGlobalRole($admin, 'super_admin');

    $source = Event::factory()->create([
        'title' => 'Replacement Cancellation Source',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
    ]);
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => (string) $source->getKey(),
        'status' => 'draft',
        'visibility' => 'private',
    ]);
    $submission = EventSubmission::query()->create([
        'event_id' => (string) $source->getKey(),
        'event_occurrence_id' => (string) $occurrence->getKey(),
        'event_session_id' => null,
        'status' => SubmissionPending::class,
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Replacement Source Submitter', 'submission_kind' => 'occurrence'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $request = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($request)->not->toBeNull();

    $replacement = Event::factory()->create([
        'title' => 'Replacement Cancellation Target',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(5),
        'ends_at' => now()->addDays(5)->addHour(),
    ]);

    app(EventChangePublisher::class)->publish(
        eventId: (string) $source->getKey(),
        actorId: (string) $admin->getKey(),
        type: EventChangeType::ReplacementLinked,
        publicMessage: 'Replacement event linked.',
        replacementEventId: (string) $replacement->getKey(),
        notify: false,
    );

    expect((string) $source->fresh()->status)->toBe('cancelled')
        ->and($request->fresh()->status)->toBe('cancelled')
        ->and(EventApprovalRequest::query()
            ->where('approvable_type', (new (ModelResolver::submissionClass()))->getMorphClass())
            ->where('approvable_id', (string) $submission->getKey())
            ->where('status', 'pending')
            ->exists())->toBeFalse();
});
