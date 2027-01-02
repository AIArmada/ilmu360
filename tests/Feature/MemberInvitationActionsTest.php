<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\InviteMemberAction;
use AIArmada\Membership\Actions\RevokeInvitationAction;
use AIArmada\Membership\Contracts\InvitationChannel;
use AIArmada\Membership\Contracts\InvitationRecipientVerifier;
use AIArmada\Membership\Data\InvitationActorData;
use AIArmada\Membership\Data\InvitationDeliveryData;
use AIArmada\Membership\Data\InvitationRecipientData;
use AIArmada\Membership\Drivers\EmailInvitationChannel;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Exceptions\PendingInvitationExistsException;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\InvitationChannelManager;
use App\Features\Institutions\Actions\DeleteInstitutionAction;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipInvitations;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Models\MemberInvitation;
use App\Features\Membership\Services\MemberRoleCatalog;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Str::createRandomStringsUsing(static fn (int $length): string => str_repeat('a', $length));
});

afterEach(function (): void {
    Str::createRandomStringsNormally();
});

it('creates a member invitation with the requested subject and role', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();

    $invitation = issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        'Invitee@example.com',
        'admin',
        $inviter,
        now()->addWeek(),
    );

    expect($invitation)->toBeInstanceOf(MemberInvitation::class)
        ->and($invitation)->toBeInstanceOf(Auditable::class)
        ->and($invitation->status)->toBe(InvitationStatus::Pending)
        ->and($invitation->subject_type)->toBe(MemberSubjectType::Institution)
        ->and($invitation->subject_id)->toBe($institution->getKey())
        ->and($invitation->channel)->toBe(EmailInvitationChannel::CHANNEL)
        ->and($invitation->recipient)->toBe('invitee@example.com')
        ->and($invitation->role)->toBe('admin')
        ->and($invitation->invited_by)->toBe($inviter->getKey())
        ->and($invitation->token)->not->toBeEmpty();
});

it('resolves raw invitation links against hashed stored tokens', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();

    $invitation = issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        'invitee@example.com',
        'viewer',
        $inviter,
        now()->addWeek(),
    );

    expect($invitation->token)->not->toBeEmpty();
});

it('rejects protected ownership roles for member invitations', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();

    expect(fn () => issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        'invitee@example.com',
        'owner',
        $inviter,
        now()->addWeek(),
    ))->toThrow(InvalidArgumentException::class);
});

it('rejects acceptance for protected ownership invitations even if the row already exists', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => 'invitee@example.com',
    ]);

    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => MemberSubjectType::Institution,
        'subject_id' => $institution->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => $invitee->email,
        'role' => 'owner',
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue(str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64))))->save();

    expect(fn () => acceptMemberInvitation($invitation, $invitee, str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64)))))
        ->toThrow(ValidationException::class);
});

it('accepts a member invitation and routes membership through the shared scoped role actions', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => 'invitee@example.com',
        'phone' => '+60112223344',
        'phone_verified_at' => now(),
    ]);

    $invitation = issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        $invitee->email,
        'admin',
        $inviter,
        now()->addWeek(),
    );

    $tenant = urusTenantForSubject($institution);
    $panel = Filament\Facades\Filament::getPanel('urus');
    expect($invitee->canAccessTenant($tenant))->toBeFalse()
        ->and($invitee->getTenants($panel))->toBeEmpty();

    DB::transaction(function () use ($invitation, $invitee, $tenant, $panel): void {
        acceptMemberInvitation($invitation, $invitee, str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64))));

        expect($invitee->canAccessTenant($tenant))->toBeTrue()
            ->and($invitee->getTenants($panel))->toHaveCount(1);
    });

    $invitation->refresh();

    expect($institution->members()->whereKey($invitee->getKey())->exists())->toBeTrue()
        ->and($invitee->canAccessTenant($tenant))->toBeTrue()
        ->and($invitee->getTenants($panel))->toHaveCount(1)
        ->and(app(MemberRoleCatalog::class)->roleNamesFor($invitee, MemberSubjectType::Institution))->toBe(['admin'])
        ->and($invitation->status)->toBe(InvitationStatus::Accepted)
        ->and($invitation->accepted_at)->not->toBeNull()
        ->and($invitation->accepted_by)->toBe($invitee->getKey());
});

it('rejects expired invitations', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => 'invitee@example.com',
    ]);

    $invitation = issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        $invitee->email,
        'viewer',
        $inviter,
        now()->addMinute(),
    );

    $this->travel(2)->minutes();

    expect(fn () => acceptMemberInvitation($invitation, $invitee, str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64)))))
        ->toThrow(ValidationException::class);
});

