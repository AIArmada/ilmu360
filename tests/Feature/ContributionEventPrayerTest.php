<?php

use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Contributions\Actions\ApproveContributionRequestAction;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SuggestUpdate;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Discovery\Services\EventDiscoveryCriteriaFactory;
use App\Features\Events\Actions\Authoring\SyncEventClassificationsAction;
use App\Features\Events\Api\Data\EventChangeConfirmation;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\PostgresEventDiscovery;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Events\Support\AdminEventFormStateBuilder;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerOffset;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\Prayer\Api\PrayerTimesDTO;
use App\Features\Prayer\Persistence\PrayerTimesCache;
use App\Features\Prayer\Services\PrayerTimeExpressionResolver;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-02-15 12:00:00', 'Asia/Kuala_Lumpur'));
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(EventRoleSeeder::class);
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    fakePrayerTimesApi();
    Http::preventStrayRequests();
    Cache::flush();
    Bus::fake();
    config(['prayer.enabled' => true]);
});

function contributionPrayerOrganizer(): Institution
{
    return Institution::factory()->create(['status' => 'verified']);
}

function contributionOvernightIsyaDto(): PrayerTimesDTO
{
    $base = prayerCacheDto('2026-02-20');
    $times = $base->timesUtc;
    $times['isha'] = CarbonImmutable::parse('2026-02-20 15:58:00', 'UTC');

    return new PrayerTimesDTO(
        timesUtc: $times,
        source: $base->source,
        fetchedAt: $base->fetchedAt,
        timezoneUsed: $base->timezoneUsed,
        date: $base->date,
        zoneOrCell: $base->zoneOrCell,
    );
}

function contributionProviderEvent(User $actor, Institution $institution, string $prayerTime, string $eventDate, ?PrayerTimesDTO $feb20Dto = null, bool $published = true): Event
{
    eventCategoryId('komuniti_kebajikan');
    EventTaxonomy::query()->where('code', 'event_category')->update([
        'is_active' => true,
        'is_hierarchical' => true,
    ]);
    Cache::flush();

    app(PrayerTimesCache::class)->putMonthly('WLY01', '2026-02', [
        '2026-02-19' => prayerCacheDto('2026-02-19'),
        '2026-02-20' => $feb20Dto ?? prayerCacheDto('2026-02-20'),
    ], 'MY');

    $person = Person::factory()->create(['status' => 'verified']);

    $event = saveAdminEventForTest([
        'title' => 'Provider Prayer Event',
        'primary_organizer_id' => $institution->getKey(),
        'institution_id' => $institution->getKey(),
        'persons' => [$person->getKey()],
        'languages' => [languageId('ms')],
        'event_date' => $eventDate,
        'prayer_time' => $prayerTime,
        'timezone' => 'Asia/Kuala_Lumpur',
    ], $actor);

    if ($published) {
        $event->forceFill([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
        ])->save();
    }

    app(SyncEventClassificationsAction::class)->handle($event, [
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'domain_tags' => [submitEventTerm('domain')->getKey()],
        'discipline_tags' => [],
        'source_tags' => [],
        'issue_tags' => [],
    ]);

    return $event->fresh();
}

function contributionOnlineMyEvent(User $actor, bool $published = true): Event
{
    eventCategoryId('komuniti_kebajikan');
    EventTaxonomy::query()->where('code', 'event_category')->update([
        'is_active' => true,
        'is_hierarchical' => true,
    ]);
    Cache::flush();

    app(PrayerTimesCache::class)->putMonthly('WLY01', '2026-02', [
        '2026-02-19' => prayerCacheDto('2026-02-19'),
        '2026-02-20' => prayerCacheDto('2026-02-20'),
    ], 'MY');

    $person = Person::factory()->create(['status' => 'verified']);

    $event = saveAdminEventForTest([
        'title' => 'Online Prayer Event',
        'primary_organizer_id' => $person->getKey(),
        'persons' => [$person->getKey()],
        'event_format' => EventFormat::Online->value,
        'event_date' => '2026-02-20',
        'prayer_time' => EventPrayerTime::SelepasIsyak->value,
        'timezone' => 'Asia/Kuala_Lumpur',
    ], $actor);

    if ($published) {
        $event->forceFill([
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
        ])->save();
    }

    app(SyncEventClassificationsAction::class)->handle($event, [
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'domain_tags' => [],
        'discipline_tags' => [],
        'source_tags' => [],
        'issue_tags' => [],
    ]);

    return $event->fresh();
}

