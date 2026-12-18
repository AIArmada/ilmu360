<?php

declare(strict_types=1);

use App\Features\Institutions\Models\Institution;
use App\Platform\Search\Typesense\DiscoveryDocumentProvider;
use App\Platform\Search\Typesense\DiscoverySearchOutboxProcessor;
use App\Platform\Search\Typesense\DiscoverySurface;
use App\Platform\Search\Typesense\TypesenseDiscoveryClient;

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
    $surface = DiscoverySurface::Institutions;
    $collection = $surface->alias().'_live_'.now()->format('YmdHis');

    $institution = Institution::factory()->create(['name' => 'Live Typesense Institution']);

    try {
        $client->createCollection($provider->schemaFor($surface, $collection));
        $document = $provider->documentFor($institution);

        expect($document)->not->toBeNull();

        $results = $client->importDocuments($collection, [$document]);

        expect($results[0]['success'] ?? false)->toBeTrue();

        app(DiscoverySearchOutboxProcessor::class)->process(50, $surface);

        expect($client->retrieveCollection($collection))->not->toBeNull();
    } finally {
        $client->deleteCollection($collection);
    }
});
