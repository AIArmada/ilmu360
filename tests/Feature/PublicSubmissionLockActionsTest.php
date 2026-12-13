<?php

use AIArmada\Authz\Facades\Authz;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use App\Features\Institutions\Api\InstitutionSubmissionAccess;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\Pages\EditInstitution;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\RelationManagers\MembersRelationManager as InstitutionMembersRelationManager;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Api\PersonSubmissionAccess;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\Pages\EditPerson;
use App\Features\Persons\Models\Person;
use App\Models\User;
use App\Shared\Submission\PublicSubmissionUiEvents;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ScopedMemberRolesSeeder;
use Filament\Forms\Components\RichEditor;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(ScopedMemberRolesSeeder::class);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function assignGlobalRole(User $user, string $role): void
{
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $user->assignRole($role);
}

function normalizeInstitutionContactsForAdminForm(Institution $institution): void
{
    $institution->contactMethods()
        ->where('type', ContactMethodType::Phone->value)
        ->update(['value' => '+60112223344']);
}

function setMembershipRole(Institution|Person $subject, User $member, string $role): void
{
    $subject->members()->updateExistingPivot($member->id, ['role' => $role]);
}

it('uses a rich editor for institution description on the admin edit form', function () {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'super_admin');

    $institution = Institution::factory()->create([
        'description' => '<p>Existing description</p>',
    ]);

    OwnerContext::withOwner(null, fn () => Livewire::actingAs($admin)
        ->test(EditInstitution::class, ['record' => $institution->id])
        ->assertFormFieldExists('description', fn (RichEditor $editor): bool => true));
});

it('disables turning off institution public submission when credible precondition fails', function () {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'super_admin');

    $institution = Institution::factory()->create([
        'allow_public_event_submission' => true,
    ]);
    normalizeInstitutionContactsForAdminForm($institution);

    $member = User::factory()->create([
        'phone' => null,
        'phone_verified_at' => null,
    ]);

    $institution->members()->syncWithoutDetaching([$member->id]);

    $scope = $institution;
    Authz::withScope($scope, function () use ($member): void {
        $member->syncRoles(['owner']);
    }, $member);
    setMembershipRole($institution, $member, 'owner');

    $this->actingAs($admin);

    OwnerContext::withOwner(null, fn () => Livewire::test(EditInstitution::class, ['record' => $institution->id])
        ->assertFormFieldDisabled('allow_public_event_submission'));

    expect($institution->fresh()->allow_public_event_submission)->toBeTrue();
});

it('refreshes institution public submission toggle eligibility without remounting the edit page', function () {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'super_admin');

    $institution = Institution::factory()->create([
        'allow_public_event_submission' => true,
    ]);
    normalizeInstitutionContactsForAdminForm($institution);

    $this->actingAs($admin);

    $page = Livewire::test(EditInstitution::class, ['record' => $institution->id])
        ->assertFormFieldDisabled('allow_public_event_submission');

    $member = User::factory()->create([
        'phone' => '+60115550000',
        'phone_verified_at' => Carbon::now(),
    ]);

    $institution->members()->syncWithoutDetaching([$member->id]);

    $scope = $institution;
    Authz::withScope($scope, function () use ($member): void {
        $member->syncRoles(['owner']);
    }, $member);
    setMembershipRole($institution, $member, 'owner');

    OwnerContext::withOwner(null, function () use ($admin, $institution): void {
        Livewire::actingAs($admin)
            ->test(EditInstitution::class, ['record' => $institution->id])
            ->assertFormFieldEnabled('allow_public_event_submission');
    });
});

it('dispatches an institution toggle refresh event after adding an eligible member', function () {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'super_admin');

    $institution = Institution::factory()->create([
        'allow_public_event_submission' => true,
    ]);
    normalizeInstitutionContactsForAdminForm($institution);

    $member = User::factory()->create([
        'phone' => '+60119998888',
        'phone_verified_at' => Carbon::now(),
    ]);

    Livewire::actingAs($admin)
        ->test(InstitutionMembersRelationManager::class, [
            'ownerRecord' => $institution,
            'pageClass' => EditInstitution::class,
        ])
        ->callTableAction('addMember', data: [
            'email' => $member->email,
            'role' => 'admin',
        ])
        ->assertHasNoTableActionErrors()
        ->assertDispatchedTo(EditInstitution::class, PublicSubmissionUiEvents::REFRESH_TOGGLE);
});

it('keeps institution submission public until the toggle is explicitly turned off', function () {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'admin');

    $institution = Institution::factory()->create([
        'allow_public_event_submission' => true,
    ]);
    normalizeInstitutionContactsForAdminForm($institution);

    $member = User::factory()->create([
        'phone' => '+60112223344',
        'phone_verified_at' => Carbon::now(),
    ]);

    $institution->members()->syncWithoutDetaching([$member->id]);

    $scope = $institution;
    Authz::withScope($scope, function () use ($member): void {
        $member->syncRoles(['admin']);
    }, $member);
    setMembershipRole($institution, $member, 'admin');

    $this->actingAs($admin);

    Livewire::test(EditInstitution::class, ['record' => $institution->id])
        ->assertFormFieldEnabled('allow_public_event_submission')
        ->assertFormSet([
            'allow_public_event_submission' => true,
        ]);

    expect($institution->fresh()->allow_public_event_submission)->toBeTrue();
});

