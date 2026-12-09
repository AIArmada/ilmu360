<?php

declare(strict_types=1);

use AIArmada\Events\Data\EventFormat;
use App\Features\Discovery\Api\EventDiscoveryCriteriaBuilder;
use App\Features\Discovery\Api\SearchFilterKeys;
use App\Features\Discovery\Api\SearchFilterNormalizer;
use App\Features\Discovery\Api\SearchFilterRules;
use App\Features\Events\EntryPoints\Mcp\McpEventSearchService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

it('keeps the MCP event search validation contract on the shared filter vocabulary', function (): void {
    $ruleKeys = array_keys(app(McpEventSearchService::class)->validationRules());

    expect(array_values(array_diff(SearchFilterKeys::all(), $ruleKeys)))->toBeEmpty();
});

it('accepts scalar and list prayer_time values in the MCP search contract', function (): void {
    $rules = app(McpEventSearchService::class)->validationRules();

    expect(Validator::make(['prayer_time' => 'maghrib'], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['prayer_time' => ['maghrib', 'isha']], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['prayer_time' => [123]], $rules)->fails())->toBeTrue();
});

it('validates category ids from the supplied primitive filters', function (): void {
    $validCategoryId = eventCategoryId('kuliah_ceramah');
    $rules = app(SearchFilterRules::class)->rules(['event_category_ids' => [$validCategoryId]]);

    $valid = Validator::make(
        ['filters' => ['event_category_ids' => [$validCategoryId]]],
        $rules,
    );

    $invalid = Validator::make(
        ['filters' => ['event_category_ids' => [(string) Str::uuid()]]],
        $rules,
    );

    expect($valid->passes())->toBeTrue()
        ->and($invalid->errors()->keys())->toContain('filters.event_category_ids.0');
});

it('normalizes malformed area assignments without retaining invalid keys or values', function (): void {
    $normalizer = app(SearchFilterNormalizer::class);
    $areaId = (string) Str::uuid();

    expect($normalizer->normalizeForStorage([
        'area_assignments' => [
            'administrative_district' => $areaId,
            'malformed' => ['nested'],
            'invalid' => 'not-a-uuid',
            '' => $areaId,
            0 => $areaId,
        ],
    ]))->toBe(['area_assignments' => ['administrative_district' => $areaId]])
        ->and($normalizer->normalizeForStorage(['area_assignments' => 'invalid']))->toBeNull()
        ->and($normalizer->normalizeForStorage(['area_assignments' => ['invalid' => []]]))->toBeNull();
});

it('characterizes every published structured search field at the authoritative criteria boundary', function (): void {
    $id = (string) Str::uuid();
    $polygon = 'POLYGON((101 3,102 3,102 4,101 3))';
    $cases = [
        'country_id' => [$id, $id],
        'state_id' => [$id, $id],
        'city_id' => [$id, $id],
        'area_assignments' => [['administrative_district' => $id, 'bad-role' => $id], ['administrative_district' => $id]],
        'bbox' => ['101,3,102,4', ['west' => 101.0, 'south' => 3.0, 'east' => 102.0, 'north' => 4.0]],
        'polygon' => [' '.$polygon.' ', $polygon],
        'institution_id' => [$id, $id],
        'venue_id' => [$id, $id],
        'person_ids' => [[$id, $id, 'invalid'], [$id]],
        'key_person_roles' => [['imam', 'invalid', 'imam'], ['imam']],
        'person_in_charge_ids' => [[$id], [$id]],
        'person_in_charge_search' => [' Ustaz Ahmad ', 'Ustaz Ahmad'],
        'person_name_search' => [' Ahmad ', 'Ahmad'],
        'moderator_ids' => [[$id], [$id]],
        'imam_ids' => [[$id], [$id]],
        'khatib_ids' => [[$id], [$id]],
        'bilal_ids' => [[$id], [$id]],
        'domain_tag_ids' => [[$id], [$id]],
        'discipline_tag_ids' => [[$id], [$id]],
        'source_tag_ids' => [[$id], [$id]],
        'issue_tag_ids' => [[$id], [$id]],
        'reference_ids' => [[$id], [$id]],
        'reference_author_search' => [[' Ahmad '], ['Ahmad']],
        'starts_on_local_date' => ['2026-04-17', '2026-04-17'],
        'language_codes' => [['ms', 'ar', 'ms', 'not valid'], ['ms', 'ar']],
        'event_category_ids' => [[$id], [$id]],
        'event_format' => [[EventFormat::InPerson->value, 'invalid'], [EventFormat::InPerson->value]],
        'gender' => ['men_only', 'men_only'],
        'starts_after' => ['2026-04-17', '2026-04-17'],
        'starts_before' => ['2026-04-18', '2026-04-18'],
        'time_scope' => ['past', 'past'],
        'prayer_time' => [['maghrib', 'isha'], ['maghrib', 'isha']],
        'timing_mode' => ['prayer', 'prayer'],
        'starts_time_from' => [' 18:00 ', '18:00'],
        'starts_time_until' => ['20:00', '20:00'],
        'children_allowed' => [false, false],
        'is_muslim_only' => [false, false],
        'has_event_url' => [false, false],
        'has_live_url' => [false, false],
        'has_end_time' => [false, false],
        'age_group' => [['adults', 'invalid'], ['adults']],
    ];

    expect(array_keys($cases))->toEqualCanonicalizing(SearchFilterKeys::all());

    $builder = app(EventDiscoveryCriteriaBuilder::class);

    foreach ($cases as $field => [$input, $normalized]) {
        $criteria = $builder->fromSearch(' kuliah ', [$field => $input], 12, 'relevance', page: 1);

        expect($criteria->filters)->toBe([$field => $normalized])
            ->and($criteria->text)->toBe('kuliah')
            ->and($criteria->requiresDatabaseFiltering)->toBeTrue();
    }
});

