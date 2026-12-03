<?php

declare(strict_types=1);

use App\Features\Events\EntryPoints\Mcp\Support\BatchEventIdentifierLookup;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Places\Api\PlaceCatalog;
use App\Features\References\Api\ReferenceLookup;

it('memoizes successful and missing identifiers per record type and per batch', function (): void {
    $institutions = Mockery::mock(InstitutionLookup::class);
    $persons = Mockery::mock(PersonLookup::class);
    $places = Mockery::mock(PlaceCatalog::class);
    $references = Mockery::mock(ReferenceLookup::class);

    $institutions->shouldReceive('resolveIdentifier')->with('same')->twice()->andReturn('institution-id');
    $institutions->shouldReceive('resolveIdentifier')->with('missing')->once()->andReturnNull();
    $persons->shouldReceive('resolveIdentifier')->with('same')->once()->andReturn('person-id');
    $places->shouldReceive('resolveVenueIdentifier')->with('same')->once()->andReturn('venue-id');
    $places->shouldReceive('resolveSpaceIdentifier')->with('same')->once()->andReturn('space-id');
    $references->shouldReceive('resolveIdentifier')->with('same')->once()->andReturn('reference-id');

    $batch = new BatchEventIdentifierLookup($institutions, $persons, $places, $references);

    for ($index = 0; $index < 3; $index++) {
        expect($batch->institution('same'))->toBe('institution-id')
            ->and($batch->institution('missing'))->toBeNull()
            ->and($batch->person('same'))->toBe('person-id')
            ->and($batch->venue('same'))->toBe('venue-id')
            ->and($batch->space('same'))->toBe('space-id')
            ->and($batch->reference('same'))->toBe('reference-id');
    }

    $nextBatch = new BatchEventIdentifierLookup($institutions, $persons, $places, $references);
    expect($nextBatch->institution('same'))->toBe('institution-id');
});
