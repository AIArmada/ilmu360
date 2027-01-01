<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\Models\EventSubmission;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Actions\Submission\EnsureSubmissionApprovalRequestAction;
use App\Features\Events\Models\Event;
use App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\Pages\EditInstitution;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Features\Registration\Api\AttendanceCommands;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ScopedMemberRolesSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(ScopedMemberRolesSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('rejects a stale edit form submission after the member is downgraded', function (): void {
    $admin = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Stale Edit Original',
        'status' => 'verified',
    ]);
    addTestMember($institution, $admin, MemberRole::Admin);
    activateUrusTenant($institution);

    OwnerContext::withOwner(null, function () use ($admin, $institution): void {
        $component = Livewire::actingAs($admin)
            ->test(EditInstitution::class, ['record' => $institution->getKey()]);

        app(MembershipCommands::class)->changeMemberRole(
            MemberSubjectType::Institution,
            (string) $institution->getKey(),
            (string) $admin->getKey(),
            MemberRole::Editor->value,
        );

        expect(Gate::forUser($admin)->allows('update', $institution))->toBeFalse();

        $authorizeAccess = new ReflectionMethod($component->instance(), 'authorizeAccess');

        expect(fn () => $authorizeAccess->invoke($component->instance()))
            ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    });

    expect($institution->fresh()->name)->toBe('Stale Edit Original');
});

it('rejects a stale approval workflow action after the reviewer is downgraded', function (): void {
    $reviewer = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    addTestMember($institution, $reviewer, MemberRole::Admin);

    $event = Event::factory()->create([
        'status' => 'pending',
        'visibility' => 'public',
        'institution_id' => (string) $institution->getKey(),
    ]);
    $submission = EventSubmission::query()->create([
        'event_id' => (string) $event->getKey(),
        'event_occurrence_id' => (string) $event->primaryOccurrence()->value('id'),
        'event_session_id' => null,
        'status' => 'pending',
        'submitted_at' => now(),
        'submission_data' => ['submitter_name' => 'Stale Approval Submitter', 'submission_kind' => 'event'],
        'submitter_type' => (new User)->getMorphClass(),
        'submitter_id' => (string) User::factory()->create()->getKey(),
    ]);
    $approvalRequest = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
    expect($approvalRequest)->not->toBeNull();

    $this->actingAs($reviewer);
    activateUrusTenant($institution);

    expect(Gate::forUser($reviewer)->allows('update', $submission))->toBeTrue()
        ->and(EventApprovalRequest::query()->whereKey($approvalRequest->getKey())->exists())->toBeTrue();

    app(MembershipCommands::class)->changeMemberRole(
        MemberSubjectType::Institution,
        (string) $institution->getKey(),
        (string) $reviewer->getKey(),
        MemberRole::Editor->value,
    );

    expect(Gate::forUser($reviewer)->allows('update', $submission))->toBeFalse()
        ->and(EventApprovalRequest::query()->whereKey($approvalRequest->getKey())->exists())->toBeFalse()
        ->and(fn () => app(AIArmada\Events\Contracts\EventApprovalWorkflow::class)->approve(
            (string) $approvalRequest->getKey(),
            $reviewer,
            'Stale approval attempt.',
        ))->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class)
        ->and($approvalRequest->fresh()->status)->toBe('pending')
        ->and((string) $submission->fresh()->status)->toBe('pending')
        ->and((string) $event->fresh()->status)->toBe('pending');
});

it('protects the last owner and supports role change and removal across directory subjects', function (string $subjectType): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $subject = match ($subjectType) {
        'institution' => Institution::factory()->create(['status' => 'verified']),
        'person' => Person::factory()->create(['status' => 'verified']),
        'reference' => Reference::factory()->create(['status' => 'verified']),
    };
    $type = MemberSubjectType::from($subjectType);
    $commands = app(MembershipCommands::class);

    addTestMember($subject, $owner, MemberRole::Owner);
    addTestMember($subject, $member, MemberRole::Admin);

    expect(fn () => $commands->removeMember($type, (string) $subject->getKey(), (string) $owner->getKey()))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $commands->changeMemberRole($type, (string) $subject->getKey(), (string) $owner->getKey(), MemberRole::Admin->value))
        ->toThrow(AuthorizationException::class);

    $commands->changeMemberRole($type, (string) $subject->getKey(), (string) $member->getKey(), MemberRole::Editor->value);
    expect(app(App\Features\Membership\Api\MemberPermissions::class)->canSubject($member, "{$subjectType}.update", $type, (string) $subject->getKey()))->toBeFalse();

    $commands->removeMember($type, (string) $subject->getKey(), (string) $member->getKey());
    expect(app(App\Features\Membership\Api\MemberPermissions::class)->canSubject($member, "{$subjectType}.view", $type, (string) $subject->getKey()))->toBeFalse();
})->with(['institution', 'person', 'reference']);

it('rejects staff check-in for cancelled and refunded registrations', function (string $status): void {
    $staff = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'metadata' => ['registration' => ['check_in_enabled' => true]],
    ]);
    addTestMember($event, $staff, MemberRole::Admin);

    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant('Ineligible Participant', 'ineligible@example.test')
        ->create(['status' => $status]);
    $participant = $registration->participants()->firstOrFail();

    expect(fn () => app(AttendanceCommands::class)->recordParticipantCheckIn(
        (string) $event->getKey(),
        (string) $participant->getKey(),
        (string) $staff->getKey(),
    ))->toThrow(InvalidArgumentException::class, 'not eligible for check-in')
        ->and(EventCheckin::query()->where('event_id', (string) $event->getKey())->exists())->toBeFalse();
})->with(['cancelled', 'refunded']);
