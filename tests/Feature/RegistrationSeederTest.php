<?php

use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use App\Features\Events\Models\Event;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Database\Seeders\RegistrationSeeder;

it('seeds registrations for events with registration enabled', function (): void {
    User::factory()->count(3)->create();

    $event = Event::factory()
        ->has(EventAccessPolicy::factory()->state([
            'registration_required' => true,
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addDay(),
        ]), 'accessPolicy')
        ->create();

    (new RegistrationSeeder)->run();

    expect(Registration::query()->where('event_id', $event->id)->count())->toBeGreaterThan(0);
});
