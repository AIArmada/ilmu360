<?php

use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use App\Features\Contributions\Actions\ApproveContributionRequestAction;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SuggestUpdate;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\PermissionRegistrar;

require_once __DIR__.'/../Support/ContributionPagesFixtures.php';

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

it('lets administrators send an institution edit with a reviewer note', function () {
    $user = User::factory()->create();
    $user->assignRole('admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ]))
        ->assertOk()
        ->assertSee('Kemas Kini')
        ->assertDontSee('Cadangan Kemas Kini')
        ->assertSee(__('Explain the change'));

    giveContributionPagesInstitutionMapsPlace($institution);

    Livewire::test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ])
        ->set('data.name', 'Nama Dicadangkan')
        ->set('data.proposer_note', 'Please verify the new name.')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('contributions.index'));

    expect($institution->fresh()->name)->not->toBe('Nama Dicadangkan')
        ->and(ContributionRequest::query()->sole()->proposer_note)->toBe('Please verify the new name.');
});

it('renders the action modal stack on event update pages for create-option fields', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Dengan Modal Tindakan',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subMinute(),
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'institution_id' => $institution->id,
        'starts_at' => now()->addDays(3)->setTime(20, 0),
    ]);
    $event->setPrimaryOrganizer($institution);

    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ]))
        ->assertOk()
        ->assertSee('wire:partial="action-modals"', false)
        ->assertSee('filamentActionModals({', false);
});

it('renders the suggest update page with translated event form copy when the locale changes', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Terjemahan',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subMinute(),
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'institution_id' => $institution->id,
        'starts_at' => now()->addDays(3)->setTime(20, 0),
    ]);
    $event->setPrimaryOrganizer($institution);

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ]))
        ->assertOk()
        ->assertSee('Cadangan Kemas Kini')
        ->assertSeeInOrder([
            __('Majlis & Topik'),
            __('Tarikh, Masa & Kehadiran'),
            __('Format, Penganjur & Lokasi'),
            __('Penceramah & Media'),
        ])
        ->assertSee('Terangkan perubahan')
        ->assertSee(__('Kehadiran'))
        ->assertSee(__('Format & Pautan'))
        ->assertSee(__('Penganjur'))
        ->assertSee(__('Lokasi'))
        ->assertSee(__('Penceramah'))
        ->assertSee('bg-white pb-0', false)
        ->assertSee('max-w-5xl flex-col gap-2 px-4 py-2', false)
        ->assertDontSee('rounded-3xl border border-slate-200 bg-white px-4 py-5 shadow-sm', false)
        ->assertDontSee('Cadangan Komuniti')
        ->assertDontSee('Community Suggestion')
        ->assertDontSee('Suggest an Update')
        ->assertDontSee('Cadangkan Kemas Kini')
        ->assertDontSee('Explain the change')
        ->assertDontSee('Hantar permintaan perubahan berstruktur supaya pemilik atau pasukan pentadbir boleh menyemaknya tanpa menjejaskan sejarah rekod semasa.')
        ->assertDontSee('Audience & Language')
        ->assertDontSee('Organizer & Location');
});

it('renders the institution suggest update page with translated direct-edit copy when the locale changes', function () {
    $user = User::factory()->create();
    $user->assignRole('admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ]))
        ->assertOk()
        ->assertSee('Kemas Kini')
        ->assertDontSee('Cadangan Kemas Kini')
        ->assertDontSee('Cadangan Komuniti')
        ->assertSee('Terangkan perubahan')
        ->assertDontSee('Laksanakan Kemas Kini')
        ->assertDontSee(__('View My Contributions'));
});

it('renders the person suggest update page with the compact shared shell', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    app()->setLocale('ms');
    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]))
        ->assertOk()
        ->assertSee('Cadangan Kemas Kini')
        ->assertSee('bg-white pb-0', false)
        ->assertSee('max-w-5xl flex-col gap-2 px-4 py-2', false)
        ->assertDontSee('Cadangan Komuniti')
        ->assertDontSee('Cadangkan Kemas Kini');
});

