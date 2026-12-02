<?php

use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use Illuminate\Support\Facades\Queue;
use App\Platform\Search\ReconcileSearchIndexJob;

beforeEach(function () {
    Queue::fake();
    config()->set('scout.queue', [
        'connection' => 'sync',
        'queue' => 'scout',
    ]);
});

it('queues institution reindex when an addressable is created for an institution', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);

    syncPrimaryAddressForTest($institution, [
        'line1' => 'Jalan Institution',
        'country' => 'Malaysia',
        'country_code' => 'MY',
    ]);

    Queue::assertPushed(ReconcileSearchIndexJob::class, fn (ReconcileSearchIndexJob $job): bool => $job->targets($institution));
});

it('queues institution and related event reindex when an addressable is created', function () {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
    ]);

    syncPrimaryAddressForTest($institution, [
        'line1' => 'Jalan Event',
        'country' => 'Malaysia',
        'country_code' => 'MY',
    ]);

    Queue::assertPushed(ReconcileSearchIndexJob::class, fn (ReconcileSearchIndexJob $job): bool => $job->targets($institution));
});

it('queues person reindex when an addressable is created for a person', function () {
    $person = Person::factory()->create(['status' => 'verified']);

    syncPrimaryAddressForTest($person, [
        'line1' => 'Jalan Person',
        'country' => 'Malaysia',
        'country_code' => 'MY',
    ]);

    Queue::assertPushed(ReconcileSearchIndexJob::class, fn (ReconcileSearchIndexJob $job): bool => $job->targets($person));
});

it('queues event reindex when an addressable is created for a venue with events', function () {
    $venue = Venue::factory()->create(['status' => 'verified']);
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'default_venue_id' => $venue->id,
    ]);

    syncPrimaryAddressForTest($venue, [
        'line1' => 'Jalan Venue',
        'country' => 'Malaysia',
        'country_code' => 'MY',
    ]);

    Queue::assertPushed(ReconcileSearchIndexJob::class, fn (ReconcileSearchIndexJob $job): bool => $job->targets($event));
});
