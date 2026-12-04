<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Contributions\EntryPoints\Livewire\Pages\Index as ContributionsIndex;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipApplications;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\Membership\EntryPoints\Filament\Resources\MembershipApplications\Support\MembershipApplicationAdminPresenter;
use App\Features\Membership\EntryPoints\Livewire\Pages\MembershipApplications\Create as CreateMembershipApplicationPage;
use App\Features\Membership\EntryPoints\Livewire\Pages\MembershipApplications\Index as MembershipApplicationsIndex;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Ysfkaya\FilamentPhoneInput\Forms\PhoneInput;
use Ysfkaya\FilamentPhoneInput\PhoneInputNumberType;

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake(App\Platform\Media\MediaEvidence::PRIVATE_DISK);
    config()->set('media-library.disk_name', 'public');
});

it('redirects guests to login for membership application routes', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    $this->get(route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->getKey(),
    ]))->assertRedirect(route('login'));

    $this->get(route('membership-applications.index'))
        ->assertRedirect(route('login'));
});

it('lets authenticated users submit a claim with applied role and relationship', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified', 'type' => 'masjid']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->fillForm([
            'applied_role' => MemberRole::Editor->value,
            'relationship' => 'committee_member',
            'notes' => 'Saya membantu urusan pentadbiran institusi ini.',
            'evidence' => [
                UploadedFile::fake()->image('proof.png', 1200, 800),
                UploadedFile::fake()->image('supporting-letter.png', 1200, 800),
            ],
        ])
        ->call('submit')
        ->assertRedirect(route('membership-applications.index'));

    $claim = MembershipApplication::query()->where('applicant_id', $user->getKey())->firstOrFail();

    expect($claim->subject_type)->toBe(MemberSubjectType::Institution)
        ->and($claim->status)->toBe(ApplicationStatus::Pending)
        ->and($claim->meta['applied_role'])->toBe(MemberRole::Editor->value)
        ->and($claim->meta['relationship'])->toBe('committee_member')
        ->and($claim->meta['notes'])->toBe('Saya membantu urusan pentadbiran institusi ini.')
        ->and($claim->getMedia('evidence'))->toHaveCount(2);
});

it('uses mosque relationship options for masjid institutions', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified', 'type' => 'masjid']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->assertFormFieldExists('relationship', function (Select $field): bool {
            expect($field->getOptions())->toBe([
                'imam' => 'Imam',
                'bilal' => 'Bilal',
                'chairman' => 'Pengerusi',
                'deputy_chairman' => 'Timbalan Pengerusi',
                'secretary' => 'Setiausaha',
                'assistant_secretary' => 'Timbalan Setiausaha',
                'committee_member' => 'Ahli Jawatan Kuasa',
                'officer' => 'Pegawai',
                'kariah' => 'Kariah',
                'other' => 'Lain-lain',
            ]);

            return true;
        });
});

it('uses school relationship options for sekolah institutions', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified', 'type' => 'sekolah']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->assertFormFieldExists('relationship', function (Select $field): bool {
            expect($field->getOptions())->toBe([
                'principal' => 'Pengetua',
                'teacher' => 'Guru',
                'employee' => 'Pekerja',
                'other' => 'Lain-lain',
            ]);

            return true;
        });
});

it('uses person relationship options for person subjects', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->assertFormFieldExists('relationship', function (Select $field): bool {
            expect($field->getOptions())->toBe([
                'self' => 'Diri Sendiri',
                'family_member' => 'Ahli keluarga',
                'student' => 'Anak murid',
                'personal_assistant' => 'Pembantu Peribadi',
                'team_member' => 'Ahli Pasukan',
                'other' => 'Lain-lain',
            ]);

            return true;
        });
});

it('rejects a relationship from another institution template', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified', 'type' => 'sekolah']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->fillForm([
            'applied_role' => MemberRole::Editor->value,
            'relationship' => 'imam',
            'evidence' => [UploadedFile::fake()->image('proof.png')],
        ])
        ->call('submit')
        ->assertHasErrors(['data.relationship']);

    expect(MembershipApplication::query()->where('applicant_id', $user->getKey())->exists())->toBeFalse();
});

it('uses the account phone input and exposes the applicant notes field', function () {
    $user = User::factory()->emailOnly()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->assertFormFieldExists('phone', function (PhoneInput $field): bool {
            expect($field)->toBeInstanceOf(PhoneInput::class)
                ->and($field->getInitialCountry())->toBe('MY')
                ->and($field->getDisplayNumberFormat())->toBe(PhoneInputNumberType::INTERNATIONAL->value)
                ->and($field->getInputNumberFormat())->toBe(PhoneInputNumberType::E164->value);

            return true;
        })
        ->assertFormFieldExists('notes', function (Textarea $field): bool {
            expect($field)->toBeInstanceOf(Textarea::class);

            return true;
        });
});

