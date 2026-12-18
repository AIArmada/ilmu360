<?php

declare(strict_types=1);

use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Platform\Search\Typesense\DiscoveryDocumentProvider;
use App\Platform\Search\Typesense\DiscoverySearchReadiness;
use App\Platform\Search\Typesense\DiscoverySurface;
use App\Platform\Search\Typesense\TypesenseDiscoveryClient;
use Laravel\Scout\Engines\TypesenseEngine;

it('keeps Typesense disabled by default and imports into a live collection when explicitly enabled', function (): void {
    $liveEnabled = env('TYPESENSE_LIVE_TEST') === true || env('TYPESENSE_LIVE_TEST') === 'true';

    $provider = app(DiscoveryDocumentProvider::class);

    expect($provider->aliasFor(DiscoverySurface::Institutions))->toBe('institutions_v1')
        ->and($provider->aliasFor(DiscoverySurface::Venues))->toBe('venues_v1');

    if (! $liveEnabled) {
        expect((bool) config('discovery.typesense.outbox_enabled', false))->toBeFalse();

        return;
    }

    config()->set('discovery.typesense.outbox_enabled', true);

    $client = TypesenseDiscoveryClient::forPurpose('indexing');
    $institution = Institution::factory()->create(['name' => 'Wavefive Institution']);
    $models = [
        $institution,
        Person::factory()->create(['name' => 'Wavefive Person']),
        Reference::factory()->create(['title' => 'Wavefive Reference']),
        Venue::factory()->create(['name' => 'Wavefive Venue', 'status' => 'verified']),
        Event::factory()->for($institution)->create([
            'title' => 'Wavefive Event',
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now(),
        ]),
    ];
    config()->set('scout.prefix', 'test_'.bin2hex(random_bytes(6)).'_');
    config()->set('scout.driver', 'typesense');
    $engine = new TypesenseEngine(TypesenseDiscoveryClient::forPurpose('search')->client(), 1000, config('scout.typesense'));

    foreach ($models as $model) {
        $surface = $provider->surfaceForModel($model);
        $alias = $surface->alias();
        $collection = $alias.'_live';
        $client->createCollection($provider->schemaFor($surface, $collection));
        try {
            $document = $provider->documentFor($model);
            expect($document)->not->toBeNull();
            $results = $client->importDocuments($collection, [$document]);
            expect($results[0]['success'] ?? false)->toBeTrue($results[0]['error'] ?? '');
            $client->upsertAlias($alias, $collection);
            try {
                expect(app(DiscoverySearchReadiness::class)->evaluate($surface))->toBeTrue($alias);
                $result = $engine->paginate($model::search('Wavefive'), 10, 1);
                expect($result['hits'][0]['document']['document_revision'] ?? null)->toBe($document['document_revision']);
            } finally {
                $client->client()->aliases[$alias]->delete();
            }
        } finally {
            $client->deleteCollection($collection);
        }
    }
});
