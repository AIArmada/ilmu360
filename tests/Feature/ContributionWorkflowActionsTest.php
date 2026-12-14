<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Contributions\Actions\ApproveContributionRequestAction;
use App\Features\Contributions\Actions\CancelContributionRequestAction;
use App\Features\Contributions\Actions\NormalizeContributionSubmissionAction;
use App\Features\Contributions\Actions\RejectContributionRequestAction;
use App\Features\Contributions\Actions\ResolveContributionChangedPayloadAction;
use App\Features\Contributions\Actions\SubmitContributionCreateRequestAction;
use App\Features\Contributions\Actions\SubmitContributionUpdateRequestAction;
use App\Features\Contributions\Api\ContributionRequestReader;
use App\Features\Contributions\Api\ContributionReviewAccess;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Api\StagedContributionCreates;
use App\Features\Contributions\EntryPoints\Ui\ContributionSubjectPresenter;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Contributions\Policies\ContributionRequestPolicy;
use App\Features\Contributions\Queries\ResolveContributionSubjectAction;
use App\Features\Contributions\Queries\ResolveContributionUpdateContextAction;
use App\Features\Contributions\Support\ContributionEntityMetadata;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function assignInstitutionOwnerForContributionActions(User $user, Institution $institution): void
{
    addTestMember($institution, $user, MemberRole::Owner);
}

it('submits contribution create requests through the action layer', function () {
    $proposer = User::factory()->create();

    $request = SubmitContributionCreateRequestAction::run(
        ContributionSubjectType::Institution,
        $proposer,
        [
            'name' => 'Masjid Action',
            'type' => 'masjid',
            'description' => 'Created through action.',
        ],
        'Please review this institution.',
    );

    expect($request->type)->toBe(ContributionRequestType::Create)
        ->and($request->status)->toBe(ContributionRequestStatus::Pending)
        ->and($request->proposer_id)->toBe($proposer->id)
        ->and($request->proposed_data)->toMatchArray([
            'name' => 'Masjid Action',
            'type' => 'masjid',
        ]);
});

it('submits staged contribution create requests with shared entity metadata', function () {
    $proposer = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'pending',
    ]);

    $request = SubmitContributionCreateRequestAction::run(
        ContributionSubjectType::Institution,
        $proposer,
        [
            'name' => $institution->name,
            'type' => 'masjid',
        ],
        'Track staged metadata.',
        $institution,
    );

    expect($request->subject_type)->toBe(ContributionSubjectType::Institution)
        ->and($request->entity_type)->toBe($institution->getMorphClass())
        ->and($request->entity_id)->toBe($institution->id);
});

it('submits staged institution contributions through the action layer', function () {
    $proposer = User::factory()->create();

    $institutionId = app(StagedContributionCreates::class)->submit(
        ContributionSubjectType::Institution,
        [
            'name' => 'Masjid Beraksi',
            'type' => 'masjid',
            'description' => 'Institution created through staged action.',
            'proposer_note' => 'Please review this institution.',
        ],
        (string) $proposer->getKey(),
    );
    $institution = Institution::query()->findOrFail($institutionId);

    $request = ContributionRequest::query()->latest('created_at')->first();

    expect($institution->name)->toBe('Masjid Beraksi')
        ->and($institution->status)->toBe(InstitutionStatus::Pending)
        ->and($institution->members()->whereKey($proposer->id)->exists())->toBeFalse()
        ->and($request)->not->toBeNull()
        ->and($request?->entity_id)->toBe($institution->id)
        ->and($request?->proposed_data)->toMatchArray([
            'name' => 'Masjid Beraksi',
            'type' => 'masjid',
        ]);
});

it('submits staged person contributions through the action layer', function () {
    $proposer = User::factory()->create();

    $personId = app(StagedContributionCreates::class)->submit(
        ContributionSubjectType::Person,
        [
            'name' => 'Person Beraksi',
            'gender' => 'male',
            'bio' => 'Person created through staged action.',
            'proposer_note' => 'Please review this person.',
        ],
        (string) $proposer->getKey(),
    );
    $person = Person::query()->findOrFail($personId);

    $request = ContributionRequest::query()->latest('created_at')->first();

    expect($person->name)->toBe('Person Beraksi')
        ->and($person->status)->toBe('pending')
        ->and($request)->not->toBeNull()
        ->and($request?->entity_id)->toBe($person->id)
        ->and($request?->proposed_data)->toMatchArray([
            'name' => 'Person Beraksi',
            'gender' => 'male',
        ]);
});