it('saves a provided phone number to the applicant profile when missing', function () {
    $user = User::factory()->emailOnly()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    expect($user->phone)->toBeNull();

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->assertFormFieldExists('applied_role', function (Select $field): bool {
            expect($field->getOptions())->toHaveKey('owner', 'Pemilik');

            return true;
        })
        ->fillForm([
            'applied_role' => MemberRole::Owner->value,
            'phone' => '0123456789',
            'evidence' => [UploadedFile::fake()->image('proof.png')],
        ])
        ->call('submit')
        ->assertRedirect(route('membership-applications.index'));

    expect($user->fresh()->phone)->toBe('0123456789');

    $claim = MembershipApplication::query()->where('applicant_id', $user->getKey())->firstOrFail();

    expect($claim->meta['applied_role'])->toBe(MemberRole::Owner->value)
        ->and($claim->meta['relationship'])->toBe('self');
});

it('rejects a phone number already used by another account', function (): void {
    $user = User::factory()->emailOnly()->create();
    $existingUser = User::factory()->create(['phone' => '+60123456789']);
    $person = Person::factory()->create(['status' => 'verified']);

    expect($existingUser->phone)->toBe('+60123456789');

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->fillForm([
            'applied_role' => MemberRole::Admin->value,
            'phone' => '+60123456789',
            'evidence' => [UploadedFile::fake()->image('proof.png')],
        ])
        ->call('submit')
        ->assertHasErrors(['data.phone']);

    expect($user->fresh()->phone)->toBeNull()
        ->and(MembershipApplication::query()
            ->where('applicant_id', $user->getKey())
            ->exists())->toBeFalse();
});

it('requires applied role and relationship on the public claim form', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->call('submit')
        ->assertHasErrors([
            'data.applied_role',
        ]);
});

it('requires evidence for membership claims', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified', 'type' => 'sekolah']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->fillForm([
            'applied_role' => MemberRole::Editor->value,
            'relationship' => 'employee',
            'evidence' => [],
        ])
        ->call('submit')
        ->assertHasErrors(['data.evidence']);
});

it('shows claim conflicts on a visible field and does not save profile data on failure', function () {
    $user = User::factory()->emailOnly()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    addTestMember($person, $user, MemberRole::Viewer);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->fillForm([
            'applied_role' => MemberRole::Admin->value,
            'phone' => '0123456789',
            'evidence' => [UploadedFile::fake()->image('proof.png')],
        ])
        ->call('submit')
        ->assertHasErrors(['data.applied_role'])
        ->assertHasNoErrors(['data.justification']);

    expect($user->fresh()->phone)->toBeNull()
        ->and(MembershipApplication::query()
            ->where('subject_id', $person->getKey())
            ->where('applicant_id', $user->getKey())
            ->exists())->toBeFalse();
});

it('rejects forged membership role and relationship values', function (string $role) {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->set('data.applied_role', $role)
        ->set('data.relationship', 'self')
        ->call('submit')
        ->assertHasErrors(['data.applied_role']);
})->with([
    'unknown role' => 'not-a-role',
    'view-only role' => MemberRole::Viewer->value,
    'owner role' => MemberRole::Owner->value,
]);

it('offers only editor and admin as requestable roles', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->assertFormFieldExists('applied_role', function (Select $field): bool {
            expect($field->getOptions())->toBe([
                'admin' => 'Pentadbir',
                'editor' => 'Penyunting',
            ]);

            return true;
        });
});

it('requires relationship detail when Other is selected', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified', 'type' => 'masjid']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->fillForm([
            'applied_role' => MemberRole::Editor->value,
            'relationship' => 'other',
            'evidence' => [UploadedFile::fake()->image('proof.png')],
        ])
        ->call('submit')
        ->assertHasErrors(['data.relationship_detail']);

    expect(MembershipApplication::query()->where('applicant_id', $user->getKey())->exists())->toBeFalse();
});