it('locks institution submission through the toggle and stores lock metadata', function () {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'admin');

    $institution = Institution::factory()->create([
        'allow_public_event_submission' => true,
    ]);
    normalizeInstitutionContactsForAdminForm($institution);

    $member = User::factory()->create([
        'phone' => '+60112223344',
        'phone_verified_at' => Carbon::now(),
    ]);

    $institution->members()->syncWithoutDetaching([$member->id]);

    $scope = $institution;
    Authz::withScope($scope, function () use ($member): void {
        $member->syncRoles(['owner']);
    }, $member);
    setMembershipRole($institution, $member, 'owner');

    $this->actingAs($admin);

    Livewire::test(EditInstitution::class, ['record' => $institution->id])
        ->fillForm([
            'allow_public_event_submission' => false,
        ])
        ->call('save')
        ->assertHasNoErrors();

    $institution->refresh();

    expect($institution->allow_public_event_submission)->toBeFalse()
        ->and($institution->public_submission_locked_by)->toBe($admin->id)
        ->and($institution->public_submission_locked_at)->not->toBeNull();
});

it('saves institution contact phone values on the edit page without nulling the database value', function () {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'admin');

    $institution = Institution::factory()->create();
    $institution->contactMethods()->create([
        'type' => ContactMethodType::Phone->value,
        'purpose' => ContactPurpose::General->value,
        'value' => '+60112223344',
        'is_public' => true,
    ]);

    $this->actingAs($admin);

    Livewire::test(EditInstitution::class, ['record' => $institution->id])
        ->call('save')
        ->assertHasNoErrors();

    expect($institution->fresh()->contactMethods()->where('type', ContactMethodType::Phone->value)->value('value'))
        ->not->toBeNull()
        ->not->toBeEmpty();
});

it('only enables the public submission toggle for global administrators', function () {
    $institution = Institution::factory()->create([
        'allow_public_event_submission' => true,
    ]);

    $member = User::factory()->create([
        'phone' => '+60117778899',
        'phone_verified_at' => Carbon::now(),
    ]);

    $institution->members()->syncWithoutDetaching([$member->id]);

    $scope = $institution;
    Authz::withScope($scope, function () use ($member): void {
        $member->syncRoles(['owner']);
    }, $member);
    setMembershipRole($institution, $member, 'owner');

    $superAdmin = User::factory()->create();
    assignGlobalRole($superAdmin, 'super_admin');

    $admin = User::factory()->create();
    assignGlobalRole($admin, 'admin');

    $moderator = User::factory()->create();
    assignGlobalRole($moderator, 'moderator');

    $this->actingAs($superAdmin);
    Livewire::test(EditInstitution::class, ['record' => $institution->id])
        ->assertFormFieldEnabled('allow_public_event_submission');

    $this->actingAs($admin);
    Livewire::test(EditInstitution::class, ['record' => $institution->id])
        ->assertFormFieldEnabled('allow_public_event_submission');

    $this->actingAs($moderator);
    Livewire::test(EditInstitution::class, ['record' => $institution->id])
        ->assertRedirect(route('contributions.suggest-update', [
            'subjectType' => 'institusi',
            'subjectId' => $institution->slug,
        ]));
});

it('auto-reopens institution submission when lock credibility drifts', function () {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'super_admin');

    $institution = Institution::factory()->create([
        'allow_public_event_submission' => true,
    ]);
    normalizeInstitutionContactsForAdminForm($institution);

    $member = User::factory()->create([
        'phone' => '+60119990000',
        'phone_verified_at' => Carbon::now(),
    ]);

    $institution->members()->syncWithoutDetaching([$member->id]);

    $scope = $institution;
    Authz::withScope($scope, function () use ($member): void {
        $member->syncRoles(['owner']);
    }, $member);
    setMembershipRole($institution, $member, 'owner');

    $this->actingAs($admin);

    Livewire::test(EditInstitution::class, ['record' => $institution->id])
        ->fillForm([
            'allow_public_event_submission' => false,
        ])
        ->call('save')
        ->assertHasNoErrors();

    $institution->refresh();
    expect($institution->allow_public_event_submission)->toBeFalse();

    $member->forceFill([
        'phone_verified_at' => null,
    ])->save();

    $institution->refresh();
    expect($institution->allow_public_event_submission)->toBeTrue();
});

