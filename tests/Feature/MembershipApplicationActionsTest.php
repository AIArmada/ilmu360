<?php

use AIArmada\Membership\Actions\ApproveMembershipApplicationAction;
use AIArmada\Membership\Actions\CancelMembershipApplicationAction;
use AIArmada\Membership\Actions\RejectMembershipApplicationAction;
use AIArmada\Membership\Drivers\EmailInvitationChannel;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipApplications;
use App\Features\Membership\Api\MembershipDirectory;
use App\Features\Membership\Api\MembershipInvitations;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\Api\SubmitMembershipApplicationInput;
use App\Features\Membership\Models\MemberInvitation;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Membership\Services\MemberRoleCatalog;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('rejects invalid application identifiers without poisoning the database transaction', function (string $identifier): void {
    $claimant = User::factory()->create();
    $applications = app(MembershipApplications::class);

    expect($applications->find($identifier))->toBeNull()
        ->and($applications->cancelForApplicant((string) $claimant->getKey(), $identifier))->toBeNull()
        ->and(User::query()->whereKey($claimant->getKey())->exists())->toBeTrue();
})->with(['', 'not-a-uuid']);

it('submits a pending institution membership claim', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $claimant = User::factory()->create();

    $claim = submitMembershipApplicationClaim(
        $institution,
        $claimant,
        'I help manage this institution.',
    );

    expect($claim)->toBeInstanceOf(MembershipApplication::class)
        ->and($claim->subject_type)->toBe(MemberSubjectType::Institution)
        ->and($claim->subject_id)->toBe($institution->getKey())
        ->and($claim->applicant_id)->toBe($claimant->getKey())
        ->and($claim->status)->toBe(ApplicationStatus::Pending);
});

it('rejects a claim when the applicant is already a member', function () {
    $person = Person::factory()->create();
    $claimant = User::factory()->create();

    addTestMember($person, $claimant, MemberRole::Viewer);

    expect(fn () => submitMembershipApplicationClaim(
        $person,
        $claimant,
        'I manage this speaker profile.',
    ))
        ->toThrow(RuntimeException::class, 'membership_application_already_member')
        ->and(MembershipApplication::query()
            ->where('subject_id', $person->getKey())
            ->where('applicant_id', $claimant->getKey())->exists())->toBeFalse();
});

it('rejects a second pending claim for the same subject and applicant', function () {
    $person = Person::factory()->create();
    $claimant = User::factory()->create();

    withGlobalOwnerContext(function () use ($person, $claimant): void {
        MembershipApplication::factory()
            ->for($person, 'subject')
            ->create([
                'applicant_id' => $claimant->getKey(),
                'status' => ApplicationStatus::Pending,
            ]);
    });

    expect(fn () => submitMembershipApplicationClaim(
        $person,
        $claimant,
        'I manage this speaker profile.',
    ))
        ->toThrow(RuntimeException::class, 'membership_application_duplicate_pending')
        ->and(MembershipApplication::query()
            ->where('subject_id', $person->getKey())
            ->where('applicant_id', $claimant->getKey())->count())->toBe(1);
});

it('rejects a claim while a matching invitation is still pending', function () {
    $institution = Institution::factory()->create();
    $claimant = User::factory()->create(['email' => 'invitee@example.com']);
    $inviter = User::factory()->create();

    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => MemberSubjectType::Institution,
        'subject_id' => $institution->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => $claimant->email,
        'role' => MemberRole::Editor->spatieRoleName(),
        'invited_by' => $inviter->getKey(),
    ]);
    $invitation->issue('pending-invitation-token', now()->addDay())->save();

    expect(fn () => submitMembershipApplicationClaim(
        $institution,
        $claimant,
        'I help manage this institution.',
    ))
        ->toThrow(RuntimeException::class, 'membership_application_pending_invitation')
        ->and(MembershipApplication::query()
            ->where('subject_id', $institution->getKey())
            ->where('applicant_id', $claimant->getKey())->exists())->toBeFalse();
});

it('approves a claim and grants editor membership', function () {
    $institution = Institution::factory()->create();
    $claimant = User::factory()->create();
    $reviewer = User::factory()->create();

    $claim = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create([
            'applicant_id' => $claimant->getKey(),
            'status' => ApplicationStatus::Pending,
        ]);

    app(ApproveMembershipApplicationAction::class)->handle($claim, $reviewer, MemberRole::Editor, 'Approved as editor.');

    expect($claim->fresh()->status)->toBe(ApplicationStatus::Approved)
        ->and($claim->fresh()->reviewer_id)->toBe($reviewer->getKey())
        ->and($claim->fresh()->granted_role)->toBe('editor')
        ->and($institution->fresh()->members()->whereKey($claimant->getKey())->exists())->toBeTrue()
        ->and(app(MemberRoleCatalog::class)->roleNamesFor($claimant->fresh(), MemberSubjectType::Institution))->toBe(['editor']);
});

