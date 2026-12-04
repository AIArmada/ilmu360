<?php

declare(strict_types=1);

use App\Features\Discovery\Api\SearchFilterKeys;
use App\Features\Discovery\Api\SearchFilterNormalizer;
use App\Features\Discovery\Api\SearchFilterRules;
use App\Features\Events\EntryPoints\Mcp\McpEventSearchService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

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