it('submits contribution update requests through the action layer', function () {
    $proposer = User::factory()->create();
    $reference = Reference::factory()->create([
        'title' => 'Original Action Title',
        'description' => 'Original description.',
    ]);

    $request = SubmitContributionUpdateRequestAction::run(
        $reference,
        $proposer,
        [
            'title' => 'Updated Action Title',
            'description' => 'Updated description.',
        ],
        'Correcting stale content.',
    );

    expect($request->type)->toBe(ContributionRequestType::Update)
        ->and($request->subject_type)->toBe(ContributionSubjectType::Reference)
        ->and($request->original_data)->toMatchArray([
            'title' => 'Original Action Title',
            'description' => 'Original description.',
        ]);
});

it('captures original update data from the locked entity', function () {
    $proposer = User::factory()->create();
    $reference = Reference::factory()->create([
        'title' => 'Initial Locked Snapshot Title',
        'description' => 'Initial locked snapshot description.',
    ]);
    $staleReference = $reference->newQuery()->whereKey($reference->getKey())->firstOrFail();

    $reference->update([
        'title' => 'Current Locked Snapshot Title',
        'description' => 'Current locked snapshot description.',
    ]);

    $request = SubmitContributionUpdateRequestAction::run(
        $staleReference,
        $proposer,
        [
            'title' => 'Proposed Locked Snapshot Title',
            'description' => 'Proposed locked snapshot description.',
        ],
    );

    expect($request->original_data)->toMatchArray([
        'title' => 'Current Locked Snapshot Title',
        'description' => 'Current locked snapshot description.',
    ]);
});

it('rejects update requests when any supported entity already has a pending request', function (ContributionSubjectType $subjectType) {
    $proposer = User::factory()->create();
    $existingProposer = User::factory()->create();

    $entity = match ($subjectType) {
        ContributionSubjectType::Event => Event::factory()->create(['status' => 'approved']),
        ContributionSubjectType::Institution => Institution::factory()->create(['status' => 'verified']),
        ContributionSubjectType::Person => Person::factory()->create(['status' => 'verified']),
        ContributionSubjectType::Reference => Reference::factory()->create(['status' => 'verified']),
    };

    ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => $subjectType,
        'entity_type' => $entity->getMorphClass(),
        'entity_id' => $entity->getKey(),
        'proposer_id' => $existingProposer->getKey(),
        'status' => ContributionRequestStatus::Pending,
    ]);

    expect(fn () => SubmitContributionUpdateRequestAction::run(
        $entity,
        $proposer,
        ['title' => 'Updated title'],
    ))->toThrow(ValidationException::class)
        ->and(ContributionRequest::query()
            ->where('entity_type', $entity->getMorphClass())
            ->where('entity_id', $entity->getKey())->count())->toBe(1);
})->with([
    'speaker' => ContributionSubjectType::Person,
    'institution' => ContributionSubjectType::Institution,
    'event' => ContributionSubjectType::Event,
    'reference' => ContributionSubjectType::Reference,
]);

it('allows a new update request after an earlier request is no longer pending', function () {
    $proposer = User::factory()->create();
    $reference = Reference::factory()->create(['status' => 'verified']);
    $previousRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Reference,
        'entity_type' => $reference->getMorphClass(),
        'entity_id' => $reference->getKey(),
        'proposer_id' => User::factory()->create()->getKey(),
        'status' => ContributionRequestStatus::Approved,
    ]);

    $request = SubmitContributionUpdateRequestAction::run(
        $reference,
        $proposer,
        ['title' => 'Updated after approval'],
    );

    expect($request->id)->not->toBe($previousRequest->id)
        ->and(ContributionRequest::query()
            ->where('entity_type', $reference->getMorphClass())
            ->where('entity_id', $reference->getKey())
            ->where('status', ContributionRequestStatus::Pending)
            ->count())->toBe(1);
});

