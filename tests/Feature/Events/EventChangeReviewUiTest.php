<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Models\Organization;
use App\Features\Events\Api\Data\EventChangeConfirmation;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\EntryPoints\Filament\Resources\Events\Pages\EditEvent;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Models\EventChangeNoticeDelivery;
use App\Features\Events\Services\EventChangeCoordinator;
use App\Features\Institutions\Models\Institution;
use App\Features\Organizations\EntryPoints\Filament\Urus\Pages\OrganizationWorkspace;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ScopedMemberRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    config(['events.features.owner.enabled' => false]);
});

function eventChangeReviewAdmin(): User
{
    test()->seed(RoleSeeder::class);
    test()->seed(PermissionSeeder::class);
    test()->seed(ScopedMemberRolesSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $admin = User::factory()->create();
    $admin->assignRole('super_admin');

    return $admin;
}

function eventChangeReviewEvent(array $attributes = []): Event
{
    $event = Event::factory()->create(array_replace([
        'status' => 'approved',
        'published_at' => now()->subDay(),
        'visibility' => 'public',
        'starts_at' => now()->addDays(8),
        'ends_at' => now()->addDays(8)->addHours(2),
        'timezone' => 'Asia/Kuala_Lumpur',
        'timing_mode' => TimingMode::Absolute->value,
        'prayer_reference' => null,
        'prayer_offset' => null,
    ], $attributes));

    $event->setPrimaryOrganizer(Institution::factory()->create());

    return $event->fresh();
}

it('opens the event change review modal, allows cancellation, and saves a confirmed change', function (): void {
    Filament::setCurrentPanel('admin');
    $admin = eventChangeReviewAdmin();
    $event = eventChangeReviewEvent(['title' => 'Original Protected Title']);

    OwnerContext::withOwner(null, function () use ($admin, $event): void {
        $component = Livewire::actingAs($admin)
            ->test(EditEvent::class, ['record' => $event->getRouteKey()])
            ->fillForm(['title' => 'Reviewed New Title'])
            ->call('save')
            ->assertActionMounted('confirmEventChange');

        expect($event->fresh()->title)->toBe('Original Protected Title');

        $component->unmountAction()->assertActionNotMounted('confirmEventChange');
        expect($event->fresh()->title)->toBe('Original Protected Title');

        Livewire::actingAs($admin)
            ->test(EditEvent::class, ['record' => $event->getRouteKey()])
            ->fillForm(['title' => 'Reviewed New Title'])
            ->call('save')
            ->assertActionMounted('confirmEventChange')
            ->setActionData(['public_message' => 'Title corrected.'])
            ->callMountedAction()
            ->assertRedirect();
    });

    expect($event->fresh()->title)->toBe('Reviewed New Title')
        ->and(EventChangeAnnouncement::query()->where('event_id', (string) $event->getKey())->sole()->message)->toBe('Title corrected.');
});

it('rejects a stale reviewed diff when the event changes before confirmation', function (): void {
    Filament::setCurrentPanel('admin');
    $admin = eventChangeReviewAdmin();
    $event = eventChangeReviewEvent(['title' => 'Original Stale Title']);

    OwnerContext::withOwner(null, function () use ($admin, $event): void {
        $component = Livewire::actingAs($admin)
            ->test(EditEvent::class, ['record' => $event->getRouteKey()])
            ->fillForm(['title' => 'Reviewed Stale Title'])
            ->call('save')
            ->assertActionMounted('confirmEventChange');

        DB::table('events')->where('id', $event->getKey())->update(['title' => 'Concurrent External Title']);

        $component
            ->setActionData(['public_message' => 'Stale notice.'])
            ->callMountedAction()
            ->assertNotified(__('Change review required'));
    });

    expect($event->fresh()->title)->toBe('Concurrent External Title')
        ->and(EventChangeAnnouncement::query()->where('event_id', (string) $event->getKey())->exists())->toBeFalse();
});

it('requires review in the organization workspace for consequential quick edits', function (): void {
    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Workspace Review Org']);
    $event = eventChangeReviewEvent([
        'title' => 'Organization Protected Event',
        'owner_type' => (new Organization)->getMorphClass(),
        'owner_id' => (string) $organization->getKey(),
    ]);

    activateUrusTenant($organization);

    Livewire::actingAs($owner)
        ->test(OrganizationWorkspace::class)
        ->callTableAction('edit', $event, data: [
            'title' => 'Organization Renamed Event',
            'description' => 'Changed description',
        ])
        ->assertNotified(__('Change review required'));

    expect($event->fresh()->title)->toBe('Organization Protected Event')
        ->and(EventChangeAnnouncement::query()->where('event_id', (string) $event->getKey())->exists())->toBeFalse();
});

it('allows a non-consequential organization quick edit without requiring review', function (): void {
    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Workspace Description Org']);
    $event = eventChangeReviewEvent([
        'title' => 'Organization Description Event',
        'description' => 'Original description',
        'owner_type' => (new Organization)->getMorphClass(),
        'owner_id' => (string) $organization->getKey(),
    ]);

    activateUrusTenant($organization);

    Livewire::actingAs($owner)
        ->test(OrganizationWorkspace::class)
        ->callTableAction('edit', $event, data: [
            'title' => 'Organization Description Event',
            'description' => 'Updated description',
        ])
        ->assertNotified(__('Event updated'));

    expect($event->fresh()->description)->toBe('Updated description');
});

it('rejects a stale preview when the event changes before applyContribution locks it', function (): void {
    $admin = eventChangeReviewAdmin();
    $event = eventChangeReviewEvent(['title' => 'Original Lock Title']);
    $coordinator = app(EventChangeCoordinator::class);
    $preview = $coordinator->preview($event, ['title' => 'Reviewed Lock Title']);

    DB::table('events')->where('id', $event->getKey())->update(['title' => 'Concurrent Lock Title']);

    expect(fn () => $coordinator->applyContribution(
        $event,
        ['title' => 'Reviewed Lock Title'],
        $admin,
        new EventChangeConfirmation(
            confirmed: true,
            notify: false,
            resolution: 'same_event',
            reviewedDiff: $preview->diff,
        ),
    ))->toThrow(EventChangeReviewRequiredException::class)
        ->and($event->fresh()->title)->toBe('Concurrent Lock Title')
        ->and(EventChangeAnnouncement::query()->where('event_id', (string) $event->getKey())->exists())->toBeFalse();
});

it('rolls back event updates, announcements, and outbox rows when notice persistence fails', function (): void {
    $admin = eventChangeReviewAdmin();
    $event = eventChangeReviewEvent(['title' => 'Atomic Change Original']);

    EventChangeNoticeDelivery::creating(static function (): void {
        throw new RuntimeException('notice persistence failed');
    });

    try {
        expect(fn () => app(EventChangeCoordinator::class)->applyContribution(
            $event,
            ['title' => 'Atomic Change New'],
            $admin,
            new EventChangeConfirmation(confirmed: true, notify: true, resolution: 'same_event'),
        ))->toThrow(RuntimeException::class, 'notice persistence failed');
    } finally {
        EventChangeNoticeDelivery::flushEventListeners();
    }

    expect($event->fresh()->title)->toBe('Atomic Change Original')
        ->and(EventChangeAnnouncement::query()->where('event_id', (string) $event->getKey())->exists())->toBeFalse()
        ->and(EventChangeNoticeDelivery::query()->where('event_id', (string) $event->getKey())->exists())->toBeFalse();
});