it('rejects a role that is not offered for application approval', function () {
    $institution = Institution::factory()->create();
    $claimant = User::factory()->create();
    $reviewer = User::factory()->create();
    $application = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create([
            'applicant_id' => $claimant->getKey(),
            'status' => ApplicationStatus::Pending,
        ]);

    expect(fn () => app(MembershipApplications::class)->approve(
        (string) $application->getKey(),
        (string) $reviewer->getKey(),
        'viewer',
    ))->toThrow(InvalidArgumentException::class, 'Unsupported membership application approval role.')
        ->and($application->fresh()->status)->toBe(ApplicationStatus::Pending)
        ->and($institution->fresh()->members()->whereKey($claimant->getKey())->exists())->toBeFalse();
});

it('rejects owner when reviewing an institution membership claim', function () {
    $institution = Institution::factory()->create();
    $claimant = User::factory()->create();
    $reviewer = User::factory()->create();

    $claim = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create([
            'applicant_id' => $claimant->getKey(),
            'status' => ApplicationStatus::Pending,
        ]);

    expect(fn () => app(MembershipApplications::class)->approve(
        (string) $claim->getKey(),
        (string) $reviewer->getKey(),
        'owner',
    ))->toThrow(InvalidArgumentException::class, 'Unsupported membership application approval role.')
        ->and($claim->fresh()->status)->toBe(ApplicationStatus::Pending)
        ->and($institution->fresh()->members()->whereKey($claimant->getKey())->exists())->toBeFalse();
});

it('rejects a claim and records reviewer metadata', function () {
    $institution = Institution::factory()->create();
    $claim = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create([
            'status' => ApplicationStatus::Pending,
        ]);
    $reviewer = User::factory()->create();

    app(RejectMembershipApplicationAction::class)->handle($claim, $reviewer, 'Not enough proof.');

    expect($claim->fresh()->status)->toBe(ApplicationStatus::Rejected)
        ->and($claim->fresh()->reviewer_id)->toBe($reviewer->getKey())
        ->and($claim->fresh()->reviewer_note)->toBe('Not enough proof.');
});

it('allows claimants to cancel their own pending claims', function () {
    $institution = Institution::factory()->create();
    $claimant = User::factory()->create();

    $claim = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create([
            'applicant_id' => $claimant->getKey(),
            'status' => ApplicationStatus::Pending,
        ]);

    app(CancelMembershipApplicationAction::class)->handle($claim);

    expect($claim->fresh()->status)->toBe(ApplicationStatus::Cancelled)
        ->and($claim->fresh()->cancelled_at)->not->toBeNull();
});

function submitMembershipApplicationClaim(
    Institution|Person $subject,
    User $claimant,
    string $justification,
): MembershipApplication {
    $detail = app(MembershipApplications::class)->submit(new SubmitMembershipApplicationInput(
        subjectType: MemberSubjectType::from($subject->getMorphClass()),
        subjectId: (string) $subject->getKey(),
        accountId: (string) $claimant->getKey(),
        justification: $justification,
    ));

    return MembershipApplication::query()->findOrFail($detail->application->id);
}

it('enforces reviewer authorization at the membership application write boundary', function (): void {
    $institution = Institution::factory()->create();
    $claimant = User::factory()->create();
    $reviewer = User::factory()->create();
    $application = submitMembershipApplicationClaim($institution, $claimant, 'I manage this institution.');
    $applications = app(MembershipApplications::class);
    $id = (string) $application->getKey();
    $reviewerId = (string) $reviewer->getKey();

    expect(fn () => $applications->approve($id, $reviewerId, MemberRole::Editor->value))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $applications->reject($id, $reviewerId))
        ->toThrow(AuthorizationException::class)
        ->and($application->refresh()->status)->toBe(ApplicationStatus::Pending);

    $reviewer->assignRole('moderator');

    expect(fn () => $applications->reject($id, $reviewerId, str_repeat('a', 2001)))
        ->toThrow(ValidationException::class)
        ->and($application->refresh()->status)->toBe(ApplicationStatus::Pending);
});

it('rejects malformed account and invitation identifiers before database lookups', function (): void {
    $applications = app(MembershipApplications::class);
    $invitations = app(MembershipInvitations::class);
    $actor = User::factory()->create();

    expect($applications->forApplicantPage('invalid', 1, 20))->toBe(['items' => [], 'has_more' => false])
        ->and($applications->cancelForApplicant('invalid', (string) str()->uuid()))->toBeNull()
        ->and($invitations->find('invalid', $actor))->toBeNull()
        ->and($invitations->pendingForSubject(MemberSubjectType::Institution, 'invalid', $actor))->toBeEmpty()
        ->and($invitations->recentForSubject(MemberSubjectType::Institution, 'invalid', $actor))->toBeEmpty()
        ->and($invitations->pendingExistsForRecipient(MemberSubjectType::Institution, 'invalid', 'email', 'person@example.test', $actor))->toBeFalse();
});

