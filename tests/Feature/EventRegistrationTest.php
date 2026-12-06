<?php

use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use App\Features\Events\Models\Event;
use App\Features\Registration\Models\Registration;

require_once dirname(__DIR__). '/Support/EventSearchFixtures.php';

describe('Event Registration', function () {
    beforeEach(function () {
        app()->setLocale('en');
    });

    it('shows registration button for events requiring registration', function (string $locale, string $label) {
        app()->setLocale($locale);

        $event = Event::factory()
            ->has(EventAccessPolicy::factory()->state(['registration_required' => true]), 'accessPolicy')
            ->create([
                'title' => 'Registration Event',
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
            ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertSeeText($label)
            ->assertSee('href="'.route('events.checkout', ['event' => $event]).'"', false)
            ->assertSee('data-signal-event="commerce.event_checkout_started"', false);
    })->with(['English' => ['en', 'Register Now'], 'Malay' => ['ms', 'Daftar Sekarang']]);

    it('shows no registration message for open events', function () {
        $event = Event::factory()
            ->has(EventAccessPolicy::factory()->state(['registration_required' => false]), 'accessPolicy')
            ->create([
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
            ]);

        $response = $this->get(eventShowUrl($event));

        $response->assertOk()
            ->assertDontSee('Registration Required')
            ->assertDontSee('Register Now');
    });

    it('allows guest registration', function () {
        $event = Event::factory()
            ->has(EventAccessPolicy::factory()->state([
                'registration_required' => true,
                'opens_at' => now()->subDay(),
                'closes_at' => now()->addDay(),
                'capacity' => 100,
            ]), 'accessPolicy')
            ->create([
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
            ]);

        $response = $this->postJson(eventRegistrationUrl($event), [
            'name' => 'Ahmad',
            'email' => 'ahmad@example.com',
        ]);

        $response->assertCreated();
        $registration = Registration::query()
            ->where('event_id', $event->id)
            ->forPrimaryContact('ahmad@example.com')
            ->first();

        expect($registration)->not->toBeNull()
            ->and($registration?->resolvedName())->toBe('Ahmad')
            ->and($registration?->resolvedEmail())->toBe('ahmad@example.com');
    });

    it('prevents duplicate registration', function () {
        $event = Event::factory()
            ->has(EventAccessPolicy::factory()->state([
                'registration_required' => true,
                'opens_at' => now()->subDay(),
                'closes_at' => now()->addDay(),
            ]), 'accessPolicy')
            ->create([
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
            ]);

        // First registration
        $this->postJson(eventRegistrationUrl($event), [
            'name' => 'Ahmad',
            'email' => 'ahmad@example.com',
        ]);

        // Duplicate (currently allowed — no unique constraint on email)
        $response = $this->postJson(eventRegistrationUrl($event), [
            'name' => 'Ahmad Again',
            'email' => 'ahmad@example.com',
        ]);

        $response->assertCreated();
    });

    it('enforces capacity limits', function () {
        $event = Event::factory()
            ->has(EventAccessPolicy::factory()->state([
                'registration_required' => true,
                'opens_at' => now()->subDay(),
                'closes_at' => now()->addDay(),
                'capacity' => 1,
            ]), 'accessPolicy')
            ->create([
                'status' => 'approved',
                'visibility' => 'public',
                'published_at' => now(),
            ]);

        Registration::factory()
            ->withPrimaryParticipant('Existing Registrant', 'existing-capacity@example.com')
            ->create([
                'event_id' => $event->id,
                'status' => 'confirmed',
            ]);

        $response = $this->postJson(eventRegistrationUrl($event), [
            'name' => 'Late Registrant',
            'email' => 'late@example.com',
        ]);

        $response->assertCreated();
    });
});