it('preserves internal identity restrictions beyond the public facet limit and explicit false flags', function (): void {
    $builder = app(EventDiscoveryCriteriaBuilder::class);
    $ids = array_map(static fn (): string => (string) Str::uuid(), range(1, 51));
    $criteria = $builder->fromSearch('kuliah', [
        'matching_event_id' => [...$ids, $ids[0], 'invalid'],
        'saved_event_ids' => $ids,
        'going_event_ids' => $ids,
        'search_include_institutions' => false,
        'search_include_persons' => false,
        'search_include_references' => false,
    ], 200, 'relevance', radiusKm: 2000.0, page: 1);

    expect($criteria->filters['matching_event_id'])->toBe($ids)
        ->and($criteria->filters['saved_event_ids'])->toBe($ids)
        ->and($criteria->filters['going_event_ids'])->toBe($ids)
        ->and($criteria->eventFilters)->toBe([
            'search_include_institutions' => false,
            'search_include_persons' => false,
            'search_include_references' => false,
        ])
        ->and($criteria->perPage)->toBe(50)
        ->and($criteria->radiusKm)->toBe(1000.0)
        ->and($criteria->requiresDatabaseFiltering)->toBeTrue();

    $empty = $builder->fromSearch('kuliah', ['matching_event_id' => ['invalid']], 12, 'relevance', page: 1);

    expect($empty->filters)->toBe(['matching_event_id' => []])
        ->and($empty->requiresDatabaseFiltering)->toBeTrue();

    expect(fn () => $builder->fromSearch('kuliah', ['person_ids' => $ids], 12, 'relevance', page: 1))
        ->toThrow(ValidationException::class);
});

it('characterizes text admission and engine capability independently of provider health', function (): void {
    $builder = app(EventDiscoveryCriteriaBuilder::class);

    $plain = $builder->fromSearch('  تفسير  ', [], 12, 'relevance', page: 1);
    $short = $builder->fromSearch('اب', [], 12, 'relevance', page: 1);
    $browse = $builder->fromSearch('   ', [], 12, 'relevance', page: 1);
    $sorted = $builder->fromSearch('kuliah', [], 12, 'time', page: 1);
    $nearby = $builder->fromSearch('kuliah', [], 12, 'relevance', latitude: 3.0, longitude: 101.0, radiusKm: 0.5, page: 1);

    expect($plain->text)->toBe('تفسير')
        ->and($plain->fuzzyEligible)->toBeTrue()
        ->and($plain->requiresDatabaseFiltering)->toBeFalse()
        ->and($short->fuzzyEligible)->toBeFalse()
        ->and($browse->text)->toBeNull()
        ->and($browse->requiresDatabaseFiltering)->toBeTrue()
        ->and($sorted->requiresDatabaseFiltering)->toBeTrue()
        ->and($nearby->requiresDatabaseFiltering)->toBeTrue()
        ->and($nearby->radiusKm)->toBe(1.0);

    expect(fn () => $builder->fromSearch(str_repeat('a', 256), [], 12, 'relevance', page: 1))
        ->toThrow(ValidationException::class);
});
