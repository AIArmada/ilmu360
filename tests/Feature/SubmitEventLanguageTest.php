<?php

use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\EntryPoints\Livewire\Pages\SubmitEvent\Create;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Models\User;
use App\Platform\Language\MalaysiaLanguageCatalog;
use App\Platform\Language\Models\Language;
use App\Shared\Cache\SelectionCatalogCache;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\LanguageSeeder;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    fakePrayerTimesApi();

    $this->seed(EventRoleSeeder::class);
});

/**
 * @return array{domain_tag: EventTerm, discipline_tag: EventTerm, institution: Institution, person: Person}
 */
function submitEventLanguageFixtures(): array
{
    return [
        'domain_tag' => submitEventTerm('domain'),
        'discipline_tag' => submitEventTerm('discipline'),
        'institution' => Institution::factory()->create(['status' => 'verified']),
        'person' => Person::factory()->create(['status' => 'verified']),
    ];
}

/**
 * @param  array{domain_tag: EventTerm, discipline_tag: EventTerm, institution: Institution, person: Person}  $fixtures
 * @return array<string, mixed>
 */
function submitEventLanguageFormData(array $fixtures, array $overrides = []): array
{
    return array_merge([
        'title' => 'Submit Event Language',
        'domain_tags' => [$fixtures['domain_tag']->id],
        'discipline_tags' => [$fixtures['discipline_tag']->id],
        'event_category_ids' => eventCategoryId('kuliah_ceramah'),
        'event_date' => now()->addDays(5)->toDateString(),
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'description' => 'Test description',
        'event_format' => EventFormat::Physical->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'languages' => [languageId('ms')],
        'primary_organizer_id' => $fixtures['institution']->id,
        'persons' => [$fixtures['person']->id],
        'submitter_name' => 'Test User',
        'submitter_email' => 'test@example.com',
    ], $overrides);
}

it('offers Malaysia-relevant languages in the submit form', function (): void {
    app(LanguageSeeder::class)->run();
    app(SelectionCatalogCache::class)->bustLanguages();

    $languageIds = Language::query()
        ->whereIn('code', MalaysiaLanguageCatalog::codes())
        ->pluck('id', 'code')
        ->all();

    $expectedOptions = collect(MalaysiaLanguageCatalog::codes())
        ->mapWithKeys(fn (string $code): array => [
            (string) $languageIds[$code] => MalaysiaLanguageCatalog::labels()[$code],
        ])
        ->all();

    Livewire::test(Create::class)
        ->assertFormFieldExists('languages', function (Select $field) use ($expectedOptions): bool {
            expect($field->getOptions())->toBe($expectedOptions);

            return true;
        });
});

it('resolves current language identities after a catalog is bulk replaced', function (): void {
    $oldId = languageId('ms');
    app(SelectionCatalogCache::class)->languageOptionsForCodes(MalaysiaLanguageCatalog::codes());
    $currentId = (string) Str::uuid();
    DB::table('languages')->where('id', $oldId)->update(['id' => $currentId]);

    Livewire::test(Create::class)
        ->assertSet('data.languages', [$currentId])
        ->assertFormFieldExists('languages', function (Select $field) use ($oldId, $currentId): bool {
            expect($field->getOptions())
                ->toHaveKey($currentId, 'Bahasa Melayu')
                ->not->toHaveKey($oldId)
                ->and($field->getOptionLabels())->toBe([$currentId => 'Bahasa Melayu']);

            return true;
        });
});

it('prefills catalog language identities from event-scoped language codes', function (string $queryKey): void {
    $owner = User::factory()->create();
    $owner->assignRole(AIArmada\Authz\Features\Authorization\Models\Role::findOrCreate('admin', 'web'));
    $event = Event::factory()->create([
        'status' => 'draft',
        'created_by_type' => $owner->getMorphClass(),
        'created_by_id' => $owner->getKey(),
    ]);
    $languageIds = [languageId('ms'), languageId('ar')];
    $event->syncLanguages($languageIds);

    Livewire::actingAs($owner)
        ->withQueryParams([$queryKey => $event->getKey()])
        ->test(Create::class)
        ->assertSet('data.languages', $languageIds)
        ->assertFormFieldExists('languages', function (Select $field) use ($languageIds): bool {
            expect($field->getOptionLabels())->toBe([
                $languageIds[0] => 'Bahasa Melayu',
                $languageIds[1] => 'Bahasa Arab',
            ]);

            return true;
        });
})->with([
    'new session' => ['event'],
    'duplicate event' => ['duplicate'],
]);

it('can submit event with single language', function () {
    $fixtures = submitEventLanguageFixtures();

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventLanguageFormData($fixtures, [
            'title' => 'Single Language Event',
            'languages' => [languageId('ms')],
        ]),
    )
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    $event = submittedOccurrenceByTitle('Single Language Event');
    expect($event->languages)->toHaveCount(1)
        ->and($event->languages->first()->language_code)->toBe('ms');
});

it('can submit event with multiple languages', function () {
    $fixtures = submitEventLanguageFixtures();

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventLanguageFormData($fixtures, [
            'title' => 'Multi Language Event',
            'languages' => [languageId('ms'), languageId('ar'), languageId('en')],
        ]),
    )
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    $event = submittedOccurrenceByTitle('Multi Language Event');
    expect($event->languages)->toHaveCount(3);
    $languageCodes = $event->languages->pluck('language_code')->toArray();
    expect($languageCodes)->toContain('ms', 'ar', 'en');
});

it('requires at least one language', function () {
    $fixtures = submitEventLanguageFixtures();

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventLanguageFormData($fixtures, [
            'title' => 'No Language Event',
            'languages' => [],
        ]),
    )
        ->call('submit')
        ->assertHasErrors(['data.languages']);
});

it('preserves existing event languages when replacement identities are invalid', function (): void {
    $event = Event::factory()->create();
    $event->syncLanguages([languageId('ms')]);

    expect(fn () => $event->syncLanguages(['invalid']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $event->syncLanguages([(string) Str::uuid()]))
        ->toThrow(ValidationException::class)
        ->and($event->languages()->pluck('language_code')->all())->toBe(['ms']);

    $event->syncLanguages([languageId('ar'), languageId('ms'), languageId('ar')]);

    expect($event->languages()->orderBy('sort_order')->pluck('language_code')->all())->toBe(['ar', 'ms']);
});

it('does not partially persist resource relations if a language is invalid', function (): void {
    $event = Event::factory()->create();
    $event->syncLanguages([languageId('ms')]);
    $originalMode = $event->resolvedRegistrationMode();

    expect(fn () => app(\App\Features\Events\Actions\Authoring\SyncEventResourceRelationsAction::class)->handle($event, [
        'registration_required' => $originalMode->value === 'none',
        'languages' => [(string) Str::uuid()],
    ]))->toThrow(ValidationException::class)
        ->and($event->refresh()->resolvedRegistrationMode())->toBe($originalMode)
        ->and($event->languages()->pluck('language_code')->all())->toBe(['ms']);
});