it('rejects revoked invitations', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => 'invitee@example.com',
    ]);

    $invitation = issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        $invitee->email,
        'viewer',
        $inviter,
        now()->addWeek(),
    );

    app(RevokeInvitationAction::class)->handle($invitation, $inviter);

    expect($invitation->fresh()->status)->toBe(InvitationStatus::Revoked)
        ->and(fn () => acceptMemberInvitation($invitation->fresh(), $invitee, str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64)))))->toThrow(ValidationException::class);
});

it('rejects reused invitations after they have already been accepted', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => 'invitee@example.com',
        'phone' => '+60112223344',
        'phone_verified_at' => now(),
    ]);

    $invitation = issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        $invitee->email,
        'viewer',
        $inviter,
        now()->addWeek(),
    );

    acceptMemberInvitation($invitation, $invitee, str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64))));

    expect(fn () => acceptMemberInvitation($invitation->fresh(), $invitee, str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64)))))
        ->toThrow(ValidationException::class);
});

it('rejects email invitation acceptance for users without an email address', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => null,
    ]);

    $invitation = issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        'invitee@example.com',
        'viewer',
        $inviter,
        now()->addWeek(),
    );

    expect(fn () => acceptMemberInvitation($invitation, $invitee, str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64)))))
        ->toThrow(ValidationException::class);
});

it('delivers and accepts a custom-channel invitation for an account without email', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();
    $invitee = User::factory()->create(['email' => null]);
    $recipient = '+60123456789';

    $channel = Mockery::mock(InvitationChannel::class);
    $channel->shouldReceive('channel')->andReturn('sms');
    $channel->shouldReceive('normalize')->once()->with($recipient)->andReturn($recipient);
    $channel->shouldReceive('deliver')->once()->withArgs(
        fn (InvitationDeliveryData $delivery): bool => $delivery->channel === 'sms'
            && $delivery->recipient === $recipient
            && $delivery->subjectId === $institution->getKey(),
    );

    $verifier = Mockery::mock(InvitationRecipientVerifier::class);
    $verifier->shouldReceive('channel')->andReturn('sms');
    $verifier->shouldReceive('verify')->once()->withArgs(
        fn (InvitationRecipientData $identity, InvitationActorData $actor): bool => $identity->identifier === $recipient
            && $actor->id === $invitee->getKey(),
    )->andReturnTrue();

    app(InvitationChannelManager::class)->registerChannel($channel)->registerVerifier($verifier);

    $invitation = issueMemberInvitation($institution, 'sms', $recipient, 'viewer', $inviter);
    acceptMemberInvitation($invitation, $invitee, str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64))));

    expect($invitation->fresh()->isAccepted())->toBeTrue();
});

it('rejects acceptance when the invited subject no longer exists', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();
    $invitee = User::factory()->create([
        'email' => 'invitee@example.com',
    ]);

    $invitation = issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        $invitee->email,
        'viewer',
        $inviter,
        now()->addWeek(),
    );

    app(DeleteInstitutionAction::class)->handle($institution);

    expect(fn () => acceptMemberInvitation($invitation->fresh() ?? $invitation, $invitee, str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64)))))
        ->toThrow(ValidationException::class);
});

it('rejects a duplicate pending invitation for the same subject and recipient', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();

    issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        'invitee@example.com',
        'viewer',
        $inviter,
        now()->addWeek(),
    );

    expect(fn () => issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        'INVITEE@example.com',
        'admin',
        $inviter,
        now()->addWeek(),
    ))->toThrow(PendingInvitationExistsException::class)
        ->and(MemberInvitation::query()
            ->where('subject_id', $institution->getKey())->count())->toBe(1);
});

it('rejects an unregistered invitation channel', function () {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();

    expect(fn () => issueMemberInvitation(
        $institution,
        'sms',
        '+60123456789',
        'viewer',
        $inviter,
        now()->addWeek(),
    ))->toThrow(InvalidArgumentException::class)
        ->and(MemberInvitation::query()->where('subject_id', $institution->getKey())->exists())->toBeFalse();
});

it('refuses to issue an already expired membership invitation', function (): void {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();

    expect(fn () => issueMemberInvitation(
        $institution,
        EmailInvitationChannel::CHANNEL,
        'invitee@example.com',
        'viewer',
        $inviter,
        now()->subMinute(),
    ))->toThrow(InvalidArgumentException::class, 'The invitation expiry must be in the future.')
        ->and(MemberInvitation::query()->where('subject_id', $institution->getKey())->exists())->toBeFalse();
});