it('shows the institution media uploads on the suggest update page for visitors and maintainers', function () {
    $owner = User::factory()->create();
    $visitor = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $this->actingAs($visitor);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ]))
        ->assertOk()
        ->assertDontSee(__('View My Contributions'))
        ->assertSee(__('Logo'))
        ->assertSee(__('Cover Image'))
        ->assertSee(__('Gallery'));

    assignInstitutionOwner($owner, $institution);
    $this->actingAs($owner);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ]))
        ->assertOk()
        ->assertDontSee(__('View My Contributions'))
        ->assertSee(__('Logo'))
        ->assertSee(__('Cover Image'))
        ->assertSee(__('Gallery'));
});

it('uses the institution location picker on the suggest update page when google places is enabled', function () {
    config()->set('services.google.maps_api_key', 'test-maps-key');
    config()->set('services.google.places_enabled', true);

    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    assignInstitutionOwner($user, $institution);
    $this->actingAs($user);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subjectId' => $institution->slug,
    ]))
        ->assertOk()
        ->assertDontSee(__('Find the institution location'))
        ->assertDontSee(__('Find the institution on Google Maps'))
        ->assertSee(__('Update the location on Google Maps'))
        ->assertSee(__('Only search again if the institution moved or the pinned location is wrong. Leave this untouched to keep the current address.'))
        ->assertSee(__('Search for an institution or address'));
});

it('exposes person media upload fields to public contributors for moderated submission', function () {
    $visitor = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
        'bio' => null,
    ]);

    $this->actingAs($visitor);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]))
        ->assertOk()
        ->assertDontSee(__('View My Contributions'))
        ->assertSee(__('Profile avatar'))
        ->assertSee(__('Square Photo'))
        ->assertSee(__('Photo gallery'));
});

it('stages visitor person media on a pending contribution request and applies it on approval', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    // The upload endpoint attaches the visitor's file to the entity, then submit
    // stages it for moderation (mirrors SuggestUpdate::stageDirectEditMediaChanges).
    $person->addMedia(fakeGeneratedImageUpload('visitor-square.jpg'))
        ->toMediaCollection('square');
    $square = $person->getFirstMedia('square');

    $request = ContributionRequest::factory()->create([
        'status' => ContributionRequestStatus::Pending,
        'subject_type' => ContributionSubjectType::Person,
        'entity_type' => $person->getMorphClass(),
        'entity_id' => $person->getKey(),
        'proposed_data' => ['biography' => 'Updated biography'],
    ]);

    $request->addMediaFromDisk($square->getPathRelativeToRoot(), $square->disk)
        ->usingFileName($square->file_name)
        ->withCustomProperties([
            'contribution_field' => 'square',
            'is_single' => true,
        ])
        ->toMediaCollection('pending_media');
    $square->delete();

    expect($request->fresh()->getMedia('pending_media'))->toHaveCount(1)
        ->and($person->fresh()->getFirstMedia('square'))->toBeNull();

    app(ApproveContributionRequestAction::class)->handle($request->fresh(), $reviewer);

    expect($person->fresh()->getFirstMedia('square'))
        ->not->toBeNull()
        ->and($person->fresh()->getFirstMedia('square')->file_name)->not->toBe('visitor-square.jpg')
        ->and($person->fresh()->getFirstMedia('square')->name)->toBe('visitor-square')
        ->and($request->fresh()->getMedia('pending_media'))->toBeEmpty();
});