it('supports locking and unlocking person records through the toggle', function () {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'super_admin');

    $person = Person::factory()->create([
        'allow_public_event_submission' => true,
    ]);
    syncPrimaryAddressForTest($person, [
        'country_id' => (string) ensureTestMalaysiaCountry()->getKey(),
    ]);

    $member = User::factory()->create([
        'phone' => '+60112220000',
        'phone_verified_at' => Carbon::now(),
    ]);

    $person->members()->syncWithoutDetaching([$member->id]);

    $scope = $person;
    Authz::withScope($scope, function () use ($member): void {
        $member->syncRoles(['admin']);
    }, $member);
    setMembershipRole($person, $member, 'admin');

    $this->actingAs($admin);

    Livewire::test(EditPerson::class, ['record' => $person->id])
        ->fillForm([
            'allow_public_event_submission' => false,
        ])
        ->call('save')
        ->assertHasNoErrors();

    $person->refresh();
    expect($person->allow_public_event_submission)->toBeFalse();

    Livewire::test(EditPerson::class, ['record' => $person->id])
        ->fillForm([
            'allow_public_event_submission' => true,
        ])
        ->call('save')
        ->assertHasNoErrors();

    expect($person->fresh()->allow_public_event_submission)->toBeTrue();
});

it('refreshes person public submission toggle eligibility without remounting the edit page', function () {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'super_admin');

    $person = Person::factory()->create([
        'allow_public_event_submission' => true,
    ]);
    syncPrimaryAddressForTest($person, [
        'country_id' => (string) ensureTestMalaysiaCountry()->getKey(),
    ]);

    $this->actingAs($admin);

    $page = Livewire::test(EditPerson::class, ['record' => $person->id])
        ->assertFormFieldDisabled('allow_public_event_submission');

    $member = User::factory()->create([
        'phone' => '+60116660000',
        'phone_verified_at' => Carbon::now(),
    ]);

    $person->members()->syncWithoutDetaching([$member->id]);

    $scope = $person;
    Authz::withScope($scope, function () use ($member): void {
        $member->syncRoles(['admin']);
    }, $member);
    setMembershipRole($person, $member, 'admin');

    OwnerContext::withOwner(null, function () use ($admin, $person): void {
        Livewire::actingAs($admin)
            ->test(EditPerson::class, ['record' => $person->id])
            ->assertFormFieldEnabled('allow_public_event_submission');
    });
});

it('sweeps locked submissions without reopening eligible subjects', function (string $model, string $contract): void {
    $member = User::factory()->create([
        'phone' => '+60112223344',
        'phone_verified_at' => now(),
    ]);
    $eligible = $model::factory()->create(['allow_public_event_submission' => false]);
    $eligible->members()->syncWithoutDetaching([$member->id]);
    setMembershipRole($eligible, $member, 'owner');
    $ineligible = $model::factory()->create(['allow_public_event_submission' => false]);
    $public = $model::factory()->create(['allow_public_event_submission' => true]);

    OwnerContext::withOwner(null, function () use ($contract, $eligible, $ineligible, $public): void {
        expect(app($contract)->sweep())->toBe(1)
            ->and($eligible->fresh()->allow_public_event_submission)->toBeFalse()
            ->and($ineligible->fresh()->allow_public_event_submission)->toBeTrue()
            ->and($public->fresh()->allow_public_event_submission)->toBeTrue()
            ->and(app($contract)->sweep())->toBe(0);
    });
})->with([
    'institutions' => [Institution::class, InstitutionSubmissionAccess::class],
    'persons' => [Person::class, PersonSubmissionAccess::class],
]);

it('does not report a public submission access change when persistence is vetoed', function (string $model, string $contract, string $operation): void {
    $admin = User::factory()->create();
    assignGlobalRole($admin, 'super_admin');
    $public = $operation === 'lock';
    $subject = $model::factory()->create(['allow_public_event_submission' => $public]);

    if ($public) {
        $member = User::factory()->create([
            'phone' => '+60112223344',
            'phone_verified_at' => now(),
        ]);
        $subject->members()->syncWithoutDetaching([$member->id]);
        setMembershipRole($subject, $member, 'owner');
    }

    $model::saving(static fn (): bool => false);
    $access = app($contract);
    $id = (string) $subject->getKey();

    expect(fn () => $operation === 'reopenIfIneligible'
        ? $access->reopenIfIneligible($id)
        : $access->{$operation}($id, (string) $admin->getKey()))
        ->toThrow(RuntimeException::class, 'not saved')
        ->and($subject->fresh()->allow_public_event_submission)->toBe($public);
})->with([
    'institution lock' => [Institution::class, InstitutionSubmissionAccess::class, 'lock'],
    'institution unlock' => [Institution::class, InstitutionSubmissionAccess::class, 'unlock'],
    'institution reopen' => [Institution::class, InstitutionSubmissionAccess::class, 'reopenIfIneligible'],
    'person lock' => [Person::class, PersonSubmissionAccess::class, 'lock'],
    'person unlock' => [Person::class, PersonSubmissionAccess::class, 'unlock'],
    'person reopen' => [Person::class, PersonSubmissionAccess::class, 'reopenIfIneligible'],
]);
