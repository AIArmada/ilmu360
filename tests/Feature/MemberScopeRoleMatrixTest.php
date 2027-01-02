<?php

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\Policies\EventPolicy;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Policies\InstitutionPolicy;
use App\Features\Membership\Api\MemberInvitationAccess;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Services\MemberPermissionGate;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Policies\PersonPolicy;
use App\Features\References\Models\Reference;
use App\Features\References\Policies\ReferencePolicy;
use App\Models\User;

beforeEach(function (): void {
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
});

function memberMatrixPermissions(): array
{
    return [
        'view' => 10,
        'create' => 50,
        'update' => 80,
        'delete' => 100,
        'transferOwnership' => 100,
        'manageMembers' => 80,
        'approve' => 80,
        'manageDonationChannels' => 80,
        'viewRegistrations' => 10,
        'manageAttendance' => 80,
        'manageAdmissions' => 80,
        'exportRegistrations' => 80,
    ];
}

function memberMatrixWeight(string $role): int
{
    return [
        'owner' => 100,
        'admin' => 80,
        'editor' => 50,
        'viewer' => 10,
    ][$role];
}

function grantGlobalRole(User $user, string $roleName): void
{
    Authz::withScope(null, function () use ($user, $roleName): void {
        Role::findOrCreate($roleName, 'web');
        $user->syncRoles([$roleName]);
    }, $user);
}

it('enforces every scoped permission for every role across member subject types', function (string $subjectType, string $roleName) {
    $role = MemberRole::from($roleName);
    $user = User::factory()->create();
    $subject = match ($subjectType) {
        'institution' => Institution::factory()->create(),
        'person' => Person::factory()->create(),
        'reference' => Reference::factory()->create(),
        'event' => Event::factory()->create(),
    };
    $otherSubject = match ($subjectType) {
        'institution' => Institution::factory()->create(),
        'person' => Person::factory()->create(),
        'reference' => Reference::factory()->create(),
        'event' => Event::factory()->create(),
    };

    addTestMember($subject, $user, $role);

    $gate = app(MemberPermissionGate::class);
    $type = MemberSubjectType::from($subjectType);
    $weight = memberMatrixWeight($roleName);

    foreach (memberMatrixPermissions() as $permission => $threshold) {
        if ($subjectType === 'person' && $permission === 'delete') {
            $threshold = 80;
        }

        $expected = $weight >= $threshold;
        $permissionKey = "{$subjectType}.{$permission}";
        $subjectId = (string) $subject->getKey();
        $otherId = (string) $otherSubject->getKey();

        expect($gate->canSubject($user, $permissionKey, $type, $subjectId))->toBe($expected, "canSubject {$subjectType} {$roleName} {$permission}")
            ->and($gate->canOnSubject((string) $user->getKey(), $permissionKey, $type, $subjectId))->toBe($expected, "canOnSubject {$subjectType} {$roleName} {$permission}")
            ->and($gate->canSubject($user, $permissionKey, $type, $otherId))->toBeFalse("other subject {$subjectType} {$roleName} {$permission}")
            ->and($gate->canSubject($user, $permissionKey, $type, 'not-a-uuid'))->toBeFalse("invalid subject {$subjectType} {$roleName} {$permission}")
            ->and($gate->canOnSubject((string) $user->getKey(), $permissionKey, $type, $otherId))->toBeFalse("canOnSubject other {$subjectType} {$roleName} {$permission}")
            ->and($gate->subjectMembersWithPermission($type, $subjectId, $permissionKey))->toBe(
                $expected ? [(string) $user->getKey()] : [],
                "membersWithPermission {$subjectType} {$roleName} {$permission}",
            );

        $hasAny = $gate->hasAnyOnSubjectType((string) $user->getKey(), $permissionKey, $type);
        expect($hasAny)->toBe($expected, "hasAnyOnSubjectType {$subjectType} {$roleName} {$permission}");
    }

    $nonMember = User::factory()->create();
    foreach (memberMatrixPermissions() as $permission => $threshold) {
        $permissionKey = "{$subjectType}.{$permission}";
        expect($gate->canSubject($nonMember, $permissionKey, $type, (string) $subject->getKey()))->toBeFalse("non-member {$subjectType} {$permission}")
            ->and($gate->canOnSubject((string) $nonMember->getKey(), $permissionKey, $type, (string) $subject->getKey()))->toBeFalse("non-member canOn {$subjectType} {$permission}");
    }

    $typedCheck = match ($subjectType) {
        'institution' => $gate->canInstitution($user, 'institution.update', $subject),
        'person' => $gate->canPerson($user, 'person.update', $subject),
        'reference' => $gate->canReference($user, 'reference.update', $subject),
        'event' => $gate->canEvent($user, 'event.update', $subject),
    };
    expect($typedCheck)->toBe($weight >= 80, "typed update check {$subjectType} {$roleName}");
})->with([
    ['institution', 'owner'],
    ['institution', 'admin'],
    ['institution', 'editor'],
    ['institution', 'viewer'],
    ['person', 'owner'],
    ['person', 'admin'],
    ['person', 'editor'],
    ['person', 'viewer'],
    ['reference', 'owner'],
    ['reference', 'admin'],
    ['reference', 'editor'],
    ['reference', 'viewer'],
    ['event', 'owner'],
    ['event', 'admin'],
    ['event', 'editor'],
    ['event', 'viewer'],
]);

