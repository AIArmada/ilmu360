<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Events\Data\RegistrationMode as PackageRegistrationMode;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use App\Features\Contributions\Api\ContributionDirectUpdates;
use App\Features\Events\Actions\Authoring\SyncEventResourceRelationsAction;
use App\Features\Events\Actions\Scheduling\SyncEventScheduleAction;
use App\Features\Events\Api\AdvancedBuilderContext;
use App\Features\Events\Api\AdvancedBuilderMembershipOptions;
use App\Features\Events\Api\AdvancedProgramPreparation;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\HardcodedPrayerFallback;
use App\Models\User;
use App\Platform\Api\Frontend\FrontendFormContractService;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->seed(EventRoleSeeder::class);
});

it('prepares advanced parent program submissions with utc timestamps and resolved location ownership', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create(['status' => 'verified']);
    $locationInstitution = Institution::factory()->create(['status' => 'verified']);

    $person->members()->syncWithoutDetaching([$user->id]);
    $locationInstitution->members()->syncWithoutDetaching([$user->id]);

    $prepared = app(AdvancedProgramPreparation::class)->prepare((string) $user->getKey(), [
        'timezone' => 'Asia/Kuala_Lumpur',
        'primary_organizer_id' => $person->id,
        'location_institution_id' => $locationInstitution->id,
        'program_starts_at' => '2026-04-10T20:00',
        'program_ends_at' => '2026-04-10T22:00',
    ]);

    expect($prepared)->not->toHaveKey('organizer_type')
        ->and($prepared)->not->toHaveKey('organizer_id')
        ->and($prepared['primary_organizer_type'])->toBe('person')
        ->and($prepared['primary_organizer_id'])->toBe((string) $person->getKey())
        ->and($prepared['location_institution_id'])->toBe($locationInstitution->id)
        ->and(Carbon::parse($prepared['program_starts_at'])->format('Y-m-d H:i:s'))->toBe('2026-04-10 12:00:00')
        ->and(Carbon::parse($prepared['program_ends_at'])->format('Y-m-d H:i:s'))->toBe('2026-04-10 14:00:00');
});

it('resolves advanced builder context with requested institution defaults', function () {
    $user = User::factory()->create();
    $preferredInstitution = Institution::factory()->create(['name' => 'Masjid Pilihan', 'status' => 'verified']);
    $secondaryInstitution = Institution::factory()->create(['name' => 'Masjid Kedua', 'status' => 'verified']);

    $secondaryInstitution->members()->syncWithoutDetaching([$user->id]);
    $preferredInstitution->members()->syncWithoutDetaching([$user->id]);

    $context = app(AdvancedBuilderContext::class)->forAccount((string) $user->getKey(), $preferredInstitution->id);

    expect($context['institution_options'])->toHaveKey($preferredInstitution->id, 'Masjid Pilihan')
        ->and($context['default_form'])->not->toHaveKey('organizer_type')
        ->and($context['default_form'])->not->toHaveKey('organizer_id')
        ->and($context['default_form']['primary_organizer_id'])->toBe($preferredInstitution->id)
        ->and($context['default_form']['location_institution_id'])->toBe($preferredInstitution->id)
        ->and($context['default_form']['registration_required'])->toBeFalse();
});

it('publishes the advanced event contract with the primary organizer field and grouped options', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Masjid Kontrak', 'status' => 'verified']);
    $person = Person::factory()->create(['name' => 'Penceramah Kontrak', 'status' => 'verified']);

    $institution->members()->syncWithoutDetaching([$user->id]);
    $person->members()->syncWithoutDetaching([$user->id]);

    $contract = app(FrontendFormContractService::class)->advancedEvent($user);

    expect($contract['defaults'])->not->toHaveKey('organizer_type')
        ->and($contract['defaults'])->not->toHaveKey('organizer_id')
        ->and($contract['defaults']['primary_organizer_id'])->toBe($institution->id)
        ->and(collect($contract['fields'])->pluck('name'))->toContain('primary_organizer_id')
        ->and($contract['options']['primary_organizer_options']['institution'])->toHaveKey($institution->id, 'Masjid Kontrak')
        ->and($contract['options']['primary_organizer_options']['person'])->toHaveKey($person->id, 'Penceramah Kontrak')
        ->and($contract['options']['location_institution_options'])->toHaveKey($institution->id, 'Masjid Kontrak');
});

it('resolves advanced builder membership options from active member organizers only', function () {
    $user = User::factory()->create();
    $activeInstitution = Institution::factory()->create(['name' => 'Masjid Aktif', 'status' => 'verified']);
    $inactiveInstitution = Institution::factory()->create(['name' => 'Masjid Pasif', 'status' => 'inactive']);
    $activePerson = Person::factory()->create(['name' => 'Person Aktif', 'status' => 'verified']);
    $inactivePerson = Person::factory()->create(['name' => 'Person Pasif', 'status' => 'inactive']);

    $activeInstitution->members()->syncWithoutDetaching([$user->id]);
    $inactiveInstitution->members()->syncWithoutDetaching([$user->id]);
    $activePerson->members()->syncWithoutDetaching([$user->id]);
    $inactivePerson->members()->syncWithoutDetaching([$user->id]);

    $options = app(AdvancedBuilderMembershipOptions::class)->forAccount((string) $user->getKey());

    expect($options['institution_options'])->toBe([$activeInstitution->id => 'Masjid Aktif'])
        ->and($options['person_options'])->toBe([$activePerson->id => 'Person Aktif']);
});

