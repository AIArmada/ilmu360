<?php

declare(strict_types=1);

use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\EventChangePublisher;
use App\Features\Events\Contracts\EventChangeNoticeNotifier;
use App\Features\Events\EntryPoints\Jobs\DispatchEventChangeNoticeJob;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeNoticeDelivery;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ScopedMemberRolesSeeder;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    config(['events.features.owner.enabled' => false]);
});

function outboxRecoveryAdmin(): User
{
    test()->seed(RoleSeeder::class);
    test()->seed(PermissionSeeder::class);
    test()->seed(ScopedMemberRolesSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $admin = User::factory()->create();
    $admin->assignRole('super_admin');

    return $admin;
}

function outboxRecoveryEvent(): Event
{
    return Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(5),
        'ends_at' => now()->addDays(5)->addHour(),
    ]);
}

it('recovers a stale final-attempt dispatch and marks it terminally failed', function (): void {
    $admin = outboxRecoveryAdmin();
    $event = outboxRecoveryEvent();
    $announcementId = app(EventChangePublisher::class)->publish(
        eventId: (string) $event->getKey(),
        actorId: (string) $admin->getKey(),
        type: EventChangeType::Other,
        publicMessage: 'Stale final attempt notice.',
        notify: false,
    );

    $delivery = EventChangeNoticeDelivery::query()->create([
        'announcement_id' => $announcementId,
        'event_id' => (string) $event->getKey(),
        'owner_type' => null,
        'owner_id' => null,
        'kind' => EventChangeNoticeDelivery::KIND_ANNOUNCEMENT,
        'status' => EventChangeNoticeDelivery::STATUS_DISPATCHING,
        'attempts' => DispatchEventChangeNoticeJob::maxAttempts(),
        'available_at' => now()->subMinute(),
        'dispatched_at' => now()->subMinutes(DispatchEventChangeNoticeJob::staleMinutes() + 1),
    ]);

    $this->artisan('events:dispatch-change-notices')
        ->expectsOutput('Dispatched 1 event change notice delivery(s).')
        ->assertExitCode(0);

    $delivery->refresh();

    expect($delivery->status)->toBe(EventChangeNoticeDelivery::STATUS_FAILED)
        ->and($delivery->last_error)->not->toBeNull()
        ->and($delivery->attempts)->toBe(DispatchEventChangeNoticeJob::maxAttempts());

    $this->artisan('events:dispatch-change-notices')
        ->expectsOutput('Dispatched 0 event change notice delivery(s).')
        ->assertExitCode(0);
});

it('redispatches a stale dispatch below the retry limit and delivers it', function (): void {
    $admin = outboxRecoveryAdmin();
    $event = outboxRecoveryEvent();
    $announcementId = app(EventChangePublisher::class)->publish(
        eventId: (string) $event->getKey(),
        actorId: (string) $admin->getKey(),
        type: EventChangeType::Other,
        publicMessage: 'Retryable stale notice.',
        notify: false,
    );

    $delivery = EventChangeNoticeDelivery::query()->create([
        'announcement_id' => $announcementId,
        'event_id' => (string) $event->getKey(),
        'owner_type' => null,
        'owner_id' => null,
        'kind' => EventChangeNoticeDelivery::KIND_ANNOUNCEMENT,
        'status' => EventChangeNoticeDelivery::STATUS_DISPATCHING,
        'attempts' => 1,
        'available_at' => now()->subMinute(),
        'dispatched_at' => now()->subMinutes(DispatchEventChangeNoticeJob::staleMinutes() + 1),
    ]);

    $this->mock(EventChangeNoticeNotifier::class, function ($mock) use ($announcementId): void {
        $mock->shouldReceive('notify')->once()->with($announcementId);
    });

    $this->artisan('events:dispatch-change-notices')
        ->expectsOutput('Dispatched 1 event change notice delivery(s).')
        ->assertExitCode(0);

    $delivery->refresh();

    expect($delivery->status)->toBe(EventChangeNoticeDelivery::STATUS_DELIVERED)
        ->and($delivery->attempts)->toBe(2)
        ->and($delivery->last_error)->toBeNull();
});

it('leaves active dispatching and terminal failed deliveries untouched', function (): void {
    $admin = outboxRecoveryAdmin();
    $event = outboxRecoveryEvent();
    $announcementId = app(EventChangePublisher::class)->publish(
        eventId: (string) $event->getKey(),
        actorId: (string) $admin->getKey(),
        type: EventChangeType::Other,
        publicMessage: 'Active dispatch notice.',
        notify: false,
    );

    $active = EventChangeNoticeDelivery::query()->create([
        'announcement_id' => $announcementId,
        'event_id' => (string) $event->getKey(),
        'owner_type' => null,
        'owner_id' => null,
        'kind' => EventChangeNoticeDelivery::KIND_ANNOUNCEMENT,
        'status' => EventChangeNoticeDelivery::STATUS_DISPATCHING,
        'attempts' => 1,
        'available_at' => now()->subMinute(),
        'dispatched_at' => now()->subMinute(),
    ]);

    $secondEvent = outboxRecoveryEvent();
    $secondAnnouncementId = app(EventChangePublisher::class)->publish(
        eventId: (string) $secondEvent->getKey(),
        actorId: (string) $admin->getKey(),
        type: EventChangeType::Other,
        publicMessage: 'Terminal notice.',
        notify: false,
    );

    $terminal = EventChangeNoticeDelivery::query()->create([
        'announcement_id' => $secondAnnouncementId,
        'event_id' => (string) $secondEvent->getKey(),
        'owner_type' => null,
        'owner_id' => null,
        'kind' => EventChangeNoticeDelivery::KIND_ANNOUNCEMENT,
        'status' => EventChangeNoticeDelivery::STATUS_FAILED,
        'attempts' => DispatchEventChangeNoticeJob::maxAttempts(),
        'available_at' => now()->subMinute(),
        'dispatched_at' => now()->subMinutes(DispatchEventChangeNoticeJob::staleMinutes() + 1),
    ]);

    $this->artisan('events:dispatch-change-notices')
        ->expectsOutput('Dispatched 0 event change notice delivery(s).')
        ->assertExitCode(0);

    expect($active->fresh()->status)->toBe(EventChangeNoticeDelivery::STATUS_DISPATCHING)
        ->and($active->fresh()->attempts)->toBe(1)
        ->and($terminal->fresh()->status)->toBe(EventChangeNoticeDelivery::STATUS_FAILED)
        ->and($terminal->fresh()->attempts)->toBe(DispatchEventChangeNoticeJob::maxAttempts());
});