it('approves staged institution create requests through the action layer without duplication', function () {
    $proposer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole(Role::findOrCreate('moderator', 'web'));
    $institution = Institution::factory()->create([
        'name' => 'Masjid Action Pending',
        'status' => 'pending',
    ]);

    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'name' => $institution->name,
            'type' => 'masjid',
        ],
    ]);

    $approvedRequest = ApproveContributionRequestAction::run($request, $reviewer, 'Approved via action.');

    expect(Institution::query()->where('name', 'Masjid Action Pending')->count())->toBe(1)
        ->and($approvedRequest->status)->toBe(ContributionRequestStatus::Approved)
        ->and($institution->fresh()->status)->toBe(InstitutionStatus::Verified)
        ->and($institution->fresh()->members()->whereKey($proposer->id)->exists())->toBeFalse();
});

it('approves staged create requests when the proposer relation is missing', function () {
    $proposer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole(Role::findOrCreate('moderator', 'web'));
    $institution = Institution::factory()->create([
        'name' => 'Masjid Missing Proposer',
        'status' => 'pending',
    ]);

    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'name' => $institution->name,
            'type' => 'masjid',
        ],
    ]);

    $proposer->delete();
    $request->refresh();

    expect($request->proposer)->toBeNull();

    $approvedRequest = ApproveContributionRequestAction::run($request, $reviewer, 'Approved without proposer.');

    expect($approvedRequest->status)->toBe(ContributionRequestStatus::Approved)
        ->and($institution->fresh()->status)->toBe(InstitutionStatus::Verified);
});

