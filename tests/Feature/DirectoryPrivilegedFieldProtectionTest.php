<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Contributions\Api\ContributionRequestLifecycle;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\Pages\EditInstitution;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\EntryPoints\Filament\Urus\Resources\Persons\Pages\EditPerson;
use App\Features\Persons\Models\Person;
use App\Features\References\EntryPoints\Filament\Urus\Resources\References\Pages\EditReference;
use App\Features\References\Models\Reference;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

it('ignores tampered privileged fields on the Urus institution edit page for scoped admins', function (): void {
    $admin = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Original Institution',
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
    addTestMember($institution, $admin, MemberRole::Admin);
    activateUrusTenant($institution);

    OwnerContext::withOwner(null, function () use ($admin, $institution): void {
        Livewire::actingAs($admin)
            ->test(EditInstitution::class, ['record' => $institution->getKey()])
            ->fillForm([
                'name' => 'Scoped Admin Renamed Institution',
                'status' => 'rejected',
                'allow_public_event_submission' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    $fresh = Institution::query()->findOrFail($institution->getKey());

    expect($fresh->name)->toBe('Scoped Admin Renamed Institution')
        ->and($fresh->status->value)->toBe('verified')
        ->and($fresh->allow_public_event_submission)->toBeTruthy();
});

it('ignores tampered privileged fields on the Urus person edit page for scoped admins', function (): void {
    $admin = User::factory()->create();
    $person = Person::factory()->create([
        'name' => 'Original Speaker',
        'status' => 'verified',
        'speaker_status' => 'active',
        'is_featured' => true,
        'allow_public_event_submission' => true,
    ]);
    addTestMember($person, $admin, MemberRole::Admin);
    activateUrusTenant($person);

    $original = DB::table('persons')->where('id', $person->getKey())->first([
        'status',
        'speaker_status',
        'is_featured',
        'allow_public_event_submission',
    ]);

    OwnerContext::withOwner(null, function () use ($admin, $person): void {
        Livewire::actingAs($admin)
            ->test(EditPerson::class, ['record' => $person->id])
            ->fillForm([
                'name' => 'Scoped Admin Renamed Speaker',
                'status' => 'rejected',
                'speaker_status' => 'inactive',
                'is_featured' => false,
                'allow_public_event_submission' => false,
                'address' => [
                    'country_id' => (string) ensureTestMalaysiaCountry()->getKey(),
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    $fresh = Person::query()->findOrFail($person->getKey());
    $after = DB::table('persons')->where('id', $person->getKey())->first([
        'status',
        'speaker_status',
        'is_featured',
        'allow_public_event_submission',
    ]);

    expect($fresh->name)->toBe('Scoped Admin Renamed Speaker')
        ->and($after->status)->toBe($original->status)
        ->and($after->speaker_status)->toBe($original->speaker_status)
        ->and((bool) $after->is_featured)->toBe((bool) $original->is_featured)
        ->and((bool) $after->allow_public_event_submission)->toBe((bool) $original->allow_public_event_submission);
});

it('ignores tampered status on the Urus reference edit page for scoped admins', function (): void {
    $admin = User::factory()->create();
    $reference = Reference::factory()->create([
        'title' => 'Original Reference',
        'status' => 'verified',
    ]);
    addTestMember($reference, $admin, MemberRole::Admin);
    activateUrusTenant($reference);

    OwnerContext::withOwner(null, function () use ($admin, $reference): void {
        Livewire::actingAs($admin)
            ->test(EditReference::class, ['record' => $reference->getRouteKey()])
            ->fillForm([
                'title' => 'Scoped Admin Renamed Reference',
                'status' => 'rejected',
            ])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    $fresh = Reference::query()->findOrFail($reference->getKey());

    expect($fresh->title)->toBe('Scoped Admin Renamed Reference')
        ->and($fresh->status->value)->toBe('verified');
});

it('ignores privileged fields during contribution approval for directory subjects', function (string $subjectType): void {
    $reviewer = User::factory()->create();
    $reviewer->assignRole('super_admin');
    $proposer = User::factory()->create();

    $subject = match ($subjectType) {
        'institution' => Institution::factory()->create([
            'name' => 'Original Contribution Institution',
            'status' => 'verified',
            'allow_public_event_submission' => true,
        ]),
        'person' => Person::factory()->create([
            'name' => 'Original Contribution Person',
            'status' => 'verified',
            'speaker_status' => 'active',
            'is_featured' => true,
            'allow_public_event_submission' => true,
        ]),
        'reference' => Reference::factory()->create([
            'title' => 'Original Contribution Reference',
            'status' => 'verified',
        ]),
    };

    $proposed = match ($subjectType) {
        'institution' => [
            'name' => 'Updated Contribution Institution',
            'status' => 'rejected',
            'allow_public_event_submission' => false,
        ],
        'person' => [
            'name' => 'Updated Contribution Person',
            'status' => 'rejected',
            'speaker_status' => 'inactive',
            'is_featured' => false,
            'allow_public_event_submission' => false,
        ],
        'reference' => [
            'title' => 'Updated Contribution Reference',
            'status' => 'rejected',
        ],
    };

    $request = ContributionRequest::factory()->create([
        'subject_type' => ContributionSubjectType::from($subjectType),
        'entity_type' => $subject->getMorphClass(),
        'entity_id' => (string) $subject->getKey(),
        'proposer_id' => (string) $proposer->getKey(),
        'proposed_data' => $proposed,
        'original_data' => $subject->only(['name', 'title', 'status', 'speaker_status', 'is_featured', 'allow_public_event_submission']),
    ]);

    app(ContributionRequestLifecycle::class)->approve((string) $request->getKey(), (string) $reviewer->getKey());

    $fresh = $subject->fresh();

    if ($subjectType === 'institution') {
        expect($fresh->name)->toBe('Updated Contribution Institution')
            ->and($fresh->status->value)->toBe('verified')
            ->and($fresh->allow_public_event_submission)->toBeTruthy();
    } elseif ($subjectType === 'person') {
        expect($fresh->name)->toBe('Updated Contribution Person')
            ->and($fresh->status)->toBe('verified')
            ->and($fresh->speaker_status?->value)->toBe('active')
            ->and($fresh->is_featured)->toBeTruthy()
            ->and($fresh->allow_public_event_submission)->toBeTruthy();
    } else {
        expect($fresh->title)->toBe('Updated Contribution Reference')
            ->and($fresh->status->value)->toBe('verified');
    }
})->with(['institution', 'person', 'reference']);