it('syncs event resource relations and persists the requested registration mode', function () {
    $event = Event::factory()->create();

    $person = Person::factory()->create(['status' => 'verified']);
    $result = app(SyncEventResourceRelationsAction::class)->handle($event, [
        'registration_required' => false,
        'domain_tags' => [],
        'discipline_tags' => [],
        'source_tags' => [],
        'issue_tags' => [],
        'languages' => [],
        'persons' => [$person->id],
        'other_key_people' => [],
    ]);

    $event->refresh();
    $event->load(['accessPolicy', 'persons']);

    expect($result)->toMatchArray([
        'registration_mode' => PackageRegistrationMode::None->value,
        'registration_mode_locked' => false,
    ])
        ->and($event->accessPolicy?->registration_required)->toBeFalse()
        ->and($event->resolvedRegistrationMode())->toBe(PackageRegistrationMode::None)
        ->and($event->persons->pluck('id')->all())->toBe([$person->id]);
});

it('persists the direction of prayer-relative offsets', function (): void {
    $event = Event::factory()->create(['status' => 'draft', 'published_at' => null]);

    app(SyncEventScheduleAction::class)->execute(
        event: $event,
        scheduleKind: ScheduleKind::Single,
        startsAt: Carbon::parse('2026-05-01 18:45:00'),
        endsAt: Carbon::parse('2026-05-01 20:00:00'),
        timezone: 'Asia/Kuala_Lumpur',
        timingMode: TimingMode::PrayerRelative,
        prayerReference: 'maghrib',
        prayerOffset: -15,
    );

    $expression = EventTimeExpression::query()
        ->where('event_id', $event->id)
        ->where('anchor_type', 'prayer')
        ->first();

    expect($expression?->relation)->toBe('before')
        ->and($expression?->offset_minutes)->toBe(15)
        ->and($event->fresh()?->prayer_offset)->toBe('before_15');
});

it('records hardcoded fetch provenance on prayer expressions', function (): void {
    $event = Event::factory()->create(['status' => 'draft', 'published_at' => null]);
    $startsAt = Carbon::parse('2026-05-01 18:45:00', 'UTC');

    app(SyncEventScheduleAction::class)->execute(
        event: $event,
        scheduleKind: ScheduleKind::Single,
        startsAt: $startsAt,
        endsAt: Carbon::parse('2026-05-01 20:00:00', 'UTC'),
        timezone: 'Asia/Kuala_Lumpur',
        timingMode: TimingMode::PrayerRelative,
        prayerReference: 'maghrib',
        prayerOffset: 5,
    );

    $expression = EventTimeExpression::query()
        ->where('event_id', $event->id)
        ->where('anchor_type', 'prayer')
        ->first();

    expect($expression?->metadata['prayer']['source'])->toBe(HardcodedPrayerFallback::SOURCE)
        ->and($expression?->metadata['prayer']['fetched_at'])->toBeString()
        ->and($expression?->resolved_at)->not->toBeNull()
        ->and($expression?->resolved_starts_at?->toIso8601String())->toBe($startsAt->toIso8601String());
});

it('uses a safe database default when creating event settings without an explicit registration flag', function () {
    $event = Event::factory()->create();
    $event->accessPolicy()->delete();

    $settings = EventAccessPolicy::query()->create([
        'event_id' => $event->id,
    ]);

    expect($settings->fresh()?->registration_required)->toBeFalse();
});

it('rejects direct calendar date changes without mutating the approved event', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = Event::factory()->for($institution)->create([
        'status' => 'approved',
        'starts_at' => now()->addDays(4),
        'ends_at' => now()->addDays(4)->addHour(),
    ]);

    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('admin', 'web'));

    $originalStart = $event->fresh()->starts_at;

    expect(fn () => app(ContributionDirectUpdates::class)->apply((string) $actor->getKey(), $event->getMorphClass(), (string) $event->getKey(), [
        'starts_at' => now()->addDays(8)->toDateTimeString(),
        'ends_at' => now()->addDays(8)->addHour()->toDateTimeString(),
    ]))->toThrow(EventChangeReviewRequiredException::class)
        ->and($event->fresh()->starts_at->equalTo($originalStart))->toBeTrue()
        ->and((string) $event->fresh()->status)->toBe('approved')
        ->and(EventChangeAnnouncement::query()->where('event_id', $event->id)->exists())->toBeFalse();
});

it('rolls back event admission changes when a model vetoes persistence', function (string $vetoedModel): void {
    $event = Event::factory()->create();
    $action = app(SyncEventResourceRelationsAction::class);
    $action->handle($event, ['registration_required' => false]);
    $event->refresh();

    if ($vetoedModel === Event::class) {
        Event::saving(static fn (Event $candidate): ?bool => $candidate->is($event) ? false : null);
    } else {
        EventAccessPolicy::saving(static fn (EventAccessPolicy $candidate): ?bool => $candidate->event_id === $event->getKey() ? false : null);
    }

    expect(fn () => $action->handle($event, ['registration_required' => true]))
        ->toThrow(RuntimeException::class, 'not saved');

    $event->refresh();

    expect($event->resolvedRegistrationMode())->toBe(PackageRegistrationMode::None)
        ->and($event->accessPolicy?->registration_required)->toBeFalse()
        ->and($event->accessPolicy?->walk_in_allowed)->toBeTrue();
})->with([
    'event' => Event::class,
    'access policy' => EventAccessPolicy::class,
]);