it('stores the relationship detail with Other claims', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified', 'type' => 'masjid']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->fillForm([
            'applied_role' => MemberRole::Editor->value,
            'relationship' => 'other',
            'relationship_detail' => 'Menantu kepada imam',
            'evidence' => [UploadedFile::fake()->image('proof.png')],
        ])
        ->call('submit')
        ->assertRedirect(route('membership-applications.index'));

    $claim = MembershipApplication::query()->where('applicant_id', $user->getKey())->firstOrFail();

    expect($claim->meta['relationship'])->toBe('other')
        ->and($claim->meta['relationship_detail'])->toBe('Menantu kepada imam')
        ->and($claim->justification)->toContain('Menantu kepada imam');
});

it('shows the relationship detail next to Other for moderators', function () {
    $institution = Institution::factory()->create(['status' => 'verified', 'type' => 'sekolah']);
    $claim = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create([
            'meta' => ['relationship' => 'other', 'relationship_detail' => 'Bekas pelajar'],
        ]);

    expect(MembershipApplicationAdminPresenter::relationshipLabel($claim))->toBe('Lain-lain (Bekas pelajar)');
});

it('stores an optional family detail and shows it in the relationship label', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->fillForm([
            'applied_role' => MemberRole::Editor->value,
            'relationship' => 'family_member',
            'relationship_detail' => 'Isteri',
            'evidence' => [UploadedFile::fake()->image('proof.png')],
        ])
        ->call('submit')
        ->assertRedirect(route('membership-applications.index'));

    $claim = MembershipApplication::query()->where('applicant_id', $user->getKey())->firstOrFail();

    expect($claim->meta['relationship_detail'])->toBe('Isteri')
        ->and(MembershipApplicationAdminPresenter::relationshipLabel($claim))->toBe('Ahli keluarga (Isteri)');
});

it('ignores relationship detail for options that do not accept it', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->fillForm([
            'applied_role' => MemberRole::Editor->value,
            'relationship' => 'team_member',
            'relationship_detail' => 'Forged detail',
            'evidence' => [UploadedFile::fake()->image('proof.png')],
        ])
        ->call('submit')
        ->assertRedirect(route('membership-applications.index'));

    $claim = MembershipApplication::query()->where('applicant_id', $user->getKey())->firstOrFail();

    expect($claim->meta['relationship_detail'])->toBeNull()
        ->and(MembershipApplicationAdminPresenter::relationshipLabel($claim))->toBe('Ahli Pasukan');
});

it('renders the public membership claim page in Malay without a side-by-side layout', function () {
    $user = User::factory()->emailOnly()->create();
    $person = Person::factory()->create([
        'name' => 'Ustaz Kazim Elias',
        'status' => 'verified',
    ]);

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]))
        ->assertOk()
        ->assertSee('Pengurusan')
        ->assertSee('Tuntut Pengurusan')
        ->assertSee('Gunakan borang ini apabila anda benar-benar terlibat dengan rekod ini dan memerlukan akses untuk membantu menguruskannya. Tuntutan ini akan disemak oleh moderator sebelum pengurusan diberikan.')
        ->assertSee('Rekod Dipilih')
        ->assertSee('Menuntut akses untuk penceramah ini')
        ->assertSee('Sila sahkan bahawa ini ialah penceramah yang anda mahu tuntut sebelum menghantar.')
        ->assertSee('Hantar Tuntutan')
        ->assertDontSee('Tuntutan Saya')
        ->assertSee('Nota semakan')
        ->assertSee('Tuntutan tidak memberi akses serta-merta')
        ->assertSee('Penyemak menentukan peranan akhir')
        ->assertDontSee('Mengapa anda patut ditambah?')
        ->assertSee('Fail Bukti')
        ->assertSee('Peranan yang anda mohon')
        ->assertSee('Hubungan anda dengan Penceramah')
        ->assertSee('Kami memerlukan nombor telefon untuk mengesahkan tuntutan anda. Nombor ini disimpan pada profil anda, bukan pada permohonan.')
        ->assertSee('Catatan')
        ->assertDontSee('Use this form when you belong to this record and need access to help maintain it. Claims are reviewed by moderators before membership is granted.')
        ->assertDontSee('Review notes')
        ->assertDontSee('lg:grid-cols-[1.1fr_0.9fr]', false);
});

it('does not show the claims history button on an institution membership claim page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->getKey(),
    ]))
        ->assertOk()
        ->assertSee('Hantar Tuntutan')
        ->assertDontSee('Tuntutan Saya');
});

it('shows a speaker profile image on the membership claim page when available', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'name' => 'Zaharuddin Abdul Rahman',
        'status' => 'verified',
    ]);
    $person->addMedia(fakeGeneratedImageUpload('zaharuddin.jpg', 1200, 1200))
        ->toMediaCollection('profile');

    $this->actingAs($user);

    $this->get(route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]))
        ->assertOk()
        ->assertSee('src="'.$person->fresh()->public_main_url.'"', false)
        ->assertSee('alt="Gambar profil '.$person->formatted_name.'"', false);
});