function contributionAddressedInstitution(string $iso2, string $name): Institution
{
    $country = $iso2 === 'MY'
        ? ensureTestMalaysiaCountry()
        : ensureTestAddressCountry(iso2: $iso2, name: $name, iso3: $iso2.'X', timezones: ['Asia/Jakarta'], phoneCode: '62');

    $institution = Institution::factory()->create(['status' => 'verified']);
    syncPrimaryAddressForTest($institution, ['country_id' => (string) $country->getKey()]);

    return $institution->fresh();
}

function contributionPrayerTimeOptions(mixed $component): array
{
    $select = collect($component->instance()->getForm('form')->getFlatFields())
        ->first(fn (mixed $field): bool => method_exists($field, 'getName') && $field->getName() === 'prayer_time');

    return is_object($select) && method_exists($select, 'getOptions') ? (array) $select->getOptions() : [];
}

function contributionPrayerExpression(Event $event): ?EventTimeExpression
{
    return EventTimeExpression::query()
        ->where('event_id', $event->getKey())
        ->where('anchor_type', 'prayer')
        ->whereNull('event_occurrence_id')
        ->whereNull('event_session_id')
        ->first();
}

function contributionSuggestParams(Event $event): array
{
    return [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subjectId' => $event->slug,
    ];
}

function contributionSuggestUrl(Event $event): string
{
    return route('api.client.contributions.suggest.store', [
        'subjectType' => ContributionSubjectType::Event->publicRouteSegment(),
        'subject' => $event->slug,
    ]);
}

function contributionPostgresTitles(string $prayerTime): array
{
    $criteria = app(EventDiscoveryCriteriaFactory::class)
        ->fromSearch(null, ['prayer_time' => $prayerTime], 50, 'time');

    return collect(app(PostgresEventDiscovery::class)->search($criteria)->items())
        ->pluck('title')
        ->all();
}

function contributionScheduleTitles(string $prayerTime): array
{
    return collect(app(PublicScheduleDiscoveryService::class)->search(null, ['prayer_time' => $prayerTime])->items())
        ->map(fn ($leaf): string => $leaf->event->title)
        ->unique()
        ->values()
        ->all();
}

it('preserves the provider instant and provenance on a UI direct title-only edit', function () {
    $owner = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasMaghrib->value, '2026-02-20');

    $expectedStart = CarbonImmutable::parse('2026-02-20 19:07:00', 'Asia/Kuala_Lumpur')->utc()->toIso8601String();
    $beforeMeta = contributionPrayerExpression($event)?->metadata['prayer'] ?? null;

    $owner->assignRole('admin');

    Livewire::actingAs($owner)
        ->test(SuggestUpdate::class, contributionSuggestParams($event))
        ->set('data.title', 'Provider Prayer Event Renamed')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertSet('changeReviewDecision', 'clarification_required')
        ->set('changeResolution', 'same_event')
        ->call('confirmChangeReview')
        ->assertHasNoFormErrors();

    $event->refresh();
    $expression = contributionPrayerExpression($event);

    expect($event->title)->toBe('Provider Prayer Event Renamed')
        ->and($event->starts_at->toIso8601String())->toBe($expectedStart)
        ->and($expression?->anchor_code)->toBe('maghrib')
        ->and($expression?->metadata['prayer'] ?? null)->toBe($beforeMeta)
        ->and($expression?->metadata['prayer']['zone'] ?? null)->toBe('WLY01')
        ->and($expression?->metadata['prayer']['country'] ?? null)->toBe('MY')
        ->and($expression?->metadata['prayer']['prayer_date'] ?? null)->toBe('2026-02-20');
});