it('preserves the original person avatar when a visitor replaces it and the request is rejected', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $visitor = User::factory()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    $original = $person->addMedia(fakeGeneratedImageUpload('original-avatar.jpg'))
        ->toMediaCollection('avatar');
    $originalId = $original->getKey();

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->set('data.avatar', [TemporaryUploadedFile::fake()->image('replacement-avatar.jpg', 300, 300)])
        ->set('data.proposer_note', 'Sila tukar gambar')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $person->getKey())->latest()->first();

    expect($request)->not->toBeNull()
        ->and($request->status)->toBe(ContributionRequestStatus::Pending)
        ->and($request->getMedia('pending_media'))->toHaveCount(1)
        // Original avatar must remain on the entity: a reject must not lose it.
        ->and($person->fresh()->getFirstMedia('avatar')->getKey())->toBe($originalId);

    $request->update(['status' => ContributionRequestStatus::Rejected]);

    expect($person->fresh()->getFirstMedia('avatar')->getKey())->toBe($originalId)
        ->and($person->fresh()->getMedia('avatar'))->toHaveCount(1);
});

it('replaces the original person avatar when a visitor replacement is approved', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $visitor = User::factory()->create();
    $person = Person::factory()->create(['status' => 'verified']);

    $original = $person->addMedia(fakeGeneratedImageUpload('original-avatar.jpg'))
        ->toMediaCollection('avatar');
    $originalUuid = $original->uuid;

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->set('data.avatar', [TemporaryUploadedFile::fake()->image('replacement-avatar.jpg', 300, 300)])
        ->set('data.proposer_note', 'Sila tukar gambar')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $person->getKey())->latest()->first();

    app(ApproveContributionRequestAction::class)->handle($request->fresh(), $reviewer);

    expect($person->fresh()->getMedia('avatar'))->toHaveCount(1)
        ->and($person->fresh()->getFirstMedia('avatar')->uuid)->not->toBe($originalUuid)
        ->and(Media::where('uuid', $originalUuid)->exists())->toBeFalse()
        ->and($request->fresh()->getMedia('pending_media'))->toBeEmpty();
});

it('preserves the original reference front cover when a visitor replaces it and the request is rejected', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $visitor = User::factory()->create();
    $reference = Reference::factory()->create(['status' => 'verified']);

    $original = $reference->addMedia(fakeGeneratedImageUpload('original-front.jpg'))
        ->toMediaCollection('front_cover');
    $originalId = $original->getKey();

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Reference->publicRouteSegment(),
            'subjectId' => $reference->slug,
        ])
        ->set('data.front_cover', [TemporaryUploadedFile::fake()->image('replacement-front.jpg', 300, 400)])
        ->set('data.proposer_note', 'Sila tukar cover')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $reference->getKey())->latest()->first();

    expect($request)->not->toBeNull()
        ->and($request->status)->toBe(ContributionRequestStatus::Pending)
        ->and($request->getMedia('pending_media'))->toHaveCount(1)
        ->and($reference->fresh()->getFirstMedia('front_cover')->getKey())->toBe($originalId);

    $request->update(['status' => ContributionRequestStatus::Rejected]);

    expect($reference->fresh()->getFirstMedia('front_cover')->getKey())->toBe($originalId)
        ->and($reference->fresh()->getMedia('front_cover'))->toHaveCount(1);
});

it('replaces the original reference front cover when a visitor replacement is approved', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $visitor = User::factory()->create();
    $reference = Reference::factory()->create(['status' => 'verified']);

    $original = $reference->addMedia(fakeGeneratedImageUpload('original-front.jpg'))
        ->toMediaCollection('front_cover');
    $originalUuid = $original->uuid;

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Reference->publicRouteSegment(),
            'subjectId' => $reference->slug,
        ])
        ->set('data.front_cover', [TemporaryUploadedFile::fake()->image('replacement-front.jpg', 300, 400)])
        ->set('data.proposer_note', 'Sila tukar cover')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $reference->getKey())->latest()->first();

    app(ApproveContributionRequestAction::class)->handle($request->fresh(), $reviewer);

    expect($reference->fresh()->getMedia('front_cover'))->toHaveCount(1)
        ->and($reference->fresh()->getFirstMedia('front_cover')->uuid)->not->toBe($originalUuid)
        ->and(Media::where('uuid', $originalUuid)->exists())->toBeFalse()
        ->and($request->fresh()->getMedia('pending_media'))->toBeEmpty();
});