it('lets claimants cancel pending claims from the history page', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $claim = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create([
            'applicant_id' => $user->getKey(),
            'status' => ApplicationStatus::Pending,
        ]);

    Livewire::actingAs($user)
        ->test(MembershipApplicationsIndex::class)
        ->call('cancel', $claim->getKey())
        ->assertHasNoErrors();

    expect($claim->fresh()->status)->toBe(ApplicationStatus::Cancelled);
});

it('starts a membership claim from the contributions page search form', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'name' => 'Ustaz Ahmad',
        'status' => 'verified',
    ]);

    Livewire::actingAs($user)
        ->test(ContributionsIndex::class)
        ->call('selectTab', 'membership')
        ->set('claimSubjectType', 'person')
        ->set('claimSearch', 'Ahmad')
        ->call('selectClaimRecord', $person->slug, $person->formatted_name)
        ->assertSet('selectedClaimIdentifier', $person->slug)
        ->assertSet('selectedClaimLabel', $person->formatted_name)
        ->call('startMembershipClaim')
        ->assertRedirect(route('membership-applications.create', [
            'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ]));
});

it('shows membership claim call to action on unclaimed public institution and person pages', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $institutionClaimUrl = route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->getKey(),
    ]);
    $personClaimUrl = route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee($institutionClaimUrl, false)
        ->assertSeeInOrder(['Bantu Semak Institusi Ini', 'Tuntut Pengurusan']);

    $this->get(route('persons.show', $person))
        ->assertSuccessful()
        ->assertSee($personClaimUrl, false)
        ->assertSeeInOrder(['Bantu Semak Penceramah Ini', 'Tuntut Pengurusan']);
});

it('hides membership claim call to action when an institution already has an admin member', function () {
    $member = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    OwnerContext::withOwner(null, fn (): mixed => $institution->members()->syncWithoutDetaching([
        $member->getKey() => ['role' => MemberRole::Admin->value],
    ]));

    $institutionClaimUrl = route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->getKey(),
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertDontSee($institutionClaimUrl, false)
        ->assertDontSee('Tuntut Pengurusan');
});

it('keeps the person membership claim call to action visible while claims are unresolved', function () {
    foreach ([ApplicationStatus::Pending, ApplicationStatus::Rejected, ApplicationStatus::Cancelled] as $status) {
        $person = Person::factory()->create([
            'status' => 'verified',
        ]);

        OwnerContext::withOwner(null, function () use ($person, $status): void {
            MembershipApplication::factory()
                ->for($person, 'subject')
                ->create(['status' => $status]);
        });

        $personClaimUrl = route('membership-applications.create', [
            'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ]);

        $this->get(route('persons.show', $person))
            ->assertSuccessful()
            ->assertSee($personClaimUrl, false)
            ->assertSee('Tuntut Pengurusan');
    }
});

it('hides the person membership claim call to action when a speaker already has an admin member', function () {
    $member = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    OwnerContext::withOwner(null, fn (): mixed => $person->members()->syncWithoutDetaching([
        $member->getKey() => ['role' => MemberRole::Admin->value],
    ]));

    $personClaimUrl = route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]);

    $this->get(route('persons.show', $person))
        ->assertSuccessful()
        ->assertDontSee($personClaimUrl, false)
        ->assertDontSee('Tuntut Pengurusan');
});

it('hides membership claim call to action when an institution or speaker already has an owner member', function () {
    $member = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    OwnerContext::withOwner(null, function () use ($institution, $person, $member): void {
        $institution->members()->syncWithoutDetaching([
            $member->getKey() => ['role' => MemberRole::Owner->value],
        ]);
        $person->members()->syncWithoutDetaching([
            $member->getKey() => ['role' => MemberRole::Owner->value],
        ]);
    });

    $institutionClaimUrl = route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->getKey(),
    ]);
    $personClaimUrl = route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertDontSee($institutionClaimUrl, false)
        ->assertDontSee('Tuntut Pengurusan');

    $this->get(route('persons.show', $person))
        ->assertSuccessful()
        ->assertDontSee($personClaimUrl, false)
        ->assertDontSee('Tuntut Pengurusan');
});