it('enforces organization member role permissions', function (string $roleName) {
    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Matrix Org '.$roleName]);
    $user = $roleName === 'owner' ? $owner : User::factory()->create();

    if ($roleName !== 'owner') {
        AddMemberAction::make()->handle($organization, $user, MemberRole::from($roleName));
    }

    $gate = app(MemberPermissionGate::class);
    $type = MemberSubjectType::Organization;
    $weight = memberMatrixWeight($roleName);

    foreach (memberMatrixPermissions() as $permission => $threshold) {
        $expected = $weight >= $threshold;
        $permissionKey = "organization.{$permission}";

        expect($gate->canSubject($user, $permissionKey, $type, (string) $organization->getKey()))->toBe($expected, "organization {$roleName} {$permission}")
            ->and($gate->hasAnyOrganizationPermission($user, $permissionKey))->toBe($expected, "organization hasAny {$roleName} {$permission}");
    }
})->with(['owner', 'admin', 'editor', 'viewer']);

it('allows organization event creation only for organization owners and admins', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $editor = User::factory()->create();
    $viewer = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Event Creation Org']);

    AddMemberAction::make()->handle($organization, $admin, MemberRole::Admin);
    AddMemberAction::make()->handle($organization, $editor, MemberRole::Editor);
    AddMemberAction::make()->handle($organization, $viewer, MemberRole::Viewer);

    $access = app(App\Features\Organizations\Api\OrganizationAccess::class);
    $id = (string) $organization->getKey();

    expect($access->canCreateEvent((string) $owner->getKey(), $id))->toBeTrue()
        ->and($access->canCreateEvent((string) $admin->getKey(), $id))->toBeTrue()
        ->and($access->canCreateEvent((string) $editor->getKey(), $id))->toBeFalse()
        ->and($access->canCreateEvent((string) $viewer->getKey(), $id))->toBeFalse();
});

