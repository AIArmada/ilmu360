<?php

declare(strict_types=1);

use AIArmada\Events\Data\EventRegistrationQuestionStatus;
use AIArmada\Events\Features\Registrations\Actions\ArchiveEventRegistrationQuestionAction;
use AIArmada\Events\Features\Registrations\Actions\CreateEventRegistrationQuestionAction;
use AIArmada\Events\Features\Registrations\Actions\UpdateEventRegistrationQuestionAction;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationQuestion;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Models\Event;
use App\Models\User;

it('authors and archives event registration questions through the canonical actions', function (): void {
    $organizer = User::factory()->create();

    $event = Event::factory()->create([
        'title' => 'Questions Workspace Event',
        'status' => 'draft',
        'starts_at' => now()->addDays(4),
        'ends_at' => now()->addDays(4)->addHours(2),
        'timing_mode' => TimingMode::Absolute->value,
        'prayer_reference' => null,
        'prayer_offset' => null,
        'created_by_type' => $organizer->getMorphClass(),
        'created_by_id' => $organizer->getKey(),
    ]);
    $occurrence = $event->occurrences()->create([
        'title' => 'Main date',
        'slug' => 'main-date',
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHours(2),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'scheduled',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
    ]);
    $session = $occurrence->sessions()->create([
        'event_id' => $event->getKey(),
        'title' => 'Opening session',
        'slug' => 'opening-session',
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'scheduled',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
    ]);

    $create = app(CreateEventRegistrationQuestionAction::class);

    $eventQuestionId = $create->handle('event', (string) $event->getKey(), [
        'question' => 'Dietary requirements',
        'type' => 'select',
        'options' => ['Halal', 'Vegetarian'],
        'is_required' => true,
    ]);

    $eventQuestion = EventRegistrationQuestion::query()->findOrFail($eventQuestionId);

    expect($eventQuestion->field_key)->toBe('dietary_requirements')
        ->and($eventQuestion->options)->toBe(['Halal', 'Vegetarian'])
        ->and($eventQuestion->is_required)->toBeTrue();

    $sessionQuestionId = $create->handle('session', (string) $session->getKey(), [
        'question' => 'Accessibility needs',
        'type' => 'text',
    ]);

    expect(EventRegistrationQuestion::query()
        ->whereKey($sessionQuestionId)
        ->where('event_id', $event->getKey())
        ->where('event_occurrence_id', $occurrence->getKey())
        ->where('event_session_id', $session->getKey())
        ->exists())->toBeTrue();

    app(UpdateEventRegistrationQuestionAction::class)->handle($eventQuestionId, [
        'question' => 'Dietary or meal requirements',
    ]);

    app(ArchiveEventRegistrationQuestionAction::class)->handle($eventQuestionId);

    expect($eventQuestion->fresh()->status)->toBe(EventRegistrationQuestionStatus::Archived)
        ->and($eventQuestion->fresh()->archived_at)->not->toBeNull();
});

it('removes the legacy registration questions frontend route', function (): void {
    $organizer = User::factory()->create();
    $event = Event::factory()->create([
        'title' => 'Question Route Event',
        'status' => 'draft',
        'created_by_type' => $organizer->getMorphClass(),
        'created_by_id' => $organizer->getKey(),
    ]);

    expect(Route::has('dashboard.events.registration-questions'))->toBeFalse();

    $this->actingAs($organizer)
        ->get('/dashboard/majlis/'.$event->getKey().'/pendaftaran')
        ->assertNotFound();
});
