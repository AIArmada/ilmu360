<?php

use AIArmada\Membership\Drivers\EmailInvitationChannel;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipApplications;
use App\Features\Membership\Api\MembershipAuthorization;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MembershipInvitations;
use App\Features\Membership\Api\MembershipSubjectCatalog;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Api\SubmitMembershipApplicationInput;
use App\Features\Membership\Contributors\MembershipAccountLifecycleContributor;
use App\Features\Membership\FeatureServiceProvider as MembershipFeatureServiceProvider;
use App\Features\Membership\Models\MemberInvitation;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Membership\Services\EloquentMembershipSubjectCatalog;
use App\Features\Membership\Services\MembershipApplicationsService;
use App\Features\Membership\Services\MembershipAuthorizationService;
use App\Features\Membership\Services\MembershipCommandsService;
use App\Features\Membership\Services\MembershipDirectoryService;
use App\Features\Membership\Services\MembershipInvitationsService;
use App\Features\Organizations\FeatureServiceProvider as OrganizationsFeatureServiceProvider;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Shared\Auth\AccountLifecycleContributor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

it('binds the membership seams to feature services and the subject catalog to its root adapter', function (): void {
    expect(app(MembershipDirectory::class))->toBeInstanceOf(MembershipDirectoryService::class)
        ->and(app(MembershipAuthorization::class))->toBeInstanceOf(MembershipAuthorizationService::class)
        ->and(app(MembershipCommands::class))->toBeInstanceOf(MembershipCommandsService::class)
        ->and(app(MembershipApplications::class))->toBeInstanceOf(MembershipApplicationsService::class)
        ->and(app(MembershipInvitations::class))->toBeInstanceOf(MembershipInvitationsService::class)
        ->and(app(MembershipSubjectCatalog::class))->toBeInstanceOf(EloquentMembershipSubjectCatalog::class);
});

it('reads subjects, roles and members from the current member pivots', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $otherInstitution = Institution::factory()->create();

    addTestMember($institution, $user, MemberRole::Admin);

    $directory = app(MembershipDirectory::class);
    $accountId = (string) $user->getKey();
    $institutionId = (string) $institution->getKey();

    $memberships = $directory->membershipsFor($accountId);
    $members = $directory->members(MemberSubjectType::Institution, $institutionId);

    expect($directory->subjectIdsFor($accountId, MemberSubjectType::Institution))
        ->toBe([$institutionId])
        ->and($directory->subjectIdsFor($accountId, MemberSubjectType::Institution, 'owner'))->toBeEmpty()
        ->and($directory->hasRole($accountId, MemberSubjectType::Institution, $institutionId, 'admin'))
        ->toBeTrue()
        ->and($directory->hasRole($accountId, MemberSubjectType::Institution, (string) $otherInstitution->getKey(), 'admin'))
        ->toBeFalse()
        ->and($directory->hasAnyRole($accountId, MemberSubjectType::Institution, $institutionId, ['owner', 'admin']))
        ->toBeTrue()
        ->and($memberships)->toHaveCount(1)
        ->and($memberships[0]->accountId)->toBe($accountId)
        ->and($memberships[0]->subjectId)->toBe($institutionId)
        ->and($members)->toHaveCount(1)
        ->and($members[0]->role)->toBe('admin')
        ->and($directory->membershipsFor($accountId, MemberSubjectType::Person))->toBeEmpty();
});

it('authorizes through the current member permission rules', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();

    addTestMember($institution, $user, MemberRole::Admin);

    $authorization = app(MembershipAuthorization::class);
    $accountId = (string) $user->getKey();
    $institutionId = (string) $institution->getKey();

    expect($authorization->can($accountId, 'institution.update', MemberSubjectType::Institution, $institutionId))
        ->toBeTrue()
        ->and($authorization->can($accountId, 'institution.delete', MemberSubjectType::Institution, $institutionId))
        ->toBeFalse()
        ->and($authorization->hasAny($accountId, 'institution.update', MemberSubjectType::Institution))
        ->toBeTrue()
        ->and($authorization->hasAny($accountId, 'unknown.permission', MemberSubjectType::Institution))
        ->toBeFalse()
        ->and($authorization->membersWithPermission(MemberSubjectType::Institution, $institutionId, 'institution.update'))
        ->toContain($accountId)
        ->and($authorization->membersWithPermission(MemberSubjectType::Institution, $institutionId, 'institution.delete'))->toBeEmpty();
});

