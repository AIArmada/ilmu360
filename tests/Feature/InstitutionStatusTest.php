<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Institutions\Actions\VerifyPendingInstitutionsAction;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\Pages\EditInstitution;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Forms\Components\Select;
use Illuminate\Support\Str;
use Livewire\Livewire;

it('exposes only supported institution lifecycle statuses in the admin form', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');
    $institution = Institution::factory()->create(['status' => 'pending']);

    OwnerContext::withOwner(null, function () use ($administrator, $institution): void {
        Livewire::actingAs($administrator)
            ->test(EditInstitution::class, ['record' => $institution->getKey()])
            ->assertFormFieldExists('status', function (Select $field): bool {
                expect($field->getOptions())->toBe([
                    'pending' => __('Pending'),
                    'verified' => 'Disahkan',
                    'rejected' => 'Ditolak',
                    'inactive' => 'Inactive',
                ]);

                return true;
            });
    });
});

it('verifies only selected pending institutions across bounded ID batches', function (): void {
    $pending = Institution::factory()->create(['status' => 'pending']);
    $rejected = Institution::factory()->create(['status' => 'rejected']);
    $unselected = Institution::factory()->create(['status' => 'pending']);
    $ids = array_map(static fn (): string => (string) Str::uuid(), range(1, 501));

    app(VerifyPendingInstitutionsAction::class)->handle([...$ids, (string) $pending->getKey(), (string) $pending->getKey(), (string) $rejected->getKey(), 'invalid-uuid']);

    expect($pending->refresh()->status)->toBe(InstitutionStatus::Verified)
        ->and($pending->verified_at)->not->toBeNull()
        ->and($rejected->refresh()->status)->toBe(InstitutionStatus::Rejected)
        ->and($unselected->refresh()->status)->toBe(InstitutionStatus::Pending);
});