it('preserves the provider instant and provenance on an API direct title-only edit', function () {
    $owner = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasMaghrib->value, '2026-02-20', published: false);

    $expectedStart = CarbonImmutable::parse('2026-02-20 19:07:00', 'Asia/Kuala_Lumpur')->utc()->toIso8601String();
    $beforeMeta = contributionPrayerExpression($event)?->metadata['prayer'] ?? null;

    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->postJson(contributionSuggestUrl($event), [
        'title' => 'Provider Prayer Event Renamed',
    ])->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    $event->refresh();
    $expression = contributionPrayerExpression($event);

    expect($event->title)->toBe('Provider Prayer Event Renamed')
        ->and($event->starts_at->toIso8601String())->toBe($expectedStart)
        ->and($expression?->anchor_code)->toBe('maghrib')
        ->and($expression?->metadata['prayer'] ?? null)->toBe($beforeMeta);
});

it('preserves the provider instant and provenance when a title-only proposal is approved', function () {
    $owner = User::factory()->create();
    $visitor = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasMaghrib->value, '2026-02-20');

    $expectedStart = CarbonImmutable::parse('2026-02-20 19:07:00', 'Asia/Kuala_Lumpur')->utc()->toIso8601String();
    $beforeMeta = contributionPrayerExpression($event)?->metadata['prayer'] ?? null;

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, contributionSuggestParams($event))
        ->set('data.title', 'Provider Prayer Event Renamed')
        ->set('data.proposer_note', 'Better title')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $event->getKey())->latest()->firstOrFail();

    expect($request->status)->toBe(ContributionRequestStatus::Pending)
        ->and($event->fresh()->title)->toBe('Provider Prayer Event');

    app(ApproveContributionRequestAction::class)->handle(
        $request->fresh(),
        $reviewer,
        null,
        new EventChangeConfirmation(confirmed: true, resolution: 'same_event'),
    );

    $event->refresh();
    $expression = contributionPrayerExpression($event);

    expect($event->title)->toBe('Provider Prayer Event Renamed')
        ->and($event->starts_at->toIso8601String())->toBe($expectedStart)
        ->and($expression?->anchor_code)->toBe('maghrib')
        ->and($expression?->metadata['prayer'] ?? null)->toBe($beforeMeta);
});

it('rejects a stale reviewed diff without approving the contribution request', function () {
    $owner = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasMaghrib->value, '2026-02-20');

    $request = ContributionRequest::factory()->create([
        'subject_type' => 'event',
        'entity_type' => $event->getMorphClass(),
        'entity_id' => (string) $event->getKey(),
        'proposed_data' => ['title' => 'Stale Confirmation Title'],
        'original_data' => ['title' => $event->title],
    ]);

    expect(fn () => app(ApproveContributionRequestAction::class)->handle(
        $request->fresh(),
        $reviewer,
        null,
        new EventChangeConfirmation(
            confirmed: true,
            resolution: 'same_event',
            reviewedDiff: ['title' => ['before' => 'Wrong', 'after' => 'Stale']],
        ),
    ))->toThrow(EventChangeReviewRequiredException::class)
        ->and($request->fresh()?->isPending())->toBeTrue()
        ->and($event->fresh()?->title)->toBe('Provider Prayer Event');
});

it('re-resolves a changed anchor through cached provider data after a title-only edit', function () {
    $owner = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasMaghrib->value, '2026-02-20', published: false);

    $owner->assignRole('admin');

    Livewire::actingAs($owner)
        ->test(SuggestUpdate::class, contributionSuggestParams($event))
        ->set('data.title', 'Provider Prayer Event Renamed')
        ->call('submit')
        ->assertHasNoFormErrors();

    Livewire::actingAs($owner)
        ->test(SuggestUpdate::class, contributionSuggestParams($event->fresh()))
        ->set('data.prayer_time', EventPrayerTime::SelepasIsyak->value)
        ->call('submit')
        ->assertHasNoFormErrors();

    $expectedStart = CarbonImmutable::parse('2026-02-20 20:16:00', 'Asia/Kuala_Lumpur')->utc()->toIso8601String();

    $event->refresh();
    $expression = contributionPrayerExpression($event);

    expect($event->starts_at->toIso8601String())->toBe($expectedStart)
        ->and($expression?->anchor_code)->toBe('isha')
        ->and($expression?->metadata['prayer']['zone'] ?? null)->toBe('WLY01')
        ->and($expression?->metadata['prayer']['country'] ?? null)->toBe('MY')
        ->and($expression?->metadata['prayer']['prayer_date'] ?? null)->toBe('2026-02-20');
});