it('cancels pending contribution requests through the action layer', function () {
    $proposer = User::factory()->create();

    $request = ContributionRequest::factory()->create([
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    $cancelledRequest = CancelContributionRequestAction::run($request, $proposer);

    expect($cancelledRequest->status)->toBe(ContributionRequestStatus::Cancelled)
        ->and($cancelledRequest->cancelled_at)->not->toBeNull();
});

it('resolves contribution update context from slug and uuid subjects', function () {
    $person = Person::factory()->create([
        'slug' => 'person-action-subject',
        'name' => 'Person Action Subject',
        'bio' => 'Person bio.',
    ])->fresh();
    $event = Event::factory()->create([
        'title' => 'Action Event',
        'slug' => 'action-event',
    ]);

    $personContext = app(ResolveContributionUpdateContextAction::class)->handle('penceramah', (string) $person->slug);
    $eventContext = app(ResolveContributionUpdateContextAction::class)->handle('majlis', 'action-event');

    expect($personContext['entity']->is($person))->toBeTrue()
        ->and($personContext['initial_state'])->toHaveKey('name', 'Person Action Subject')
        ->and($eventContext['entity']->is($event))->toBeTrue()
        ->and($eventContext['initial_state'])->toHaveKey('title', 'Action Event');
});

it('resolves contribution subjects from slug and uuid identifiers through the action layer', function () {
    $institution = Institution::factory()->create([
        'slug' => 'institusi-tindakan',
        'name' => 'Institusi Tindakan',
    ])->fresh();
    $reference = Reference::factory()->create([
        'slug' => 'tafsir-tindakan',
    ]);

    $resolvedInstitution = app(ResolveContributionSubjectAction::class)->handle('institution', (string) $institution->slug);
    $resolvedReference = app(ResolveContributionSubjectAction::class)->handle('rujukan', 'tafsir-tindakan');

    expect($resolvedInstitution->is($institution))->toBeTrue()
        ->and($resolvedReference->is($reference))->toBeTrue();
});

it('resolves contribution entity metadata through the shared helper', function () {
    $subjects = [
        ContributionSubjectType::Event->value => Event::factory()->create(),
        ContributionSubjectType::Institution->value => Institution::factory()->create(),
        ContributionSubjectType::Person->value => Person::factory()->create(),
        ContributionSubjectType::Reference->value => Reference::factory()->create(),
    ];

    foreach ($subjects as $subjectTypeValue => $entity) {
        expect(ContributionEntityMetadata::for($entity))->toBe([
            'subject_type' => ContributionSubjectType::from($subjectTypeValue),
            'entity_type' => $entity->getMorphClass(),
            'entity_id' => (string) $entity->getKey(),
        ]);
    }
});

it('keeps user pending contribution lookups separate from entity wide pending lookups', function () {
    $this->freezeTime();

    $proposer = User::factory()->create();
    $institution = Institution::factory()->create();
    $olderRequest = ContributionRequest::factory()->create([
        'proposer_id' => $proposer->id,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'status' => ContributionRequestStatus::Pending,
        'created_at' => now()->subDay(),
    ]);
    $latestRequest = ContributionRequest::factory()->create([
        'proposer_id' => $proposer->id,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'status' => ContributionRequestStatus::Pending,
    ]);
    $otherProposerRequest = ContributionRequest::factory()->create([
        'proposer_id' => User::factory()->create()->getKey(),
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'status' => ContributionRequestStatus::Pending,
        'created_at' => now()->addHour(),
    ]);
    ContributionRequest::factory()->create([
        'proposer_id' => $proposer->id,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'status' => ContributionRequestStatus::Approved,
        'created_at' => now()->addHours(2),
    ]);
    ContributionRequest::factory()->create([
        'proposer_id' => $proposer->id,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => Institution::factory()->create()->getKey(),
        'status' => ContributionRequestStatus::Pending,
        'created_at' => now()->addHours(3),
    ]);

    $resolvedRequestId = app(ContributionRequestReader::class)->pendingRequestIdForProposerAndEntity(
        (string) $proposer->getKey(),
        $institution->getMorphClass(),
        (string) $institution->getKey(),
    );
    $entityRequestId = app(ContributionRequestReader::class)->pendingRequestIdForEntity(
        $institution->getMorphClass(),
        (string) $institution->getKey(),
    );

    expect($resolvedRequestId)->toBe((string) $latestRequest->getKey())
        ->and($resolvedRequestId)->not->toBe((string) $olderRequest->getKey())
        ->and($entityRequestId)->toBe((string) $otherProposerRequest->getKey());
});

it('presents contribution subject labels and links', function () {
    $person = Person::factory()->create();

    $presentation = app(ContributionSubjectPresenter::class)->present($person);

    expect($presentation)->toBe([
        'subject_label' => __('Speaker'),
        'subject_title' => $person->formatted_name,
        'redirect_url' => route('persons.show', $person),
    ]);
});

it('resolves changed contribution payloads through the action layer', function () {
    $startsAt = Carbon::parse('2026-05-01 12:00:00', 'UTC');

    $changes = app(ResolveContributionChangedPayloadAction::class)->handle(
        [
            'visibility' => 'public',
            'starts_at' => $startsAt,
            'disciplines' => Collection::make(['aqidah', 'fiqh']),
            'address' => [
                'line1' => 'New line',
            ],
            'ignored_field' => 'skip me',
        ],
        [
            'visibility' => 'public',
            'starts_at' => $startsAt->toISOString(),
            'disciplines' => ['aqidah', 'fiqh'],
            'address' => [
                'line1' => 'Old line',
            ],
        ],
    );

    expect($changes)->toBe([
        'address' => [
            'line1' => 'New line',
        ],
    ]);
});

it('resolves contribution submission state through the action layer', function () {
    $submissionState = app(NormalizeContributionSubmissionAction::class)->handle([
        'name' => 'Masjid Refactor',
        'proposer_note' => '  Please review this carefully.  ',
        'description' => 'Normalized through action.',
    ]);

    expect($submissionState)->toBe([
        'state' => [
            'name' => 'Masjid Refactor',
            'description' => 'Normalized through action.',
        ],
        'proposer_note' => 'Please review this carefully.',
    ]);
});

it('authorizes contribution review through the policy', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    assignInstitutionOwnerForContributionActions($owner, $institution);

    expect(app(ContributionRequestPolicy::class)->review($owner, $request))->toBeTrue()
        ->and(app(ContributionRequestPolicy::class)->review($stranger, $request))->toBeFalse();
});

it('resolves only reviewable pending contribution approvals through the action layer', function () {
    $owner = User::factory()->create();
    $proposer = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    $reviewableRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);
    $hiddenCreateRequest = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    assignInstitutionOwnerForContributionActions($owner, $institution);

    $pendingApprovalIds = app(ContributionReviewAccess::class)->pendingRequestIds((string) $owner->getKey());

    expect($pendingApprovalIds)->toBe([(string) $reviewableRequest->getKey()])
        ->and($pendingApprovalIds)->not->toContain((string) $hiddenCreateRequest->getKey());
});