it('requires the creation form language and topic on event updates', function () {
    $visitor = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Kelonggaran Borang',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subMinute(),
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'institution_id' => $institution->id,
        'description' => 'Original description',
        'starts_at' => now()->addDays(3)->setTime(20, 0),
        // Pin absolute timing: a prayer-relative lottery draw can prefill a
        // date-gated option (Jumaat/Tarawih) that is invalid for this date.
        'ends_at' => now()->addDays(3)->setTime(22, 0),
        'timing_mode' => 'absolute',
    ]);
    $event->setPrimaryOrganizer($institution);

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
            'subjectId' => $event->slug,
        ])
        ->set('data.description', 'Updated event description')
        ->set('data.proposer_note', 'Saya mahu kemaskini penerangan')
        ->call('submit')
        ->assertHasFormErrors(['language_ids' => 'required', 'domain_tags' => 'required']);

    expect(ContributionRequest::query()->where('entity_id', $event->getKey())->count())->toBe(0);
});

it('accepts an untouched multi-day event schedule when a visitor updates other fields', function () {
    $visitor = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $startsAt = now()->addDays(3)->setTime(20, 0);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Rentas Hari',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subMinute(),
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'institution_id' => $institution->id,
        'description' => 'Original description',
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addDays(3)->subMinutes(10),
        'timing_mode' => 'absolute',
    ]);
    $event->setPrimaryOrganizer($institution);

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
            'subjectId' => $event->slug,
        ])
        ->set('data.description', 'Updated event description')
        ->set('data.proposer_note', 'Saya mahu kemaskini penerangan')
        ->set('data.language_ids', [languageId('ms')])
        ->set('data.domain_tags', [submitEventTerm('domain')->getKey()])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $event->getKey())->first();

    expect($request)->not->toBeNull()
        ->and($request->proposed_data)->toHaveKey('description')
        ->and($request->proposed_data)->not->toHaveKeys(['starts_at', 'ends_at']);
});

it('keeps a prayer-relative event schedule unchanged when a visitor updates other fields', function () {
    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $visitor = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $startsAt = CarbonImmutable::parse('2027-03-20 20:00:00', 'Asia/Kuala_Lumpur')->utc();
    $event = Event::factory()->for($institution)->kuliahMaghrib()->create([
        'title' => 'Kuliah Maghrib Penerangan',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subMinute(),
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'institution_id' => $institution->id,
        'description' => 'Original description',
        'starts_at' => $startsAt,
        // Explicit: factory ends_at is random and can predate the overridden
        // starts_at, which the schedule validation correctly rejects.
        'ends_at' => $startsAt->addHours(2),
    ]);
    $event->setPrimaryOrganizer($institution);

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
            'subjectId' => $event->slug,
        ])
        ->set('data.description', 'Updated event description')
        ->set('data.proposer_note', 'Saya mahu kemaskini penerangan')
        ->set('data.language_ids', [languageId('ms')])
        ->set('data.domain_tags', [submitEventTerm('domain')->getKey()])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $event->getKey())->latest()->first();

    expect($request)->not->toBeNull()
        ->and($request->proposed_data)->toHaveKey('description')
        ->and($request->proposed_data)->not->toHaveKeys(['starts_at', 'ends_at', 'timezone']);

    app(ApproveContributionRequestAction::class)->handle($request->fresh(), $reviewer);

    expect($event->fresh()->starts_at?->utc()->toDateTimeString())->toBe($startsAt->toDateTimeString())
        ->and($event->fresh()->timezone)->toBe('Asia/Kuala_Lumpur');
});