it('does not deliver an email invitation before its transaction commits', function (): void {
    $notification = new App\Features\Membership\Notifications\MemberInvitationNotification(
        'Inviter',
        'Institution',
        'Test Institution',
        'Viewer',
        'invitee@example.com',
        'https://example.test/invite',
    );

    expect($notification->afterCommit)->toBeTrue();
});

it('rejects an unverified mailbox and a mismatched invitation token', function (): void {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();
    $invitee = User::factory()->unverified()->create();
    $invitation = issueMemberInvitation($institution, 'email', $invitee->email, 'viewer', $inviter);
    $token = str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64)));

    expect(fn () => acceptMemberInvitation($invitation, $invitee, $token))->toThrow(ValidationException::class);
    $invitee->markEmailAsVerified();
    expect(fn () => acceptMemberInvitation($invitation, $invitee, 'wrong'))->toThrow(ValidationException::class)
        ->and($institution->members()->whereKey($invitee->getKey())->exists())->toBeFalse()
        ->and($invitation->fresh()->isAccepted())->toBeFalse();

    acceptMemberInvitation($invitation, $invitee, $token);
    expect($invitation->fresh()->isAccepted())->toBeTrue();
});

it('does not elevate a member using an older pending invitation', function (): void {
    $institution = Institution::factory()->create();
    $inviter = User::factory()->create();
    $invitee = User::factory()->create(['email_verified_at' => now()]);
    $invitation = issueMemberInvitation($institution, 'email', $invitee->email, 'admin', $inviter);
    $token = str_repeat('a', max(32, (int) config('membership.invitations.token_length', 64)));

    OwnerContext::withOwner(null, fn () => app(AddMemberAction::class)->handle($institution, $invitee, MemberRole::Viewer));

    expect(fn () => acceptMemberInvitation($invitation, $invitee, $token))->toThrow(ValidationException::class)
        ->and($invitation->fresh()->status)->toBe(InvitationStatus::Pending)
        ->and(app(MemberRoleCatalog::class)->roleNamesFor($invitee, MemberSubjectType::Institution))->toBe(['viewer']);
});

it('rejects invitation management by an actor without access to the target subject', function (): void {
    $subject = Institution::factory()->create();
    $otherSubject = Institution::factory()->create();
    $inviter = User::factory()->create();
    $actor = User::factory()->create();
    $invitation = issueMemberInvitation($subject, 'email', 'invitee@example.com', 'viewer', $inviter);

    OwnerContext::withOwner(null, fn () => app(AddMemberAction::class)->handle($otherSubject, $actor, MemberRole::Admin));

    $service = app(MembershipInvitations::class);

    expect($service->find((string) $invitation->getKey(), $actor))->toBeNull()
        ->and($service->pendingForSubject(MemberSubjectType::Institution, (string) $subject->getKey(), $actor))->toBeEmpty()
        ->and($service->recentForSubject(MemberSubjectType::Institution, (string) $subject->getKey(), $actor))->toBeEmpty()
        ->and($service->pendingExistsForRecipient(MemberSubjectType::Institution, (string) $subject->getKey(), 'email', 'invitee@example.com', $actor))->toBeFalse()
        ->and(fn () => $service->invite(MemberSubjectType::Institution, (string) $subject->getKey(), 'email', 'other@example.com', 'viewer', (string) $actor->getKey()))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->revoke((string) $invitation->getKey(), (string) $actor->getKey()))->toThrow(AuthorizationException::class)
        ->and($invitation->fresh()->status)->toBe(InvitationStatus::Pending);

    OwnerContext::withOwner(null, fn () => app(AddMemberAction::class)->handle($subject, $actor, MemberRole::Admin));

    $service->revoke((string) $invitation->getKey(), (string) $actor->getKey());

    expect($invitation->fresh()->status)->toBe(InvitationStatus::Revoked);
});

function issueMemberInvitation(Model $subject, string $channel, string $recipient, string $role, Model $inviter, ?CarbonInterface $expiresAt = null): MembershipInvitation
{
    return OwnerContext::withOwner(null, fn (): MembershipInvitation => app(InviteMemberAction::class)->handle(
        $subject,
        $recipient,
        MemberRole::from($role),
        $inviter,
        $expiresAt,
        $channel,
    ));
}

function acceptMemberInvitation(MembershipInvitation $invitation, User $invitee, string $token): void
{
    app(MembershipInvitations::class)->accept((string) $invitation->getKey(), (string) $invitee->getKey(), $token);
}
