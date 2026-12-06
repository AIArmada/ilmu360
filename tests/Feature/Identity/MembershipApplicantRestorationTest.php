<?php

use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Actions\MembershipAccountStateAction;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('restores the membership application applicant and reviewer attribution', function (): void {
    $user = User::factory()->create();
    $application = MembershipApplication::factory()->create([
        'applicant_id' => $user->id,
        'reviewer_id' => $user->id,
    ]);

    $user->delete();

    expect($application->fresh()->applicant_id)->toBeNull()
        ->and($application->fresh()->reviewer_id)->toBeNull();

    User::restoreDeletedUser($user->id);

    expect($application->fresh()->applicant_id)->toBe($user->id)
        ->and($application->fresh()->reviewer_id)->toBe($user->id);
});

it('does not overwrite applicant attribution reassigned during deletion', function (): void {
    $user = User::factory()->create();
    $replacement = User::factory()->create();
    $application = MembershipApplication::factory()->create([
        'applicant_id' => $user->id,
        'reviewer_id' => $user->id,
    ]);

    $user->delete();

    $application->forceFill([
        'applicant_id' => $replacement->id,
        'reviewer_id' => $replacement->id,
    ])->saveQuietly();

    User::restoreDeletedUser($user->id);

    expect($application->fresh()->applicant_id)->toBe($replacement->id)
        ->and($application->fresh()->reviewer_id)->toBe($replacement->id);
});

it('restores application attribution in bounded batches and ignores malformed identifiers', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $applications = MembershipApplication::factory()->approved()->count(501)->createQuietly([
        'subject_id' => $institution->getKey(),
        'applicant_id' => null,
        'reviewer_id' => null,
    ]);
    $ids = $applications->modelKeys();

    app(MembershipAccountStateAction::class)->restore((string) $user->getKey(), [
        'membership_application_ids' => [...$ids, $ids[0], 'invalid-id'],
        'membership_application_reviewer_ids' => [...$ids, []],
    ]);

    expect(MembershipApplication::query()->where('applicant_id', $user->getKey())->where('reviewer_id', $user->getKey())->count())->toBe(501);
});

it('rolls back restored membership pivots when application attribution conflicts', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $user, 'viewer');
    $state = app(MembershipAccountStateAction::class);
    $first = MembershipApplication::factory()->for($institution, 'subject')->create([
        'applicant_id' => $user->getKey(),
        'status' => 'pending',
    ]);
    $snapshot = $state->snapshot((string) $user->getKey());
    $state->detach((string) $user->getKey());

    MembershipApplication::factory()->for($institution, 'subject')->create([
        'applicant_id' => $user->getKey(),
        'status' => 'pending',
    ]);

    expect(fn () => $state->restore((string) $user->getKey(), $snapshot))->toThrow(UniqueConstraintViolationException::class)
        ->and($institution->members()->whereKey($user->getKey())->exists())->toBeFalse()
        ->and($first->fresh()->applicant_id)->toBeNull();
});

it('rejects restoration of non-owner memberships whose subjects were deleted', function (string $subjectClass, string $table, string $subjectKey): void {
    $user = User::factory()->create();
    $subject = $subjectClass::factory()->create();
    addTestMember($subject, $user, 'viewer');
    $state = app(MembershipAccountStateAction::class);
    $snapshot = $state->snapshot((string) $user->getKey());
    $state->detach((string) $user->getKey());
    $subject->delete();

    expect(fn () => $state->restore((string) $user->getKey(), $snapshot))
        ->toThrow(RuntimeException::class, 'Membership restoration subject no longer exists.')
        ->and(DB::table($table)->where($subjectKey, $subject->getKey())->where('user_id', $user->getKey())->exists())->toBeFalse();
})->with([
    'institution' => [Institution::class, 'institution_members', 'institution_id'],
    'person' => [Person::class, 'person_members', 'person_id'],
    'reference' => [Reference::class, 'reference_members', 'reference_id'],
    'event' => [Event::class, 'event_members', 'event_id'],
]);

it('rejects conflicting membership restoration without undoing a current role', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $user, 'viewer');
    $state = app(MembershipAccountStateAction::class);
    $snapshot = $state->snapshot((string) $user->getKey());
    $state->detach((string) $user->getKey());
    addTestMember($institution, $user, 'editor');

    expect(fn () => $state->restore((string) $user->getKey(), $snapshot))
        ->toThrow(RuntimeException::class, 'Membership role changed after the account was deleted.')
        ->and(DB::table('institution_members')->where('institution_id', $institution->getKey())->where('user_id', $user->getKey())->value('role'))->toBe('editor');
});

it('rejects standalone membership restoration when the account no longer exists', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $user, 'viewer');
    $application = MembershipApplication::factory()->for($institution, 'subject')->create([
        'applicant_id' => $user->getKey(),
        'status' => 'pending',
    ]);
    $state = app(MembershipAccountStateAction::class);
    $accountId = (string) $user->getKey();
    $snapshot = $state->snapshot($accountId);
    $user->delete();

    expect(fn () => $state->restore($accountId, $snapshot))->toThrow(RuntimeException::class, 'Membership restoration account no longer exists.')
        ->and(DB::table('institution_members')->where('institution_id', $institution->getKey())->where('user_id', $accountId)->exists())->toBeFalse()
        ->and($application->fresh()->applicant_id)->toBeNull();
});
