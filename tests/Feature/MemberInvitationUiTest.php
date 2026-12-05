<?php

use AIArmada\Membership\Actions\InviteMemberAction;
use AIArmada\Membership\Actions\RevokeInvitationAction;
use AIArmada\Membership\Drivers\EmailInvitationChannel;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Actions\DeleteInstitutionAction;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\Pages\EditInstitution;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\RelationManagers\MemberInvitationsRelationManager as InstitutionMemberInvitationsRelationManager;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MemberInvitationAccess;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\EntryPoints\Livewire\Pages\ShowInvitation;
use App\Features\Membership\Models\MemberInvitation;
use App\Features\Membership\Notifications\MemberInvitationNotification;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ScopedMemberRolesSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    setPermissionsTeamId(null);
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(ScopedMemberRolesSeeder::class);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function assignInvitationUiSuperAdmin(User $user): void
{
    $previousTeam = getPermissionsTeamId();
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $user->assignRole('super_admin');
    setPermissionsTeamId($previousTeam);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

function assignInvitationUiGlobalRole(User $user, string $roleName): void
{
    $previousTeam = getPermissionsTeamId();
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $user->syncRoles([$roleName]);
    setPermissionsTeamId($previousTeam);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

it('lets institution admins create and revoke institution member invitations from the ahli relation manager', function () {
    $administrator = User::factory()->create();
    $institution = Institution::factory()->create();

    addTestMember($institution, $administrator, MemberRole::Admin);

    expect(app(MemberInvitationAccess::class)->canInvite($administrator, MemberSubjectType::Institution, (string) $institution->getKey()))
        ->toBeTrue();

    Notification::fake();

    $invitation = app(InviteMemberAction::class)->handle(
        $institution,
        'invitee@example.com',
        MemberRole::Admin,
        $administrator,
    );

    Notification::assertSentOnDemand(MemberInvitationNotification::class);

    expect($invitation)->not->toBeNull()
        ->and($invitation?->subject_id)->toBe($institution->getKey())
        ->and($invitation?->channel)->toBe(EmailInvitationChannel::CHANNEL)
        ->and($invitation?->recipient)->toBe('invitee@example.com')
        ->and($invitation?->role)->toBe(MemberRole::Admin->spatieRoleName())
        ->and($invitation?->revoked_at)->toBeNull();

    app(RevokeInvitationAction::class)->handle($invitation, $administrator);

    expect($invitation?->fresh()?->revoked_at)->not->toBeNull();
});

it('hides institution invitation management from global admins', function () {
    $administrator = User::factory()->create();
    $institution = Institution::factory()->create();

    assignInvitationUiSuperAdmin($administrator);

    auth()->login($administrator);

    expect(InstitutionMemberInvitationsRelationManager::canViewForRecord($institution, EditInstitution::class))
        ->toBeFalse();
});

it('does not allow moderators to invite event members', function () {
    $moderator = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'draft',
        'visibility' => 'private',
    ]);

    $gate = app(MemberInvitationAccess::class);

    assignInvitationUiSuperAdmin($moderator);
    assignInvitationUiGlobalRole($moderator, 'moderator');

    expect($gate->canInvite($moderator, MemberSubjectType::Event, (string) $event->getKey()))->toBeFalse();
});

it('redirects guests to login for member invitation pages', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();

    $rawToken = 'member-invite-token';
    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => 'institution',
        'subject_id' => $institution->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => 'invitee@example.com',
        'role' => 'viewer',
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue($rawToken)->save();

    $this->get(route('member-invitations.show', ['token' => $rawToken]))
        ->assertRedirect(route('login'));
});

it('lets invitees accept member invitations from the invitation page', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => 'invitee@example.com',
    ]);

    $rawToken = 'member-invite-token-accept';
    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => 'institution',
        'subject_id' => $institution->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => $invitee->email,
        'role' => 'admin',
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue($rawToken)->save();

    Livewire::actingAs($invitee)
        ->test(ShowInvitation::class, [
            'token' => $rawToken,
        ])
        ->call('accept')
        ->assertRedirect(route('institutions.show', $institution));

    expect($institution->members()->whereKey($invitee->getKey())->exists())->toBeTrue()
        ->and($invitation->fresh()?->accepted_at)->not->toBeNull()
        ->and($invitation->fresh()?->accepted_by)->toBe($invitee->getKey());
});

