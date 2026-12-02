<?php

declare(strict_types=1);

use App\Features\Persons\Models\Person;
use App\Platform\Search\ReconcileSearchIndexJob;
use Illuminate\Support\Facades\Queue;
use Laravel\Scout\Engines\Engine;
use Laravel\Scout\EngineManager;

it('reconciles delayed index jobs against the current public state and deletion', function (): void {
    Queue::fake();
    config()->set('scout.queue', ['connection' => 'sync', 'queue' => 'scout']);
    $person = Person::factory()->create(['status' => 'verified']);
    $job = new ReconcileSearchIndexJob($person->newCollection([$person]));
    $person->update(['status' => 'rejected']);

    $engine = Mockery::mock(Engine::class);
    $engine->shouldReceive('delete')->twice()->with(Mockery::on(fn ($models): bool => (string) $models->first()->getKey() === (string) $person->getKey()));
    $engine->shouldReceive('update')->once()->with(Mockery::on(fn ($models): bool => $models->first()->shouldBeSearchable()));
    $manager = Mockery::mock(EngineManager::class);
    $manager->shouldReceive('engine')->andReturn($engine);
    app()->instance(EngineManager::class, $manager);

    $job->handle();
    $person->update(['status' => 'verified']);
    $job->handle();
    $person->delete();
    $job->handle();
});