it('resolves reviewable contribution requests through the action layer', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    assignInstitutionOwnerForContributionActions($owner, $institution);

    $resolvedRequestId = app(ContributionReviewAccess::class)->reviewableRequestId((string) $owner->getKey(), $request->id);

    expect($resolvedRequestId)->toBe((string) $request->getKey())
        ->and(fn () => app(ContributionReviewAccess::class)->reviewableRequestId((string) $stranger->getKey(), $request->id))->toThrow(HttpException::class);
});

it('resolves only the proposer owned contribution request for cancel flows', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $request = ContributionRequest::factory()->create([
        'proposer_id' => $owner->id,
        'status' => ContributionRequestStatus::Pending,
    ]);

    $reader = app(ContributionRequestReader::class);
    $resolvedRequest = ContributionRequest::query()->with('entity')->findOrFail(
        $reader->findRequestIdForProposer((string) $owner->getKey(), $request->id)
    );

    expect($resolvedRequest->is($request))->toBeTrue()
        ->and(fn () => ContributionRequest::query()->with('entity')->findOrFail(
            $reader->findRequestIdForProposer((string) $stranger->getKey(), $request->id)
        ))->toThrow(ModelNotFoundException::class);
});

it('deactivates the staged record when a pending create request is cancelled', function (string $subjectType) {
    $proposer = User::factory()->create();

    $entity = match ($subjectType) {
        ContributionSubjectType::Institution->value => Institution::factory()->create(['status' => 'pending']),
        ContributionSubjectType::Person->value => Person::factory()->create(['status' => 'pending']),
        ContributionSubjectType::Reference->value => Reference::factory()->create(['status' => 'pending']),
    };

    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => $subjectType,
        'entity_type' => $entity->getMorphClass(),
        'entity_id' => (string) $entity->getKey(),
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => ['name' => 'Staged record'],
    ]);

    $cancelled = CancelContributionRequestAction::run($request, $proposer);
    $status = $entity->fresh()->getAttribute('status');

    expect($cancelled->status)->toBe(ContributionRequestStatus::Cancelled)
        ->and($cancelled->cancelled_at)->not->toBeNull()
        ->and($status instanceof BackedEnum ? $status->value : (string) $status)->toBe('inactive');
})->with([
    'institution' => [ContributionSubjectType::Institution->value],
    'speaker' => [ContributionSubjectType::Person->value],
    'reference' => [ContributionSubjectType::Reference->value],
]);

it('leaves verified staged records untouched when a create request is cancelled', function () {
    $proposer = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);

    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => (string) $institution->getKey(),
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => ['name' => $institution->name],
    ]);

    CancelContributionRequestAction::run($request, $proposer);

    $status = $institution->fresh()->getAttribute('status');

    expect($status instanceof BackedEnum ? $status->value : (string) $status)->toBe('verified');
});

it('notifies the proposer when an update request is approved', function () {
    $proposer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole(Role::findOrCreate('moderator', 'web'));

    $institution = Institution::factory()->create([
        'description' => 'Before update',
        'status' => 'verified',
    ]);

    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => ['description' => 'After update'],
        'original_data' => ['description' => 'Before update'],
    ]);

    $approved = ApproveContributionRequestAction::run($request, $reviewer, 'Approved update.');

    expect($approved->status)->toBe(ContributionRequestStatus::Approved)
        ->and($institution->fresh()->description)->toBe('After update');

    $this->assertDatabaseHas('notification_inboxes', [
        'recipient_id' => $proposer->id,
        'trigger' => 'event_published',
    ]);
});

it('notifies the proposer when an update request is rejected', function () {
    $proposer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole(Role::findOrCreate('moderator', 'web'));

    $institution = Institution::factory()->create([
        'description' => 'Unchanged description',
        'status' => 'verified',
    ]);

    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->id,
        'proposer_id' => $proposer->id,
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => ['description' => 'Rejected update'],
        'original_data' => ['description' => 'Unchanged description'],
    ]);

    $rejected = RejectContributionRequestAction::run($request, $reviewer, 'incorrect_information', 'The description is wrong.');

    expect($rejected->status)->toBe(ContributionRequestStatus::Rejected)
        ->and($institution->fresh()->description)->toBe('Unchanged description');

    $this->assertDatabaseHas('notification_inboxes', [
        'recipient_id' => $proposer->id,
        'trigger' => 'event_cancelled',
    ]);
});

