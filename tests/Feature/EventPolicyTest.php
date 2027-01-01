<?php

use AIArmada\Authz\Facades\Authz;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Contributions\EntryPoints\Admin\AdminContributionRequestReviewService;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\ContributionRequestResource;
use App\Features\Events\Api\AdminEventModeration;
use App\Features\Events\EntryPoints\Filament\Pages\ModerationQueue;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Events\States\EventStatus\Approved;
use App\Features\Events\States\EventStatus\Draft;
use App\Features\Events\States\EventStatus\Pending;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use App\Platform\Auditing\Policies\FilamentAuditPolicy;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    config(['permission.teams' => true]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $previousTeam = getPermissionsTeamId();
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $roleClass = app(PermissionRegistrar::class)->getRoleClass();

    if (! $roleClass::where('name', 'super_admin')->whereNull(app(PermissionRegistrar::class)->teamsKey)->exists()) {
        $roleClass::create(['name' => 'super_admin', 'guard_name' => 'web']);
    }
    if (! $roleClass::where('name', 'moderator')->whereNull(app(PermissionRegistrar::class)->teamsKey)->exists()) {
        $roleClass::create(['name' => 'moderator', 'guard_name' => 'web']);
    }

    setPermissionsTeamId($previousTeam);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function makeEventMember(User $user, Event $event, ?string $roleName = null): void
{
    addTestMember($event, $user, match ($roleName) {
        'organizer' => MemberRole::Owner,
        'editor' => MemberRole::Editor,
        'viewer' => MemberRole::Viewer,
        default => MemberRole::Viewer,
    });

}

describe('viewAny', function () {
    it('allows anyone to view event list', function () {
        $user = User::factory()->create();

        expect($user->can('viewAny', Event::class))->toBeTrue();
    });

    it('allows guests to view event list', function () {
        expect(Gate::forUser(null)->allows('viewAny', Event::class))->toBeTrue();
    });
});

describe('view', function () {
    it('allows anyone to view public approved events', function () {
        $event = Event::factory()->create([
            'visibility' => 'public',
            'status' => Approved::class,
        ]);

        expect(Gate::forUser(null)->allows('view', $event))->toBeTrue();
    });

    it('allows anyone to view unlisted events', function () {
        $event = Event::factory()->create([
            'visibility' => 'unlisted',
            'status' => Approved::class,
        ]);

        expect(Gate::forUser(null)->allows('view', $event))->toBeTrue();
    });

    it('denies guests from viewing private events', function () {
        $event = Event::factory()->create([
            'visibility' => 'private',
        ]);

        expect(Gate::forUser(null)->allows('view', $event))->toBeFalse();
    });

    it('allows event members to view private events', function () {
        $event = Event::factory()->create([
            'visibility' => 'private',
        ]);
        $user = User::factory()->create();

        makeEventMember($user, $event, 'viewer');

        expect($user->can('view', $event))->toBeTrue();
    });

    it('allows submitter to view their own submissions', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'visibility' => 'private',
        ]);
        EventSubmission::factory()->for($event)->for($user, 'submitter')->create();

        expect($user->can('view', $event))->toBeTrue();
    });
});

describe('create', function () {
    it('denies users without scoped event creation access', function () {
        $user = User::factory()->create();

        expect($user->can('create', Event::class))->toBeFalse();
    });

    it('allows global moderators to create events', function () {
        $moderator = User::factory()->create();
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $moderator->assignRole('moderator');

        expect($moderator->can('create', Event::class))->toBeTrue();
    });

    it('allows institution admins to create events', function () {
        $admin = User::factory()->create();
        $institution = Institution::factory()->create();
        addTestMember($institution, $admin, MemberRole::Admin);

        expect($admin->can('create', Event::class))->toBeTrue();
    });

    it('denies institution viewers from creating events', function () {
        $viewer = User::factory()->create();
        $institution = Institution::factory()->create();
        addTestMember($institution, $viewer, MemberRole::Viewer);

        expect($viewer->can('create', Event::class))->toBeFalse();
    });
});

describe('update', function () {
    it('allows super_admin to update any event', function () {
        $admin = User::factory()->create();
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin->assignRole('super_admin');
        $event = Event::factory()->create();

        expect($admin->can('update', $event))->toBeTrue();
    });

    it('allows moderator to update any event', function () {
        $moderator = User::factory()->create();
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $moderator->assignRole('moderator');
        $event = Event::factory()->create();

        expect($moderator->can('update', $event))->toBeTrue();
    });

    it('allows submitter to update their draft submissions', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => Draft::class,
        ]);
        EventSubmission::factory()->for($event)->for($user, 'submitter')->create();

        expect($user->can('update', $event))->toBeTrue();
    });

    it('allows submitter to update their pending submissions', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => Pending::class,
        ]);
        EventSubmission::factory()->for($event)->for($user, 'submitter')->create();

        expect($user->can('update', $event))->toBeTrue();
    });

    it('denies submitter from updating approved events', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => Approved::class,
        ]);
        EventSubmission::factory()->for($event)->for($user, 'submitter')->create();

        expect($user->can('update', $event))->toBeFalse();
    });

    it('allows event member with event.update permission to update event', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => Approved::class,
        ]);

        makeEventMember($user, $event, 'organizer');

        expect($user->can('update', $event))->toBeTrue();
    });

    it('denies event member without event.update permission from updating event', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => Approved::class,
        ]);

        makeEventMember($user, $event, 'viewer');

        expect($user->can('update', $event))->toBeFalse();
    });

    it('denies random user from updating event', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => Approved::class,
        ]);

        expect($user->can('update', $event))->toBeFalse();
    });
});