it('exposes event media upload fields to public contributors for moderated submission', function () {
    $visitor = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Muat Naik Media',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subMinute(),
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'institution_id' => $institution->id,
        'starts_at' => now()->addDays(3)->setTime(20, 0),
    ]);
    $event->setPrimaryOrganizer($institution);

    $this->actingAs($visitor);

    $this->get(route('contributions.suggest-update', [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ]))
        ->assertOk()
        ->assertSee(__('Gambar Cover Majlis'))
        ->assertSee(__('Poster Hebahan'))
        ->assertSee(__('Galeri'));
});

it('stages visitor event media on a pending contribution request and applies it on approval', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'Majlis Media Diluluskan',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subMinute(),
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'institution_id' => $institution->id,
        'starts_at' => now()->addDays(3)->setTime(20, 0),
    ]);
    $event->setPrimaryOrganizer($institution);

    $event->addMedia(fakeGeneratedImageUpload('visitor-event-cover.jpg'))
        ->toMediaCollection('cover');
    $cover = $event->getFirstMedia('cover');

    $request = ContributionRequest::factory()->create([
        'status' => ContributionRequestStatus::Pending,
        'subject_type' => ContributionSubjectType::Event,
        'entity_type' => $event->getMorphClass(),
        'entity_id' => $event->getKey(),
        'proposed_data' => ['description' => 'Updated'],
    ]);

    $request->addMediaFromDisk($cover->getPathRelativeToRoot(), $cover->disk)
        ->usingFileName($cover->file_name)
        ->withCustomProperties([
            'contribution_field' => 'cover',
            'is_single' => true,
        ])
        ->toMediaCollection('pending_media');
    $cover->delete();

    expect($request->fresh()->getMedia('pending_media'))->toHaveCount(1)
        ->and($event->fresh()->getFirstMedia('cover'))->toBeNull();

    app(ApproveContributionRequestAction::class)->handle($request->fresh(), $reviewer);

    expect($event->fresh()->getFirstMedia('cover'))
        ->not->toBeNull()
        ->and($event->fresh()->getFirstMedia('cover')->file_name)->not->toBe('visitor-event-cover.jpg')
        ->and($event->fresh()->getFirstMedia('cover')->name)->toBe('visitor-event-cover')
        ->and($request->fresh()->getMedia('pending_media'))->toBeEmpty();
});

it('hydrates the selected person institution label even when the institution is not public', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'pending',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    Affiliation::create([
        'affiliatable_type' => $person->getMorphClass(),
        'affiliatable_id' => $person->getKey(),
        'institution_id' => $institution->getKey(),
        'position' => 'Professor',
        'is_primary' => true,
    ]);

    Livewire::actingAs($user)
        ->test(SuggestUpdate::class, [
            'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
            'subjectId' => $person->slug,
        ])
        ->assertSet('data.institutions', fn (array $institutions): bool => collect($institutions)->contains(fn (array $row): bool => ($row['institution_id'] ?? null) === $institution->getKey()
            && ($row['position'] ?? null) === 'Professor'))
        ->assertSee($institution->display_name);
});

it('searches affiliated institutions without case-sensitive matching', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Masjid Al-Hikmah',
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $component = Livewire::actingAs($user)->test(SuggestUpdate::class, [
        'subjectType' => ContributionSubjectType::Person->publicRouteSegment(),
        'subjectId' => $person->slug,
    ]);

    $component->set('data.institutions', [[
        'institution_id' => null,
        'position' => null,
        'is_primary' => false,
    ]]);

    $fields = $component->instance()->getForm('form')->getFlatFields();
    $institutionField = collect($fields)->first(fn (mixed $field): bool => method_exists($field, 'getName') && $field->getName() === 'institution_id');

    expect($institutionField)->not->toBeNull()
        ->and($institutionField->getSearchResults('masjid'))->toHaveKey($institution->getKey());
});