it('enforces the directory and event policy matrices', function () {
    $roles = ['owner', 'admin', 'editor', 'viewer'];
    $users = [];

    foreach ($roles as $roleName) {
        $user = User::factory()->create();
        $institution = Institution::factory()->create(['status' => 'verified']);
        $person = Person::factory()->create(['status' => 'pending']);
        $reference = Reference::factory()->create(['status' => 'verified']);
        $event = Event::factory()->create(['status' => 'draft']);
        addTestMember($institution, $user, MemberRole::from($roleName));
        addTestMember($person, $user, MemberRole::from($roleName));
        addTestMember($reference, $user, MemberRole::from($roleName));
        addTestMember($event, $user, MemberRole::from($roleName));
        $users[$roleName] = ['user' => $user, 'institution' => $institution, 'person' => $person, 'reference' => $reference, 'event' => $event];
    }

    $institutionPolicy = app(InstitutionPolicy::class);
    $personPolicy = app(PersonPolicy::class);
    $referencePolicy = app(ReferencePolicy::class);
    $eventPolicy = app(EventPolicy::class);

    foreach ($roles as $roleName) {
        $w = memberMatrixWeight($roleName);
        $u = $users[$roleName];

        expect($institutionPolicy->update($u['user'], $u['institution']))->toBe($w >= 80, "institution update {$roleName}")
            ->and($institutionPolicy->delete($u['user'], $u['institution']))->toBe($w >= 100, "institution delete {$roleName}")
            ->and($institutionPolicy->manageMembers($u['user'], $u['institution']))->toBe($w >= 80, "institution manageMembers {$roleName}")
            ->and($institutionPolicy->manageDonationChannels($u['user'], $u['institution']))->toBe($w >= 80, "institution donation channels {$roleName}")
            ->and($personPolicy->update($u['user'], $u['person']))->toBe($w >= 80, "person update {$roleName}")
            ->and($personPolicy->delete($u['user'], $u['person']))->toBe($w >= 80, "person delete {$roleName}")
            ->and($personPolicy->manageMembers($u['user'], $u['person']))->toBe($w >= 80, "person manageMembers {$roleName}")
            ->and($personPolicy->transferOwnership($u['user'], $u['person']))->toBe($w >= 100, "person transferOwnership {$roleName}")
            ->and($referencePolicy->update($u['user'], $u['reference']))->toBe($w >= 80, "reference update {$roleName}")
            ->and($referencePolicy->delete($u['user'], $u['reference']))->toBe($w >= 100, "reference delete {$roleName}")
            ->and($referencePolicy->manageMembers($u['user'], $u['reference']))->toBe($w >= 80, "reference manageMembers {$roleName}")
            ->and($referencePolicy->approve($u['user'], $u['reference']))->toBe($w >= 80, "reference approve {$roleName}")
            ->and($eventPolicy->update($u['user'], $u['event']))->toBe($w >= 80, "event update {$roleName}")
            ->and($eventPolicy->publishChange($u['user'], $u['event']))->toBe($w >= 80, "event publishChange {$roleName}")
            ->and($eventPolicy->manageMembers($u['user'], $u['event']))->toBe($w >= 80, "event manageMembers {$roleName}")
            ->and($eventPolicy->manageAttendance($u['user'], $u['event']))->toBe($w >= 80, "event manageAttendance {$roleName}")
            ->and($eventPolicy->manageAdmissions($u['user'], $u['event']))->toBe($w >= 80, "event manageAdmissions {$roleName}")
            ->and($eventPolicy->viewRegistrations($u['user'], $u['event']))->toBe($w >= 10, "event viewRegistrations {$roleName}")
            ->and($eventPolicy->exportRegistrations($u['user'], $u['event']))->toBe($w >= 80, "event exportRegistrations {$roleName}")
            ->and($eventPolicy->delete($u['user'], $u['event']))->toBe($w >= 100, "event draft delete {$roleName}");
    }

    $guest = null;
    $pendingInstitution = Institution::factory()->create(['status' => 'pending']);
    $pendingPerson = Person::factory()->create(['status' => 'pending']);
    $pendingReference = Reference::factory()->create(['status' => 'pending']);
    $publicEvent = Event::factory()->create(['status' => 'approved', 'visibility' => 'public', 'published_at' => now()]);
    $privateEvent = Event::factory()->create(['status' => 'approved', 'visibility' => 'private']);

    expect($institutionPolicy->view($guest, $pendingInstitution))->toBeTrue()
        ->and($personPolicy->view($guest, $pendingPerson))->toBeFalse()
        ->and($referencePolicy->view($guest, $pendingReference))->toBeTrue()
        ->and($eventPolicy->view($guest, $publicEvent))->toBeTrue()
        ->and($eventPolicy->view($guest, $privateEvent))->toBeFalse()
        ->and($institutionPolicy->view($guest, $users['owner']['institution']))->toBeTrue();

    $knownUser = User::factory()->create();
    foreach ($roles as $roleName) {
        $u = $users[$roleName];
        expect($personPolicy->view($u['user'], $u['person']))->toBeTrue("pending person view {$roleName}")
            ->and($personPolicy->view($u['user'], $pendingPerson))->toBeFalse("unrelated pending person view {$roleName}");
    }

    $outsider = User::factory()->create();
    foreach (['institution' => $institutionPolicy, 'person' => $personPolicy, 'reference' => $referencePolicy] as $name => $policy) {
        $entity = $users['owner'][$name];
        $ability = $name === 'reference' ? 'update' : 'update';
        expect($policy->{$ability}($outsider, $entity))->toBeFalse("outsider {$name} update");
    }
    expect($eventPolicy->update($outsider, $users['owner']['event']))->toBeFalse();

    grantGlobalRole($knownUser, 'super_admin');
    expect($institutionPolicy->update($knownUser, $pendingInstitution))->toBeTrue()
        ->and($personPolicy->update($knownUser, $pendingPerson))->toBeTrue()
        ->and($referencePolicy->update($knownUser, $pendingReference))->toBeTrue()
        ->and($eventPolicy->update($knownUser, $privateEvent))->toBeTrue()
        ->and($eventPolicy->moderate($knownUser, $privateEvent))->toBeTrue()
        ->and($eventPolicy->delete($knownUser, $privateEvent))->toBeTrue()
        ->and($eventPolicy->create($knownUser))->toBeTrue();

    $admin = User::factory()->create();
    grantGlobalRole($admin, 'admin');
    expect($eventPolicy->moderate($admin, $privateEvent))->toBeTrue()
        ->and($eventPolicy->create($admin))->toBeTrue()
        ->and($eventPolicy->update($admin, $privateEvent))->toBeTrue()
        ->and($eventPolicy->publishChange($admin, $privateEvent))->toBeTrue()
        ->and($eventPolicy->delete($admin, $privateEvent))->toBeFalse();

    $moderator = User::factory()->create();
    grantGlobalRole($moderator, 'moderator');
    expect($eventPolicy->moderate($moderator, $privateEvent))->toBeTrue()
        ->and($eventPolicy->delete($moderator, $privateEvent))->toBeFalse();

    foreach (['editor', 'viewer'] as $globalRole) {
        $globalUser = User::factory()->create();
        grantGlobalRole($globalUser, $globalRole);
        expect($institutionPolicy->update($globalUser, $pendingInstitution))->toBeFalse("global {$globalRole} institution update")
            ->and($personPolicy->update($globalUser, $pendingPerson))->toBeFalse("global {$globalRole} person update")
            ->and($referencePolicy->update($globalUser, $pendingReference))->toBeFalse("global {$globalRole} reference update")
            ->and($eventPolicy->update($globalUser, $privateEvent))->toBeFalse("global {$globalRole} event update");
    }
});