describe('delete', function () {
    it('allows super_admin to delete any event', function () {
        $admin = User::factory()->create();
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin->assignRole('super_admin');
        $event = Event::factory()->create([
            'status' => Approved::class,
        ]);

        expect($admin->can('delete', $event))->toBeTrue();
    });

    it('denies moderator from deleting approved events', function () {
        $moderator = User::factory()->create();
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $moderator->assignRole('moderator');
        $event = Event::factory()->create([
            'status' => Approved::class,
        ]);

        expect($moderator->can('delete', $event))->toBeFalse();
    });

    it('allows event member with event.delete permission to delete draft events', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => Draft::class,
        ]);

        makeEventMember($user, $event, 'organizer');

        expect($user->can('delete', $event))->toBeTrue();
    });

    it('denies event member without event.delete permission from deleting draft events', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => Draft::class,
        ]);

        makeEventMember($user, $event, 'editor');

        expect($user->can('delete', $event))->toBeFalse();
    });

    it('denies member with event.delete from deleting approved events', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create([
            'status' => Approved::class,
        ]);

        makeEventMember($user, $event, 'organizer');

        expect($user->can('delete', $event))->toBeFalse();
    });
});

describe('moderate', function () {
    it('allows super_admin to moderate events', function () {
        $admin = User::factory()->create();
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin->assignRole('super_admin');
        $event = Event::factory()->create();

        expect($admin->can('moderate', $event))->toBeTrue();
    });

    it('allows moderator to moderate events', function () {
        $moderator = User::factory()->create();
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $moderator->assignRole('moderator');
        $event = Event::factory()->create();

        expect($moderator->can('moderate', $event))->toBeTrue();
    });

    it('denies regular users from moderating events', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create();

        expect($user->can('moderate', $event))->toBeFalse();
    });
});

describe('manageMembers', function () {
    it('allows super_admin to manage event members', function () {
        $admin = User::factory()->create();
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin->assignRole('super_admin');
        $event = Event::factory()->create();

        expect($admin->can('manageMembers', $event))->toBeTrue();
    });

    it('allows event member with event.manageMembers permission', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create();

        makeEventMember($user, $event, 'organizer');

        expect($user->can('manageMembers', $event))->toBeTrue();
    });

    it('denies event member without event.manageMembers permission', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create();

        makeEventMember($user, $event, 'editor');

        expect($user->can('manageMembers', $event))->toBeFalse();
    });
});

describe('userCanManage helper', function () {
    it('returns true for member with event.update permission in event scope', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create();

        makeEventMember($user, $event, 'organizer');

        expect($event->userCanManage($user))->toBeTrue();
    });

    it('returns false for member without event.update permission', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create();

        addTestMember($event, $user);

        expect($event->userCanManage($user))->toBeFalse();
    });

    it('returns false for non-member', function () {
        $user = User::factory()->create();
        $event = Event::factory()->create();

        expect($event->userCanManage($user))->toBeFalse();
    });
});

it('never treats an unrelated scoped administrator as a global event or audit administrator', function (): void {
    $actor = User::factory()->create();
    $scope = Institution::factory()->create();
    $other = Institution::factory()->create();
    $event = Event::factory()->for($other)->create([
        'status' => Pending::class,
        'visibility' => 'private',
    ]);
    EventSubmission::factory()->for($event)->for(User::factory(), 'submitter')->create();
    addTestMember($scope, $actor, MemberRole::Admin);

    Authz::withScope($scope, function () use ($actor, $event): void {
        $this->actingAs($actor);
        expect($actor->hasRole('admin'))->toBeTrue()
            ->and($actor->globalRoles()->where('name', 'admin')->exists())->toBeFalse();

        foreach (['view', 'update', 'moderate', 'approve', 'delete', 'viewRegistrations', 'exportRegistrations', 'manageMembers', 'manageAttendance', 'manageAdmissions', 'publishChange'] as $ability) {
            expect($actor->can($ability, $event))->toBeFalse();
        }

        expect(app(FilamentAuditPolicy::class)->viewAny($actor))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('audit', $event))->toBeFalse()
            ->and(app(AdminEventModeration::class)->canModerate($actor))->toBeFalse()
            ->and(app(AdminContributionRequestReviewService::class)->canReview($actor))->toBeFalse()
            ->and(ModerationQueue::canAccess())->toBeFalse()
            ->and(ContributionRequestResource::canAccess())->toBeFalse();
    }, $actor);

    $moderator = User::factory()->create();
    $moderator->assignRole('moderator');

    Authz::withScope($scope, function () use ($moderator, $event): void {
        $this->actingAs($moderator);
        expect($moderator->can('view', $event))->toBeTrue()
            ->and($moderator->can('moderate', $event))->toBeTrue()
            ->and($moderator->can('approve', $event))->toBeTrue()
            ->and(app(FilamentAuditPolicy::class)->viewAny($moderator))->toBeTrue()
            ->and(Gate::forUser($moderator)->allows('audit', $event))->toBeTrue()
            ->and(app(AdminEventModeration::class)->canModerate($moderator))->toBeTrue()
            ->and(app(AdminContributionRequestReviewService::class)->canReview($moderator))->toBeTrue()
            ->and(ModerationQueue::canAccess())->toBeTrue()
            ->and(ContributionRequestResource::canAccess())->toBeTrue();
    }, $moderator);
});