it('rejects invalid prayer calendar combinations on the contribution API without writes', function (string $eventDate, string $prayerTime) {
    $owner = User::factory()->create();
    $visitor = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasMaghrib->value, '2026-02-20');

    $beforeStart = $event->starts_at->toIso8601String();

    Sanctum::actingAs($owner);

    $this->postJson(contributionSuggestUrl($event), [
        'event_date' => $eventDate,
        'prayer_time' => $prayerTime,
    ])->assertUnprocessable();

    Sanctum::actingAs($visitor);

    $this->postJson(contributionSuggestUrl($event), [
        'event_date' => $eventDate,
        'prayer_time' => $prayerTime,
        'proposer_note' => 'Invalid combo',
    ])->assertUnprocessable();

    expect(ContributionRequest::query()->where('entity_id', $event->getKey())->count())->toBe(0)
        ->and($event->fresh()->starts_at->toIso8601String())->toBe($beforeStart);
})->with([
    'friday zuhur' => ['2026-02-20', EventPrayerTime::SelepasZuhur->value],
    'thursday jumaat' => ['2026-02-19', EventPrayerTime::SelepasJumaat->value],
    'out-of-ramadan tarawih' => ['2026-06-10', EventPrayerTime::SelepasTarawih->value],
]);

it('accepts valid prayer calendar counterparts on the contribution API', function (string $eventDate, string $prayerTime) {
    $owner = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasMaghrib->value, '2026-02-20', published: false);

    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->postJson(contributionSuggestUrl($event), [
        'event_date' => $eventDate,
        'prayer_time' => $prayerTime,
    ])->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');
})->with([
    'thursday zuhur' => ['2026-02-19', EventPrayerTime::SelepasZuhur->value],
    'friday jumaat' => ['2026-02-20', EventPrayerTime::SelepasJumaat->value],
    'in-ramadan tarawih' => ['2026-02-20', EventPrayerTime::SelepasTarawih->value],
]);

it('requires a replacement for a direct isyak to tarawih contribution update', function () {
    $owner = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasIsyak->value, '2026-02-20');

    $owner->assignRole('admin');

    Livewire::actingAs($owner)
        ->test(SuggestUpdate::class, contributionSuggestParams($event))
        ->set('data.prayer_time', EventPrayerTime::SelepasTarawih->value)
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertSet('changeReviewDecision', 'replacement_required')
        ->assertSee(__('Change Review'));

    $event->refresh();
    $expression = contributionPrayerExpression($event);

    expect($expression?->anchor_code)->toBe('isha')
        ->and($event->prayer_reference)->toBe('isha')
        ->and(app(AdminEventFormStateBuilder::class)->formStateForRecord($event)['prayer_time'])->toBe(EventPrayerTime::SelepasIsyak->value)
        ->and(contributionPostgresTitles(EventPrayerTime::SelepasIsyak->value))->toContain($event->title)
        ->and(contributionPostgresTitles(EventPrayerTime::SelepasTarawih->value))->not->toContain($event->title)
        ->and(contributionScheduleTitles(EventPrayerTime::SelepasIsyak->value))->toContain($event->title)
        ->and(contributionScheduleTitles(EventPrayerTime::SelepasTarawih->value))->not->toContain($event->title);
});

it('blocks approval of an isyak to tarawih proposal that requires replacement', function () {
    $owner = User::factory()->create();
    $visitor = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasIsyak->value, '2026-02-20');

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, contributionSuggestParams($event))
        ->set('data.prayer_time', EventPrayerTime::SelepasTarawih->value)
        ->set('data.proposer_note', 'Tarawih session')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $event->getKey())->latest()->firstOrFail();

    expect(fn () => app(ApproveContributionRequestAction::class)->handle($request->fresh(), $reviewer))
        ->toThrow(EventChangeReviewRequiredException::class);

    $event->refresh();
    $expression = contributionPrayerExpression($event);

    expect($expression?->anchor_code)->toBe('isha')
        ->and($event->prayer_reference)->toBe('isha');
});

