<?php

use AIArmada\Persons\Enums\AffiliationType;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Actions\SyncPersonAffiliationsAction;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\Pages\EditPerson;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\RelationManagers\InstitutionsRelationManager;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

it('demotes the previous primary when an admin edits a person institution affiliation', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $person = Person::factory()->create();
    $firstInstitution = Institution::factory()->create();
    $secondInstitution = Institution::factory()->create();

    $person->institutions()->attach($firstInstitution, [
        'id' => (string) Str::uuid(),
        'affiliation_type' => AffiliationType::Member->value,
        'position' => 'First',
        'is_primary' => true,
    ]);
    $person->institutions()->attach($secondInstitution, [
        'id' => (string) Str::uuid(),
        'affiliation_type' => AffiliationType::Member->value,
        'position' => 'Second',
        'is_primary' => false,
    ]);

    Livewire::actingAs($administrator)
        ->test(InstitutionsRelationManager::class, [
            'ownerRecord' => $person,
            'pageClass' => EditPerson::class,
        ])
        ->callTableAction('edit', $secondInstitution->getKey(), data: [
            'position' => 'Second updated',
            'is_primary' => true,
            'joined_at' => null,
        ])
        ->assertHasNoTableActionErrors();

    expect($person->institutions()->wherePivot('is_primary', true)->pluck('institutions.id')->all())
        ->toBe([$secondInstitution->getKey()]);
});

it('demotes the previous primary when an admin attaches a primary institution affiliation', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $person = Person::factory()->create();
    $firstInstitution = Institution::factory()->create();
    $secondInstitution = Institution::factory()->create();

    $person->institutions()->attach($firstInstitution, [
        'id' => (string) Str::uuid(),
        'affiliation_type' => AffiliationType::Member->value,
        'position' => 'First',
        'is_primary' => true,
    ]);

    Livewire::actingAs($administrator)
        ->test(InstitutionsRelationManager::class, [
            'ownerRecord' => $person,
            'pageClass' => EditPerson::class,
        ])
        ->callTableAction('attach', data: [
            'recordId' => $secondInstitution->getKey(),
            'position' => 'Second',
            'is_primary' => true,
            'joined_at' => null,
        ])
        ->assertHasNoTableActionErrors();

    expect($person->institutions()->wherePivot('is_primary', true)->pluck('institutions.id')->all())
        ->toBe([$secondInstitution->getKey()]);
});

it('preserves existing affiliations when a replacement includes an unknown institution', function (): void {
    $person = Person::factory()->create();
    $institution = Institution::factory()->create();
    $action = app(SyncPersonAffiliationsAction::class);
    $action->attach($person, (string) $institution->getKey(), ['position' => 'Original', 'is_primary' => true]);

    expect(fn () => $action->handle($person, [
        ['institution_id' => (string) $institution->getKey(), 'position' => 'Changed'],
        ['institution_id' => (string) Str::uuid()],
    ]))->toThrow(ValidationException::class)
        ->and($person->institutions()->wherePivot('is_primary', true)->pluck('institutions.id')->all())->toBe([$institution->getKey()])
        ->and($person->institutions()->firstOrFail()->pivot->position)->toBe('Original');
});

it('allows nullable affiliation fields to be cleared', function (): void {
    $person = Person::factory()->create();
    $institution = Institution::factory()->create();
    $action = app(SyncPersonAffiliationsAction::class);
    $id = $action->attach($person, (string) $institution->getKey(), [
        'position' => 'Original', 'joined_at' => '2025-01-01', 'is_primary' => true,
    ]);

    $action->update($person, $id, ['position' => null, 'joined_at' => null]);

    $affiliation = AIArmada\Persons\Features\Affiliations\Models\Affiliation::query()->findOrFail($id);
    expect($affiliation->position)->toBeNull()
        ->and($affiliation->joined_at)->toBeNull()
        ->and($affiliation->is_primary)->toBeTrue();
});