it('checks membership by account and subject without loading the full member directory', function (): void {
    $institution = Institution::factory()->create();
    $member = User::factory()->create();
    $other = User::factory()->create();
    addTestMember($institution, $member, 'editor');
    $directory = app(MembershipDirectory::class);

    expect($directory->hasMembership((string) $member->getKey(), MemberSubjectType::Institution, (string) $institution->getKey()))->toBeTrue()
        ->and($directory->hasMembership((string) $other->getKey(), MemberSubjectType::Institution, (string) $institution->getKey()))->toBeFalse()
        ->and($directory->hasMembership('invalid', MemberSubjectType::Institution, (string) $institution->getKey()))->toBeFalse();
});

it('does not discard an application after it has been reviewed', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $claimant = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('super_admin');
    $claim = submitMembershipApplicationClaim($institution, $claimant, 'I help manage this institution.');
    $applications = app(MembershipApplications::class);
    $applications->reject((string) $claim->getKey(), (string) $reviewer->getKey());

    expect(fn () => $applications->discard((string) $claim->getKey()))->toThrow(ValidationException::class)
        ->and($claim->refresh()->status)->toBe(ApplicationStatus::Rejected);
});

it('requires a global reviewer role even when the reviewer has an unrelated scoped administrator role', function (): void {
    $institution = Institution::factory()->create();
    $otherInstitution = Institution::factory()->create();
    $claimant = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('viewer');
    addTestMember($otherInstitution, $reviewer, MemberRole::Admin);
    $application = submitMembershipApplicationClaim($institution, $claimant, 'I manage this institution.');
    $applications = app(MembershipApplications::class);
    $id = (string) $application->getKey();
    $reviewerId = (string) $reviewer->getKey();

    AIArmada\Authz\Facades\Authz::withScope($otherInstitution, function () use ($reviewer, $applications, $id, $reviewerId): void {
        expect($reviewer->hasRole('admin'))->toBeTrue()
            ->and($reviewer->hasApplicationAdminAccess())->toBeTrue()
            ->and(fn () => $applications->approve($id, $reviewerId, MemberRole::Editor->value))->toThrow(AuthorizationException::class)
            ->and(fn () => $applications->reject($id, $reviewerId))->toThrow(AuthorizationException::class);
    });

    expect($application->refresh()->status)->toBe(ApplicationStatus::Pending);
});

it('validates both invitation write identifiers before database access', function (): void {
    $invitations = app(MembershipInvitations::class);
    $id = (string) str()->uuid();

    expect(fn () => $invitations->invite(MemberSubjectType::Institution, 'invalid', 'email', 'member@example.test', 'editor', $id))->toThrow(ValidationException::class)
        ->and(fn () => $invitations->invite(MemberSubjectType::Institution, $id, 'email', 'member@example.test', 'editor', 'invalid'))->toThrow(ValidationException::class)
        ->and(fn () => $invitations->revoke('invalid', $id))->toThrow(ValidationException::class)
        ->and(fn () => $invitations->revoke($id, 'invalid'))->toThrow(ValidationException::class);
});

it('preserves host application model save hooks during package submission and review', function (): void {
    $institution = Institution::factory()->create();
    $claimant = User::factory()->create();
    $reviewer = User::factory()->create();
    $statuses = [];

    MembershipApplication::saved(static function (MembershipApplication $application) use (&$statuses): void {
        $statuses[] = $application->status;
    });

    $claim = submitMembershipApplicationClaim($institution, $claimant, 'I manage this institution.');
    app(RejectMembershipApplicationAction::class)->handle($claim, $reviewer);

    expect($statuses)->toBe([ApplicationStatus::Pending, ApplicationStatus::Rejected]);
});

it('rejects cancellation by a former applicant after attribution changes', function (): void {
    $institution = Institution::factory()->create();
    $claimant = User::factory()->create();
    $replacement = User::factory()->create();
    $application = submitMembershipApplicationClaim($institution, $claimant, 'I manage this institution.');
    $applications = app(MembershipApplications::class);
    $id = (string) $application->getKey();

    withGlobalOwnerContext(fn () => $application->forceFill(['applicant_id' => $replacement->getKey()])->save());

    expect($applications->cancelForApplicant((string) $claimant->getKey(), $id))->toBeNull()
        ->and($application->fresh()->status)->toBe(ApplicationStatus::Pending)
        ->and($applications->cancelForApplicant((string) $replacement->getKey(), $id)?->application->status)->toBe('cancelled');
});

it('can reject an application retained after the applicant account is deleted', function (): void {
    $institution = Institution::factory()->create();
    $claimant = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('moderator');
    $claim = submitMembershipApplicationClaim($institution, $claimant, 'I manage this institution.');
    $claimant->delete();

    expect($claim->fresh()->applicant_id)->toBeNull();

    $result = app(MembershipApplications::class)->reject((string) $claim->getKey(), (string) $reviewer->getKey(), 'Applicant account removed.');

    expect($result->application->status)->toBe('rejected')
        ->and($claim->fresh()->applicant_id)->toBeNull();
});