it('keeps membership claim call to action visible to other visitors when a profile already has a member', function () {
    $member = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    OwnerContext::withOwner(null, function () use ($institution, $person, $member): void {
        $institution->members()->syncWithoutDetaching([
            $member->getKey() => ['role' => MemberRole::Viewer->value],
        ]);
        $person->members()->syncWithoutDetaching([
            $member->getKey() => ['role' => MemberRole::Viewer->value],
        ]);
    });

    $institutionClaimUrl = route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->getKey(),
    ]);
    $personClaimUrl = route('membership-applications.create', [
        'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]);

    $this->get(route('institutions.show', $institution))
        ->assertSuccessful()
        ->assertSee($institutionClaimUrl, false)
        ->assertSee('Tuntut Pengurusan');

    $this->get(route('persons.show', $person))
        ->assertSuccessful()
        ->assertSee($personClaimUrl, false)
        ->assertSee('Tuntut Pengurusan');
});

it('rejects an overlong phone before submitting a membership claim', function (): void {
    $user = User::factory()->emailOnly()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->fillForm([
            'applied_role' => MemberRole::Owner->value,
            'phone' => str_repeat('1', 21),
            'evidence' => [UploadedFile::fake()->image('proof.png')],
        ])
        ->call('submit')
        ->assertHasErrors(['data.phone']);

    expect($user->fresh()->phone)->toBeNull()
        ->and(MembershipApplication::query()->where('applicant_id', $user->getKey())->exists())->toBeFalse();
});

it('rolls back a claim if its initial profile phone conflicts at persistence', function (): void {
    $user = User::factory()->emailOnly()->create();
    User::factory()->create(['phone' => '+60123456789']);
    $person = Person::factory()->create(['status' => 'verified']);

    expect(fn () => app(MembershipApplications::class)->submit(
        new App\Features\Membership\Api\SubmitMembershipApplicationInput(
            subjectType: MemberSubjectType::Person,
            subjectId: (string) $person->getKey(),
            accountId: (string) $user->getKey(),
            justification: 'Owner claim',
            meta: ['applied_role' => MemberRole::Owner->value],
            profilePhone: '+60123456789',
        ),
    ))->toThrow(Illuminate\Validation\ValidationException::class)
        ->and($user->fresh()->phone)->toBeNull()
        ->and(MembershipApplication::query()->where('applicant_id', $user->getKey())->exists())->toBeFalse();
});

it('paginates claimant history and cancels a pending claim on the second page', function (): void {
    $user = User::factory()->create();
    $first = MembershipApplication::factory()->for(Institution::factory()->state(['name' => 'Second page claimant fixture']), 'subject')->create([
        'applicant_id' => $user->getKey(),
        'status' => ApplicationStatus::Pending,
        'created_at' => now()->subDays(2),
    ]);

    foreach (range(1, 20) as $index) {
        MembershipApplication::factory()->for(Institution::factory(), 'subject')->create([
            'applicant_id' => $user->getKey(),
            'status' => ApplicationStatus::Pending,
            'created_at' => now()->subMinutes($index),
        ]);
    }
    $otherClaim = MembershipApplication::factory()->for(Institution::factory(), 'subject')->create();

    $applications = app(MembershipApplications::class);
    $page = $applications->forApplicantPage((string) $user->getKey(), 1, 20);

    expect($page['items'])->toHaveCount(20)
        ->and($page['has_more'])->toBeTrue()
        ->and($applications->forApplicantPage((string) $user->getKey(), 2, 20)['items'][0]->application->id)->toBe($first->getKey());

    Livewire::actingAs($user)->test(MembershipApplicationsIndex::class)
        ->assertDontSee('Second page claimant fixture')
        ->call('setPage', 2, 'claims_page')
        ->assertSee('Second page claimant fixture')
        ->call('cancel', (string) $first->getKey())
        ->assertHasNoErrors();

    expect($first->fresh()->status)->toBe(ApplicationStatus::Cancelled)
        ->and($otherClaim->fresh()->status)->toBe($otherClaim->status);
});

it('locks membership claim subject and relationship context against client tampering', function (string $property, mixed $value): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified', 'type' => 'masjid']);

    expect(fn () => Livewire::actingAs($user)
        ->test(CreateMembershipApplicationPage::class, [
            'subjectType' => MemberSubjectType::Institution->publicRouteSegment(),
            'subjectId' => $institution->getKey(),
        ])
        ->set($property, $value))
        ->toThrow(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class)
        ->and(MembershipApplication::query()->where('applicant_id', $user->getKey())->exists())->toBeFalse();
})->with([
    ['subjectType', 'person'],
    ['subjectId', 'invalid'],
    ['institutionTypeValue', 'sekolah'],
    ['context.redirect_url', 'https://example.test'],
]);