it('preserves the overnight instant on a UI direct title-only edit', function () {
    $owner = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasIsyak->value, '2026-02-20', contributionOvernightIsyaDto());

    $expectedStart = CarbonImmutable::parse('2026-02-21 00:03:00', 'Asia/Kuala_Lumpur')->utc()->toIso8601String();
    $beforeMeta = contributionPrayerExpression($event)?->metadata['prayer'] ?? null;

    expect($event->starts_at->toIso8601String())->toBe($expectedStart);

    $owner->assignRole('admin');

    Livewire::actingAs($owner)
        ->test(SuggestUpdate::class, contributionSuggestParams($event))
        ->set('data.title', 'Provider Prayer Event Renamed')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertSet('changeReviewDecision', 'clarification_required')
        ->set('changeResolution', 'same_event')
        ->call('confirmChangeReview')
        ->assertHasNoFormErrors();

    $event->refresh();
    $expression = contributionPrayerExpression($event);

    expect($event->title)->toBe('Provider Prayer Event Renamed')
        ->and($event->starts_at->toIso8601String())->toBe($expectedStart)
        ->and($expression?->anchor_code)->toBe('isha')
        ->and($expression?->metadata['prayer'] ?? null)->toBe($beforeMeta)
        ->and($expression?->metadata['prayer']['prayer_date'] ?? null)->toBe('2026-02-20');
});

it('preserves the overnight instant on an API direct title-only edit', function () {
    $owner = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasIsyak->value, '2026-02-20', contributionOvernightIsyaDto(), published: false);

    $expectedStart = CarbonImmutable::parse('2026-02-21 00:03:00', 'Asia/Kuala_Lumpur')->utc()->toIso8601String();
    $beforeMeta = contributionPrayerExpression($event)?->metadata['prayer'] ?? null;

    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->postJson(contributionSuggestUrl($event), [
        'title' => 'Provider Prayer Event Renamed',
    ])->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    $event->refresh();
    $expression = contributionPrayerExpression($event);

    expect($event->title)->toBe('Provider Prayer Event Renamed')
        ->and($event->starts_at->toIso8601String())->toBe($expectedStart)
        ->and($expression?->anchor_code)->toBe('isha')
        ->and($expression?->metadata['prayer'] ?? null)->toBe($beforeMeta);
});

it('preserves the overnight instant when a title-only proposal is approved', function () {
    $owner = User::factory()->create();
    $visitor = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasIsyak->value, '2026-02-20', contributionOvernightIsyaDto());

    $expectedStart = CarbonImmutable::parse('2026-02-21 00:03:00', 'Asia/Kuala_Lumpur')->utc()->toIso8601String();
    $beforeMeta = contributionPrayerExpression($event)?->metadata['prayer'] ?? null;

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, contributionSuggestParams($event))
        ->set('data.title', 'Provider Prayer Event Renamed')
        ->set('data.proposer_note', 'Better title')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $event->getKey())->latest()->firstOrFail();

    app(ApproveContributionRequestAction::class)->handle(
        $request->fresh(),
        $reviewer,
        null,
        new EventChangeConfirmation(confirmed: true, resolution: 'same_event'),
    );

    $event->refresh();
    $expression = contributionPrayerExpression($event);

    expect($event->title)->toBe('Provider Prayer Event Renamed')
        ->and($event->starts_at->toIso8601String())->toBe($expectedStart)
        ->and($expression?->anchor_code)->toBe('isha')
        ->and($expression?->metadata['prayer'] ?? null)->toBe($beforeMeta);
});