it('keeps direct event members, listed persons, organizers, and public submission approval distinct', function () {
    $policy = app(EventPolicy::class);

    $directOwner = User::factory()->create();
    $directAdmin = User::factory()->create();
    $directEditor = User::factory()->create();
    $directViewer = User::factory()->create();
    $event = Event::factory()->create(['status' => 'draft']);
    foreach (['owner' => $directOwner, 'admin' => $directAdmin, 'editor' => $directEditor, 'viewer' => $directViewer] as $role => $user) {
        addTestMember($event, $user, MemberRole::from($role));
    }

    expect($policy->publishChange($directOwner, $event))->toBeTrue()
        ->and($policy->publishChange($directAdmin, $event))->toBeTrue()
        ->and($policy->publishChange($directEditor, $event))->toBeFalse()
        ->and($policy->publishChange($directViewer, $event))->toBeFalse();

    $pendingEvent = Event::factory()->create(['status' => 'pending', 'visibility' => 'public']);
    EventSubmission::factory()->for($pendingEvent)->create();
    expect($policy->approve($directOwner, $pendingEvent))->toBeFalse()
        ->and($policy->approve($directAdmin, $pendingEvent))->toBeFalse()
        ->and($policy->approve($directEditor, $pendingEvent))->toBeFalse()
        ->and($policy->approve($directViewer, $pendingEvent))->toBeFalse();

    $listedPerson = Person::factory()->create(['status' => 'verified']);
    $listedAdmin = User::factory()->create();
    addTestMember($listedPerson, $listedAdmin, MemberRole::Admin);
    EventKeyPerson::query()->create([
        'event_id' => $pendingEvent->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => $listedPerson->getKey(),
        'role_code' => EventKeyPersonRole::Speaker->value,
        'sort_order' => 1,
        'visibility' => 'public',
    ]);
    expect($policy->update($listedAdmin, $pendingEvent))->toBeTrue()
        ->and($policy->approve($listedAdmin, $pendingEvent))->toBeTrue()
        ->and($policy->publishChange($listedAdmin, $pendingEvent))->toBeFalse()
        ->and($policy->viewRegistrations($listedAdmin, $pendingEvent))->toBeTrue()
        ->and($policy->exportRegistrations($listedAdmin, $pendingEvent))->toBeTrue();

    $organizerPerson = Person::factory()->create(['status' => 'verified']);
    $organizerAdmin = User::factory()->create();
    addTestMember($organizerPerson, $organizerAdmin, MemberRole::Admin);
    $pendingEvent->setPrimaryOrganizer($organizerPerson);
    expect($policy->update($organizerAdmin, $pendingEvent))->toBeTrue()
        ->and($policy->approve($organizerAdmin, $pendingEvent))->toBeTrue()
        ->and($policy->publishChange($organizerAdmin, $pendingEvent))->toBeTrue();

    $organizerInstitution = Institution::factory()->create(['status' => 'verified']);
    $organizerInstitutionAdmin = User::factory()->create();
    addTestMember($organizerInstitution, $organizerInstitutionAdmin, MemberRole::Admin);
    $pendingEvent->setPrimaryOrganizer($organizerInstitution);
    expect($policy->update($organizerInstitutionAdmin, $pendingEvent))->toBeTrue()
        ->and($policy->approve($organizerInstitutionAdmin, $pendingEvent))->toBeTrue()
        ->and($policy->publishChange($organizerInstitutionAdmin, $pendingEvent))->toBeTrue();

    $globalSuper = User::factory()->create();
    grantGlobalRole($globalSuper, 'super_admin');
    $globalAdmin = User::factory()->create();
    grantGlobalRole($globalAdmin, 'admin');
    $globalModerator = User::factory()->create();
    grantGlobalRole($globalModerator, 'moderator');
    expect($policy->approve($globalSuper, $pendingEvent))->toBeTrue()
        ->and($policy->approve($globalModerator, $pendingEvent))->toBeTrue()
        ->and($policy->approve($globalAdmin, $pendingEvent))->toBeTrue();
});