it('rechecks cancellation ownership on the locked contribution row', function (): void {
    $proposer = User::factory()->create();
    $replacement = User::factory()->create();
    $request = ContributionRequest::factory()->create([
        'proposer_id' => $proposer->getKey(),
        'status' => ContributionRequestStatus::Pending,
    ]);
    $stale = $request->fresh();
    $request->forceFill(['proposer_id' => $replacement->getKey()])->save();

    expect(fn () => CancelContributionRequestAction::run($stale, $proposer))
        ->toThrow(RuntimeException::class, 'Only the original proposer can cancel this request.')
        ->and($request->fresh()->status)->toBe(ContributionRequestStatus::Pending);
});

it('rejects unauthorized direct contribution reviews without mutating the request', function (string $decision): void {
    $reviewer = User::factory()->create();
    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'status' => ContributionRequestStatus::Pending,
    ]);

    expect(fn () => match ($decision) {
        'approve' => ApproveContributionRequestAction::run($request, $reviewer),
        'reject' => RejectContributionRequestAction::run($request, $reviewer, 'duplicate'),
    })->toThrow(Illuminate\Auth\Access\AuthorizationException::class)
        ->and($request->refresh()->status)->toBe(ContributionRequestStatus::Pending);
})->with(['approve', 'reject']);

it('restores staged media and suppresses review notifications when an outer contribution transaction rolls back', function (string $decision): void {
    Illuminate\Support\Facades\Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    $proposer = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole(Role::findOrCreate('moderator', 'web'));
    $institution = Institution::factory()->create(['status' => 'verified']);
    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->getKey(),
        'proposer_id' => $proposer->getKey(),
        'status' => ContributionRequestStatus::Pending,
    ]);
    $media = $request->addMedia(fakeGeneratedImageUpload('pending.png', 800, 800))->toMediaCollection('pending_media', 'public');
    $path = $media->getPathRelativeToRoot();
    $notifier = Mockery::mock(App\Features\Contributions\Support\ContributionRequestNotifier::class);
    $notifier->shouldNotReceive('notifyRequestRejected');
    $this->app->instance(App\Features\Contributions\Support\ContributionRequestNotifier::class, $notifier);

    expect(fn () => Illuminate\Support\Facades\DB::transaction(function () use ($decision, $request, $proposer, $reviewer): void {
        match ($decision) {
            'cancel' => CancelContributionRequestAction::run($request, $proposer),
            'reject' => RejectContributionRequestAction::run($request, $reviewer, 'incorrect_information'),
        };

        expect($request->fresh()->getPendingMedia())->toBeEmpty();

        throw new RuntimeException('Rollback contribution decision.');
    }))->toThrow(RuntimeException::class, 'Rollback contribution decision.')
        ->and($request->refresh()->status)->toBe(ContributionRequestStatus::Pending)
        ->and($request->getPendingMedia())->toHaveCount(1)
        ->and(Illuminate\Support\Facades\Storage::disk('public')->exists($path))->toBeTrue();
})->with(['cancel', 'reject']);

it('rejects vetoed contribution creation instead of returning an unsaved request', function (): void {
    $proposer = User::factory()->create();

    ContributionRequest::creating(static fn (): bool => false);

    expect(fn () => SubmitContributionCreateRequestAction::run(
        ContributionSubjectType::Institution,
        $proposer,
        ['name' => 'Vetoed contribution'],
    ))->toThrow(RuntimeException::class, 'not saved')
        ->and(ContributionRequest::query()->where('proposer_id', $proposer->getKey())->exists())->toBeFalse();
});

it('does not stage media when contribution update creation is vetoed', function (): void {
    $proposer = User::factory()->create();
    $institution = Institution::factory()->create();
    $staged = false;

    ContributionRequest::creating(static fn (): bool => false);

    expect(fn () => SubmitContributionUpdateRequestAction::run(
        $institution,
        $proposer,
        ['name' => 'Vetoed contribution'],
        stageMedia: function () use (&$staged): void {
            $staged = true;
        },
    ))->toThrow(RuntimeException::class, 'not saved')
        ->and($staged)->toBeFalse()
        ->and(ContributionRequest::query()->where('proposer_id', $proposer->getKey())->exists())->toBeFalse();
});