it('resolves the intended prayer day on an intentional overnight date change', function () {
    $owner = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasIsyak->value, '2026-02-20', contributionOvernightIsyaDto(), published: false);

    $owner->assignRole('admin');

    Livewire::actingAs($owner)
        ->test(SuggestUpdate::class, contributionSuggestParams($event))
        ->set('data.event_date', '2026-02-19')
        ->set('data.prayer_time', EventPrayerTime::SelepasIsyak->value)
        ->call('submit')
        ->assertHasNoFormErrors();

    $expectedStart = CarbonImmutable::parse('2026-02-19 20:16:00', 'Asia/Kuala_Lumpur')->utc()->toIso8601String();

    $event->refresh();
    $expression = contributionPrayerExpression($event);

    expect($event->starts_at->toIso8601String())->toBe($expectedStart)
        ->and($expression?->anchor_code)->toBe('isha')
        ->and($expression?->metadata['prayer']['prayer_date'] ?? null)->toBe('2026-02-19');
});

it('shows exact-MY tarawih options for an address-less online event', function () {
    $owner = User::factory()->create();
    $owner->assignRole('super_admin');
    $event = contributionOnlineMyEvent($owner);

    expect(contributionPrayerExpression($event)?->metadata['prayer']['country'] ?? null)->toBe('MY');

    $component = Livewire::actingAs($owner)
        ->test(SuggestUpdate::class, contributionSuggestParams($event))
        ->set('data.event_date', '2026-02-17');

    expect(contributionPrayerTimeOptions($component))->not->toHaveKey(EventPrayerTime::SelepasTarawih->value);

    $component->set('data.event_date', '2026-02-20');

    expect(contributionPrayerTimeOptions($component))->toHaveKey(EventPrayerTime::SelepasTarawih->value);
});

it('updates tarawih options when the contribution location changes country', function () {
    $owner = User::factory()->create();
    $malaysia = contributionAddressedInstitution('MY', 'Malaysia');
    $indonesia = contributionAddressedInstitution('ID', 'Indonesia');
    addTestMember($malaysia, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $malaysia, EventPrayerTime::SelepasIsyak->value, '2026-02-20');

    $component = Livewire::actingAs($owner)
        ->test(SuggestUpdate::class, contributionSuggestParams($event))
        ->set('data.event_date', '2026-02-17');

    expect(contributionPrayerTimeOptions($component))->not->toHaveKey(EventPrayerTime::SelepasTarawih->value);

    $component
        ->set('data.location_same_as_institution', false)
        ->set('data.location_type', 'institution')
        ->set('data.location_institution_id', (string) $indonesia->getKey());

    expect(contributionPrayerTimeOptions($component))->toHaveKey(EventPrayerTime::SelepasTarawih->value);
});

it('accepts and rejects tarawih consistently on the contribution API for an address-less event', function () {
    $owner = User::factory()->create();
    $owner->assignRole('super_admin');
    $event = contributionOnlineMyEvent($owner, published: false);

    Sanctum::actingAs($owner);

    $this->postJson(contributionSuggestUrl($event), [
        'event_date' => '2026-02-17',
        'prayer_time' => EventPrayerTime::SelepasTarawih->value,
    ])->assertUnprocessable();

    $this->postJson(contributionSuggestUrl($event), [
        'event_date' => '2026-02-20',
        'prayer_time' => EventPrayerTime::SelepasTarawih->value,
    ])->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');
});

it('preserves non-default prayer offsets on UI direct title-only edits', function (PrayerOffset $offset) {
    $owner = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasMaghrib->value, '2026-02-20');

    $expectedStart = CarbonImmutable::parse('2026-02-20 19:02:00', 'Asia/Kuala_Lumpur')->addMinutes($offset->minutes());

    rewritePrayerExpressionOffset($event, $offset, $expectedStart);

    $owner->assignRole('admin');

    Livewire::actingAs($owner)
        ->test(SuggestUpdate::class, contributionSuggestParams($event->fresh()))
        ->set('data.title', 'Provider Prayer Event Renamed')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertSet('changeReviewDecision', 'clarification_required')
        ->set('changeResolution', 'same_event')
        ->call('confirmChangeReview')
        ->assertHasNoFormErrors();

    $event = $event->fresh();
    $expression = contributionPrayerExpression($event);

    expect($expression?->anchor_code)->toBe('maghrib')
        ->and($expression?->relation)->toBe($offset->minutes() < 0 ? 'before' : 'after')
        ->and($expression?->offset_minutes)->toBe(abs($offset->minutes()))
        ->and($expression?->display_label)->toBe($offset->displayText(PrayerReference::Maghrib))
        ->and($event->starts_at->toIso8601String())->toBe($expectedStart->utc()->toIso8601String())
        ->and(app(PrayerTimeExpressionResolver::class)->resolve($expression->fresh()->toData())?->toIso8601String())->toBe($expectedStart->utc()->toIso8601String());
})->with([
    'before 30' => [PrayerOffset::Before30],
    'after 30' => [PrayerOffset::After30],
    'after 60' => [PrayerOffset::After60],
    'before 15' => [PrayerOffset::Before15],
]);