it('enforces member invitation permissions across member roles and subject types', function () {
    $invitationAccess = app(MemberInvitationAccess::class);
    $expectedForRole = ['owner' => true, 'admin' => true, 'editor' => false, 'viewer' => false];

    foreach (['institution', 'person', 'reference'] as $subjectType) {
        foreach ($expectedForRole as $roleName => $expected) {
            $subject = match ($subjectType) {
                'institution' => Institution::factory()->create(),
                'person' => Person::factory()->create(),
                'reference' => Reference::factory()->create(),
            };
            $user = User::factory()->create();
            addTestMember($subject, $user, MemberRole::from($roleName));
            expect($invitationAccess->canInvite($user, MemberSubjectType::from($subjectType), (string) $subject->getKey()))
                ->toBe($expected, "invite {$subjectType} {$roleName}");
        }
    }

    foreach ($expectedForRole as $roleName => $expected) {
        $event = Event::factory()->create(['status' => 'draft']);
        $user = User::factory()->create();
        addTestMember($event, $user, MemberRole::from($roleName));
        expect($invitationAccess->canInvite($user, MemberSubjectType::Event, (string) $event->getKey()))
            ->toBe($expected, "invite event {$roleName}");
    }

    foreach (['owner', 'admin', 'editor', 'viewer'] as $roleName) {
        $owner = User::factory()->create();
        $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Invitation Org '.$roleName]);
        $user = $roleName === 'owner' ? $owner : User::factory()->create();
        if ($roleName !== 'owner') {
            AddMemberAction::make()->handle($organization, $user, MemberRole::from($roleName));
        }
        $expected = in_array($roleName, ['owner', 'admin'], true);
        expect($invitationAccess->canInvite($user, MemberSubjectType::Organization, (string) $organization->getKey()))
            ->toBe($expected, "invite organization {$roleName}");
    }

    $outsider = User::factory()->create();
    expect($invitationAccess->canInvite($outsider, MemberSubjectType::Institution, (string) Institution::factory()->create()->getKey()))->toBeFalse()
        ->and($invitationAccess->canInvite($outsider, MemberSubjectType::Event, ''))->toBeFalse()
        ->and($invitationAccess->canInvite($outsider, MemberSubjectType::Event, (string) Event::factory()->create()->getKey()))->toBeFalse();
});