it('blocks acceptance when the signed-in user cannot verify the invited recipient', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => null,
    ]);

    $rawToken = 'member-invite-token-no-email';
    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => 'institution',
        'subject_id' => $institution->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => 'invitee@example.com',
        'role' => 'viewer',
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue($rawToken)->save();

    Livewire::actingAs($invitee)
        ->test(ShowInvitation::class, [
            'token' => $rawToken,
        ])
        ->assertSee('This invitation was sent to invitee@example.com, but your account cannot verify that identity.')
        ->call('accept');

    expect($invitation->fresh()?->accepted_at)->toBeNull();
});

it('shows invalid messaging for protected invitations that should no longer be accepted', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => 'invitee@example.com',
    ]);

    $rawToken = 'member-invite-token-protected-owner';
    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => 'institution',
        'subject_id' => $institution->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => $invitee->email,
        'role' => 'owner',
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue($rawToken)->save();

    Livewire::actingAs($invitee)
        ->test(ShowInvitation::class, [
            'token' => $rawToken,
        ])
        ->assertSee('This invitation is no longer valid.')
        ->call('accept');

    expect($invitation->fresh()?->accepted_at)->toBeNull();
});

it('shows invalid messaging when the invited subject no longer exists', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => 'invitee@example.com',
    ]);

    $rawToken = 'member-invite-token-missing-subject';
    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => 'institution',
        'subject_id' => $institution->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => $invitee->email,
        'role' => 'viewer',
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue($rawToken)->save();

    app(DeleteInstitutionAction::class)->handle($institution);

    Livewire::actingAs($invitee)
        ->test(ShowInvitation::class, [
            'token' => $rawToken,
        ])
        ->assertSee('This invitation has been revoked.')
        ->assertSee(route('home'), false);
});

it('shows invalid messaging when the invitation references a subject that never existed', function () {
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => 'ghost-invitee@example.com',
    ]);

    $rawToken = 'member-invite-token-ghost-subject';
    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => 'institution',
        'subject_id' => (string) Str::uuid(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => $invitee->email,
        'role' => 'viewer',
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue($rawToken)->save();

    Livewire::actingAs($invitee)
        ->test(ShowInvitation::class, [
            'token' => $rawToken,
        ])
        ->assertSee('This invitation is no longer valid.')
        ->assertSee(route('home'), false);
});

it('locks the invitation redirect destination against client tampering', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $inviter = User::factory()->create();
    $invitee = User::factory()->create();
    $token = 'member-invite-locked-redirect';
    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => 'institution',
        'subject_id' => $institution->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => $invitee->email,
        'role' => 'viewer',
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue($token)->save();

    expect(fn () => Livewire::actingAs($invitee)
        ->test(ShowInvitation::class, ['token' => $token])
        ->set('subjectPresentation.redirect_url', 'https://example.test'))
        ->toThrow(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class)
        ->and($invitation->fresh()->accepted_at)->toBeNull();
});

it('rejects a matching but unverified email on the invitation page', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $inviter = User::factory()->create();
    $invitee = User::factory()->unverified()->create();
    $token = 'member-invite-unverified-email';
    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => 'institution',
        'subject_id' => $institution->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => $invitee->email,
        'role' => MemberRole::Viewer->spatieRoleName(),
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue($token)->save();

    Livewire::actingAs($invitee)
        ->test(ShowInvitation::class, ['token' => $token])
        ->assertSee('your account cannot verify that identity')
        ->call('accept');

    expect($invitation->fresh()->accepted_at)->toBeNull()
        ->and($institution->members()->whereKey($invitee->getKey())->exists())->toBeFalse();
});