it('authorizes event access through person membership', function (): void {
    $user = User::factory()->create();
    $person = Person::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'published_at' => now(),
        'visibility' => 'private',
    ]);

    addTestMember($person, $user, MemberRole::Admin);

    EventKeyPerson::query()->create([
        'event_id' => $event->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => $person->getKey(),
        'role_code' => EventKeyPersonRole::Speaker->value,
        'sort_order' => 1,
        'visibility' => 'public',
    ]);

    $authorization = app(MembershipAuthorization::class);

    expect($authorization->canThroughPerson((string) $user->getKey(), 'event.delete', (string) $event->getKey()))
        ->toBeTrue()
        ->and($authorization->canThroughPerson((string) $user->getKey(), 'unknown.permission', (string) $event->getKey()))
        ->toBeFalse();
});

it('registers the membership and organizations feature providers exactly once', function (): void {
    $providers = require base_path('bootstrap/providers.php');
    $loaded = app()->getLoadedProviders();

    expect(array_keys($providers, App\Platform\PlatformServiceProvider::class, true))->toHaveCount(1)
        ->and($loaded)->toHaveKey(MembershipFeatureServiceProvider::class)
        ->and($loaded)->toHaveKey(OrganizationsFeatureServiceProvider::class);
});

it('registers the membership account lifecycle contributor exactly once', function (): void {
    $contributors = collect(app()->tagged(AccountLifecycleContributor::TAG))
        ->filter(static fn (mixed $contributor): bool => $contributor instanceof MembershipAccountLifecycleContributor)
        ->values();

    expect($contributors)->toHaveCount(1)
        ->and($contributors->first()?->key())->toBe('membership')
        ->and($contributors->first()?->priority())->toBe(90);
});

it('resolves membership subjects through directory, organization and event boundaries', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Katalog']);
    $person = Person::factory()->create(['name' => 'Ahmad Katalog']);
    $reference = Reference::factory()->create([
        'title' => 'Kitab Katalog',
        'slug' => 'kitab-katalog',
        'status' => 'verified',
    ]);
    $event = Event::factory()->create([
        'title' => 'Majlis Katalog',
        'slug' => 'majlis-katalog',
    ]);
    $organization = CreateOrganizationAction::make()->handle($user, ['name' => 'Organisasi Katalog']);

    addTestMember($institution, $user, MemberRole::Viewer);
    addTestMember($person, $user, MemberRole::Viewer);
    addTestMember($reference, $user, MemberRole::Viewer);
    addTestMember($event, $user, MemberRole::Viewer);

    $catalog = app(MembershipSubjectCatalog::class);
    $accountId = (string) $user->getKey();

    $institutionSubject = $catalog->find(MemberSubjectType::Institution, (string) $institution->getKey());
    $personSubject = $catalog->find(MemberSubjectType::Person, (string) $person->getKey());
    $referenceSubject = $catalog->find(MemberSubjectType::Reference, (string) $reference->getKey());
    $eventSubject = $catalog->find(MemberSubjectType::Event, (string) $event->getKey());
    $organizationSubject = $catalog->find(MemberSubjectType::Organization, (string) $organization->getKey());

    expect($institutionSubject?->label)->toBe('Masjid Katalog')
        ->and($institutionSubject?->publicUrl)->toBe(route('institutions.show', $institution))
        ->and($personSubject?->label)->toBe($person->formatted_name)
        ->and($referenceSubject?->label)->toBe($reference->displayTitle())
        ->and($eventSubject?->label)->toBe('Majlis Katalog')
        ->and($eventSubject?->publicUrl)->toBe(route('events.show', ['event' => 'majlis-katalog']))
        ->and($organizationSubject?->label)->toBe('Organisasi Katalog')
        ->and($catalog->exists(MemberSubjectType::Institution, (string) $institution->getKey()))->toBeTrue()
        ->and($catalog->find(MemberSubjectType::Institution, 'missing-subject'))->toBeNull()
        ->and(array_map(static fn ($subject): string => $subject->id, $catalog->forAccount($accountId, MemberSubjectType::Institution)))
        ->toBe([(string) $institution->getKey()])
        ->and(array_map(static fn ($subject): string => $subject->id, $catalog->forAccount($accountId, MemberSubjectType::Organization)))
        ->toBe([(string) $organization->getKey()]);

    $catalogSource = file_get_contents(base_path('app/Features/Membership/Services/EloquentMembershipSubjectCatalog.php'));

    expect($catalogSource)->toBeString()
        ->and($catalogSource)->not->toContain('App\\Models\\');
});

