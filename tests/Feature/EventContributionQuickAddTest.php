<?php

use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\EventTaxonomyCode;
use App\Features\Events\Api\Filament\EventContributionFormContext;
use App\Features\Events\Api\Filament\EventContributionFormMode;
use App\Features\Events\Api\Filament\EventContributionFormSchema;
use App\Features\Events\Support\EventContributionFormRules;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Models\Reference;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;

/**
 * @param  array<int, mixed>  $components
 * @return array<int, object>
 */
function flattenEventContributionComponents(array $components): array
{
    $flattened = [];

    foreach ($components as $component) {
        if (! is_object($component)) {
            continue;
        }

        $flattened[] = $component;

        $reflection = new ReflectionObject($component);

        while (! $reflection->hasProperty('childComponents') && ($parent = $reflection->getParentClass())) {
            $reflection = $parent;
        }

        if (! $reflection->hasProperty('childComponents')) {
            continue;
        }

        $childComponents = $reflection->getProperty('childComponents')->getValue($component);

        if (! is_array($childComponents)) {
            continue;
        }

        foreach ($childComponents as $nestedComponents) {
            if (is_array($nestedComponents)) {
                array_push($flattened, ...flattenEventContributionComponents($nestedComponents));
            }
        }
    }

    return $flattened;
}

function eventContributionUpdateComponents(): array
{
    $schema = app(EventContributionFormSchema::class);
    $context = new EventContributionFormContext(mode: EventContributionFormMode::Update);

    return [
        ...$schema->topicComponents($context),
        ...$schema->scheduleComponents($context),
        ...$schema->attendanceComponents($context),
        ...$schema->organizerComponents($context),
        ...$schema->locationComponents($context),
        ...$schema->speakerComponents($context),
    ];
}

function eventContributionSelect(string $name): Select
{
    $select = collect(flattenEventContributionComponents(eventContributionUpdateComponents()))
        ->first(fn (mixed $component): bool => $component instanceof Select && $component->getName() === $name);

    expect($select)->toBeInstanceOf(Select::class);

    return $select;
}

it('exposes quick-add actions for every update-form event select that supports create option', function () {
    $quickAddFieldNames = [
        'discipline_tags',
        'issue_tags',
        'reference_ids',
        'primary_organizer_institution_id',
        'primary_organizer_person_id',
        'location_institution_id',
        'location_venue_id',
        'person_ids',
    ];

    foreach ($quickAddFieldNames as $fieldName) {
        $field = eventContributionSelect($fieldName);

        expect($field->hasCreateOptionActionFormSchema())->toBeTrue()
            ->and($field->getCreateOptionUsing())->toBeInstanceOf(Closure::class);
    }
});

it('creates pending related records from event update quick-add actions', function () {
    $institutionId = (eventContributionSelect('primary_organizer_institution_id')->getCreateOptionUsing())(
        [
            'name' => 'Masjid Quick Add Update',
            'type' => 'masjid',
        ],
        Schema::make(),
    );

    $personId = (eventContributionSelect('primary_organizer_person_id')->getCreateOptionUsing())(
        [
            'name' => 'Ustaz Quick Add Update',
            'gender' => 'male',
        ],
        Schema::make(),
    );

    $venueId = (eventContributionSelect('location_venue_id')->getCreateOptionUsing())(
        [
            'name' => 'Dewan Quick Add Update',
            'type' => 'dewan',
        ],
        Schema::make(),
    );

    $referenceId = (eventContributionSelect('reference_ids')->getCreateOptionUsing())(
        [
            'title' => 'Kitab Quick Add Update',
            'type' => 'book',
        ],
        Schema::make(),
    );

    expect(Institution::query()->findOrFail($institutionId)->status)->toBe(InstitutionStatus::Pending)
        ->and(Person::query()->findOrFail($personId)->status)->toBe('pending')
        ->and(Venue::query()->findOrFail($venueId)->status)->toBe('pending')
        ->and(Reference::query()->findOrFail($referenceId)->status)->toBe(\AIArmada\References\Enums\ReferenceStatus::Pending);
});

it('creates pending tags from event update quick-add actions', function () {
    $disciplineTagId = (eventContributionSelect('discipline_tags')->getCreateOptionUsing())([
        'name' => 'Usul Fiqh Quick Add',
    ]);

    $issueTagId = (eventContributionSelect('issue_tags')->getCreateOptionUsing())([
        'name' => 'Pemuda Quick Add',
    ]);

    $disciplineTag = EventTerm::query()->findOrFail($disciplineTagId);
    $issueTag = EventTerm::query()->findOrFail($issueTagId);

    expect($disciplineTag->is_active)->toBeTrue()
        ->and(EventTaxonomy::query()->findOrFail($disciplineTag->event_taxonomy_id)->code)->toBe(EventTaxonomyCode::Discipline->value)
        ->and($disciplineTag->name)->toBe('Usul Fiqh Quick Add')
        ->and($issueTag->is_active)->toBeTrue()
        ->and(EventTaxonomy::query()->findOrFail($issueTag->event_taxonomy_id)->code)->toBe(EventTaxonomyCode::Issue->value)
        ->and($issueTag->name)->toBe('Pemuda Quick Add');
});

it('keeps sebelum maghrib available outside ramadhan while restricting selepas tarawih', function (): void {
    $outsideRamadhan = EventContributionFormRules::prayerTimeOptions('2027-03-20', 'Asia/Kuala_Lumpur');
    $duringRamadhan = EventContributionFormRules::prayerTimeOptions('2027-02-20', 'Asia/Kuala_Lumpur');

    expect($outsideRamadhan)
        ->toHaveKey(EventPrayerTime::SebelumMaghrib->value)
        ->not->toHaveKey(EventPrayerTime::SelepasTarawih->value)
        ->and($duringRamadhan)
        ->toHaveKey(EventPrayerTime::SebelumMaghrib->value)
        ->toHaveKey(EventPrayerTime::SelepasTarawih->value);
});

it('swaps zuhur for the jumaat pair on friday', function (): void {
    // 2026-10-02 is a Friday; 2026-10-03 is a Saturday.
    $friday = EventContributionFormRules::prayerTimeOptions('2026-10-02', 'Asia/Kuala_Lumpur');
    $saturday = EventContributionFormRules::prayerTimeOptions('2026-10-03', 'Asia/Kuala_Lumpur');

    expect($friday)
        ->not->toHaveKey(EventPrayerTime::SelepasZuhur->value)
        ->toHaveKey(EventPrayerTime::SebelumJumaat->value)
        ->toHaveKey(EventPrayerTime::SelepasJumaat->value)
        ->and($saturday)
        ->toHaveKey(EventPrayerTime::SelepasZuhur->value)
        ->not->toHaveKey(EventPrayerTime::SebelumJumaat->value)
        ->not->toHaveKey(EventPrayerTime::SelepasJumaat->value);
});