it('preserves non-default prayer offsets on API direct title-only edits', function (PrayerOffset $offset) {
    $owner = User::factory()->create();
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasMaghrib->value, '2026-02-20', published: false);

    $expectedStart = CarbonImmutable::parse('2026-02-20 19:02:00', 'Asia/Kuala_Lumpur')->addMinutes($offset->minutes());

    rewritePrayerExpressionOffset($event, $offset, $expectedStart);

    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->postJson(contributionSuggestUrl($event->fresh()), [
        'title' => 'Provider Prayer Event Renamed',
    ])->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    $event = $event->fresh();
    $expression = contributionPrayerExpression($event);

    expect($expression?->anchor_code)->toBe('maghrib')
        ->and($expression?->relation)->toBe($offset->minutes() < 0 ? 'before' : 'after')
        ->and($expression?->offset_minutes)->toBe(abs($offset->minutes()))
        ->and($expression?->display_label)->toBe($offset->displayText(PrayerReference::Maghrib))
        ->and($event->starts_at->toIso8601String())->toBe($expectedStart->utc()->toIso8601String())
        ->and(app(PrayerTimeExpressionResolver::class)->resolve($expression->fresh()->toData())?->toIso8601String())->toBe($expectedStart->utc()->toIso8601String());
})->with([
    'before 30' => [PrayerOffset::Before30],
    'after 30' => [PrayerOffset::After30],
    'after 60' => [PrayerOffset::After60],
    'before 15' => [PrayerOffset::Before15],
]);

it('preserves non-default prayer offsets when a title-only proposal is approved', function (PrayerOffset $offset) {
    $owner = User::factory()->create();
    $visitor = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $institution = contributionPrayerOrganizer();
    addTestMember($institution, $owner, MemberRole::Owner);
    $event = contributionProviderEvent($owner, $institution, EventPrayerTime::SelepasMaghrib->value, '2026-02-20');

    $expectedStart = CarbonImmutable::parse('2026-02-20 19:02:00', 'Asia/Kuala_Lumpur')->addMinutes($offset->minutes());

    rewritePrayerExpressionOffset($event, $offset, $expectedStart);

    Livewire::actingAs($visitor)
        ->test(SuggestUpdate::class, contributionSuggestParams($event->fresh()))
        ->set('data.title', 'Provider Prayer Event Renamed')
        ->set('data.proposer_note', 'Better title')
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->where('entity_id', $event->getKey())->latest()->firstOrFail();

    app(ApproveContributionRequestAction::class)->handle(
        $request->fresh(),
        $reviewer,
        null,
        new EventChangeConfirmation(confirmed: true, resolution: 'same_event'),
    );

    $event = $event->fresh();
    $expression = contributionPrayerExpression($event);

    expect($expression?->anchor_code)->toBe('maghrib')
        ->and($expression?->relation)->toBe($offset->minutes() < 0 ? 'before' : 'after')
        ->and($expression?->offset_minutes)->toBe(abs($offset->minutes()))
        ->and($expression?->display_label)->toBe($offset->displayText(PrayerReference::Maghrib))
        ->and($event->starts_at->toIso8601String())->toBe($expectedStart->utc()->toIso8601String())
        ->and(app(PrayerTimeExpressionResolver::class)->resolve($expression->fresh()->toData())?->toIso8601String())->toBe($expectedStart->utc()->toIso8601String());
})->with([
    'before 30' => [PrayerOffset::Before30],
    'after 30' => [PrayerOffset::After30],
    'after 60' => [PrayerOffset::After60],
    'before 15' => [PrayerOffset::Before15],
]);