it('writes membership pivots through the command boundary', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $commands = app(MembershipCommands::class);
    $directory = app(MembershipDirectory::class);

    $accountId = (string) $user->getKey();
    $institutionId = (string) $institution->getKey();

    $commands->addMember(MemberSubjectType::Institution, $institutionId, $accountId, 'viewer');

    expect($directory->hasRole($accountId, MemberSubjectType::Institution, $institutionId, 'viewer'))->toBeTrue();

    $commands->changeMemberRole(MemberSubjectType::Institution, $institutionId, $accountId, 'editor');

    expect($directory->hasRole($accountId, MemberSubjectType::Institution, $institutionId, 'editor'))->toBeTrue()
        ->and($directory->hasRole($accountId, MemberSubjectType::Institution, $institutionId, 'viewer'))->toBeFalse();

    $commands->removeMember(MemberSubjectType::Institution, $institutionId, $accountId);

    expect($directory->hasRole($accountId, MemberSubjectType::Institution, $institutionId, 'editor'))->toBeFalse();
});

it('reads applications and invitations through the feature query boundaries', function (): void {
    $applicant = User::factory()->create();
    $reviewer = User::factory()->create();
    $institution = Institution::factory()->create();

    $application = MembershipApplication::factory()->create([
        'subject_type' => 'institution',
        'subject_id' => $institution->getKey(),
        'applicant_id' => $applicant->getKey(),
        'reviewer_id' => $reviewer->getKey(),
    ]);

    $applications = app(MembershipApplications::class);
    $applicantId = (string) $applicant->getKey();
    $applicationId = (string) $application->getKey();

    $applicantApplications = $applications->forApplicantPage($applicantId, 1, 20)['items'];

    expect($applicantApplications[0]->application->id ?? null)->toBe($applicationId)
        ->and($applicantApplications[0]->subjectTitle)->toBe($institution->name)
        ->and($applicantApplications[0]->applicantPayload($applicantId)['can_cancel'])->toBeTrue()
        ->and($applications->find($applicationId)?->reviewer?->id)->toBe((string) $reviewer->getKey());

    $inviter = User::factory()->create();
    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => 'institution',
        'subject_id' => $institution->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => 'invitee@example.com',
        'role' => MemberRole::Viewer->spatieRoleName(),
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue('seam-invitation-token')->save();

    addTestMember($institution, $inviter, MemberRole::Admin);
    $invitations = app(MembershipInvitations::class);

    expect($invitations->findByToken('seam-invitation-token')?->recipient)->toBe('invitee@example.com')
        ->and($invitations->pendingForSubject(MemberSubjectType::Institution, (string) $institution->getKey(), $inviter))->toHaveCount(1)
        ->and($invitations->pendingExistsForRecipient(MemberSubjectType::Institution, (string) $institution->getKey(), EmailInvitationChannel::CHANNEL, 'invitee@example.com', $inviter))->toBeTrue()
        ->and($invitations->find((string) $invitation->getKey(), $inviter)?->id)->toBe((string) $invitation->getKey());
});

it('submits, cancels and discards applications through the feature boundary', function (): void {
    $applicant = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);

    $applications = app(MembershipApplications::class);
    $applicantId = (string) $applicant->getKey();

    $submitted = $applications->submit(new SubmitMembershipApplicationInput(
        subjectType: MemberSubjectType::Institution,
        subjectId: (string) $institution->getKey(),
        accountId: $applicantId,
        justification: 'I help manage this institution.',
    ));

    expect($submitted->application->status)->toBe('pending')
        ->and($applications->forApplicantPage($applicantId, 1, 20)['items'])->toHaveCount(1);

    $cancelled = $applications->cancelForApplicant($applicantId, $submitted->application->id);

    expect($cancelled?->application->status)->toBe('cancelled')
        ->and(fn () => $applications->discard($submitted->application->id))->toThrow(ValidationException::class)
        ->and($applications->find($submitted->application->id)?->application->status)->toBe('cancelled');

    $pending = $applications->submit(new SubmitMembershipApplicationInput(
        subjectType: MemberSubjectType::Institution,
        subjectId: (string) $institution->getKey(),
        accountId: $applicantId,
        justification: 'I help manage this institution.',
    ));
    $applications->discard($pending->application->id);

    expect($applications->find($pending->application->id))->toBeNull();
});

