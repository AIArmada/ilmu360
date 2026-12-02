<?php

use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use Illuminate\Support\Facades\Queue;
use App\Platform\Search\ReconcileSearchIndexJob;

it('queues person reindexing when a person address changes', function () {
    Queue::fake();
    config()->set('scout.queue', [
        'connection' => 'sync',
        'queue' => 'scout',
    ]);

    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($person, [
        'line1' => 'Jalan Baru 1',
    ]);

    Queue::assertPushed(ReconcileSearchIndexJob::class, fn (ReconcileSearchIndexJob $job): bool => $job->targets($person));
});

it('queues institution and related event reindexing when an institution address changes', function () {
    Queue::fake();
    config()->set('scout.queue', [
        'connection' => 'sync',
        'queue' => 'scout',
    ]);

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $event = Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
    ]);

    syncPrimaryAddressForTest($institution, [
        'line1' => 'Jalan Baru 2',
    ]);

    Queue::assertPushed(ReconcileSearchIndexJob::class, fn (ReconcileSearchIndexJob $job): bool => $job->targets($institution));

    Queue::assertPushed(ReconcileSearchIndexJob::class, fn (ReconcileSearchIndexJob $job): bool => $job->targets($event));
});