it('writes the invitation lifecycle through the invitation boundary', function (): void {
    Notification::fake();

    $inviter = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'boundary-invitee@example.com']);
    $institution = Institution::factory()->create(['status' => 'verified']);
    addTestMember($institution, $inviter, MemberRole::Admin);
    $invitations = app(MembershipInvitations::class);
    $institutionId = (string) $institution->getKey();

    Illuminate\Support\Str::createRandomStringsUsing(static fn (int $length): string => str_repeat('a', $length));
    try {
        $invited = $invitations->invite(
            MemberSubjectType::Institution,
            $institutionId,
            EmailInvitationChannel::CHANNEL,
            'Boundary-Invitee@example.com',
            'admin',
            (string) $inviter->getKey(),
        );
    } finally {
        Illuminate\Support\Str::createRandomStringsNormally();
    }

    expect($invited->recipient)->toBe('boundary-invitee@example.com')
        ->and($invited->role)->toBe('admin')
        ->and($invited->isValid)->toBeTrue()
        ->and($invitations->pendingExistsForRecipient(MemberSubjectType::Institution, $institutionId, EmailInvitationChannel::CHANNEL, 'boundary-invitee@example.com', $inviter))->toBeTrue()
        ->and($invitations->pendingExistsForRecipient(MemberSubjectType::Institution, $institutionId, EmailInvitationChannel::CHANNEL, ' BOUNDARY-INVITEE@example.com ', $inviter))->toBeTrue()
        ->and($invitations->pendingExistsForRecipient(MemberSubjectType::Institution, $institutionId, EmailInvitationChannel::CHANNEL, 'invalid-email', $inviter))->toBeFalse()
        ->and($invitations->pendingExistsForRecipient(MemberSubjectType::Institution, $institutionId, 'unregistered-channel', 'boundary-invitee@example.com', $inviter))->toBeFalse()
        ->and(fn () => $invitations->invite(
            MemberSubjectType::Institution,
            $institutionId,
            EmailInvitationChannel::CHANNEL,
            'boundary-invitee@example.com',
            'viewer',
            (string) $inviter->getKey(),
        ))->toThrow(ValidationException::class);

    $accepted = $invitations->accept($invited->id, (string) $invitee->getKey(), str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64))));

    expect($accepted->status)->toBe('accepted')
        ->and($institution->members()->whereKey($invitee->getKey())->exists())->toBeTrue();

    $pending = $invitations->invite(
        MemberSubjectType::Institution,
        $institutionId,
        EmailInvitationChannel::CHANNEL,
        'revoked-invitee@example.com',
        'viewer',
        (string) $inviter->getKey(),
    );

    $invitations->revoke($pending->id, (string) $inviter->getKey());

    expect($invitations->find($pending->id, $inviter)?->status)->toBe('revoked');
});

it('fails closed for malformed identifiers at membership read and authorization boundaries', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $directory = app(MembershipDirectory::class);
    $authorization = app(MembershipAuthorization::class);
    $catalog = app(MembershipSubjectCatalog::class);
    $type = MemberSubjectType::Institution;
    $id = (string) $user->getKey();

    expect($directory->subjectIdsFor('invalid-id', $type))->toBeEmpty()
        ->and($directory->membershipsFor('invalid-id'))->toBeEmpty()
        ->and($directory->members($type, 'invalid-id'))->toBeEmpty()
        ->and($directory->hasRole('invalid-id', $type, (string) $institution->getKey(), 'owner'))->toBeFalse()
        ->and($directory->hasAnyMembershipForTypes('invalid-id', [$type]))->toBe(['institution' => false])
        ->and($authorization->can($id, 'view', $type, 'invalid-id'))->toBeFalse()
        ->and($authorization->canThroughPerson($id, 'view', 'invalid-id'))->toBeFalse()
        ->and($catalog->find($type, 'invalid-id'))->toBeNull()
        ->and($catalog->applicationSubjects($type, ['invalid-id']))->toBeEmpty();
});

it('rejects malformed membership mutation identifiers before querying UUID columns', function (): void {
    $commands = app(MembershipCommands::class);
    $person = Person::factory()->create();
    $account = User::factory()->create();

    expect(fn () => $commands->assignOwner(MemberSubjectType::Person, 'invalid', (string) $account->getKey()))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class)
        ->and(fn () => $commands->assignOwner(MemberSubjectType::Person, (string) $person->getKey(), 'invalid'))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
});

it('enforces single ownership directly in each host membership pivot', function (string $subjectType): void {
    $subject = match ($subjectType) {
        'institution' => Institution::factory()->create(),
        'person' => Person::factory()->create(),
        'reference' => Reference::factory()->create(),
        'event' => Event::factory()->create(),
    };
    $owner = User::factory()->create();
    $secondUser = User::factory()->create();
    $table = $subjectType.'_members';
    $subjectKey = $subjectType.'_id';
    $role = MemberRole::Owner->spatieRoleName();

    addTestMember($subject, $owner, MemberRole::Owner);

    expect(fn () => DB::transaction(fn () => DB::table($table)->insert([
        $subjectKey => $subject->getKey(),
        'user_id' => $secondUser->getKey(),
        'role' => $role,
    ])))->toThrow(UniqueConstraintViolationException::class)
        ->and(DB::table($table)->where($subjectKey, $subject->getKey())->where('role', $role)->count())->toBe(1);
})->with(['institution', 'person', 'reference', 'event']);
