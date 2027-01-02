<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Models\Organization;
use App\Features\Events\Actions\Changes\CreateReplacementDraftAction;
use App\Features\Events\Actions\Changes\FinalizeEventReplacementAction;
use App\Features\Events\Api\Data\EventChangeConfirmation;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\EntryPoints\Filament\Resources\Events\Pages\EditEvent;
use App\Features\Events\Exceptions\EventChangeReviewRequiredException;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Events\Models\EventChangeNoticeDelivery;
use App\Features\Events\Models\EventReplacementDraft;
use App\Features\Events\Services\EventChangeCoordinator;
use App\Features\Institutions\Models\Institution;
use App\Features\Organizations\EntryPoints\Filament\Urus\Pages\OrganizationWorkspace;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ScopedMemberRolesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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

it('disables replacement workflows inside direct event workspaces', function (): void {
    $actor = User::factory()->create();
    $source = eventChangeReviewEvent(['title' => 'Direct Event Replacement Source']);
    $candidate = eventChangeReviewEvent(['title' => 'Direct Event Replacement Candidate']);
    addTestMember($source, $actor, MemberRole::Owner);
    addTestMember($candidate, $actor, MemberRole::Owner);

    activateUrusTenant($source);
    $this->actingAs($actor);

    expect(fn () => app(CreateReplacementDraftAction::class)->handle($source, $actor))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(FinalizeEventReplacementAction::class)->handle($source, $candidate, $actor))
        ->toThrow(ValidationException::class)
        ->and(EventReplacementDraft::query()->count())->toBe(0);

    Livewire::actingAs($actor)
        ->test(EditEvent::class, ['record' => $source->getRouteKey()])
        ->assertActionHidden('createReplacement')
        ->assertActionHidden('linkReplacement')
        ->assertActionVisible('postpone');
});

it('creates organization events using the event timezone without double conversion', function (string $viewerTimezone): void {
    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Timezone Org '.$viewerTimezone]);
    $title = 'Organization Timezone Event '.$viewerTimezone;
    $date = now('Asia/Kuala_Lumpur')->addDays(5)->toDateString();

    activateUrusTenant($organization);
    FilamentTimezone::set($viewerTimezone);
    $this->actingAs($owner);

    try {
        Livewire::actingAs($owner)
            ->test(OrganizationWorkspace::class)
            ->callAction(TestAction::make('createOrganizationEvent')->table(), data: [
                'title' => $title,
                'description' => 'Timezone regression event.',
                'timezone' => 'Asia/Kuala_Lumpur',
                'starts_at' => $date.' 20:00',
                'ends_at' => $date.' 22:00',
                'delivery_mode' => 'in_person',
                'visibility' => 'public',
                'registration_mode' => 'required',
                'pricing_mode' => 'free',
                'price' => 0,
                'event_category_ids' => [eventCategoryId('lain_lain')],
            ])
            ->assertHasNoActionErrors();
    } finally {
        FilamentTimezone::set();
    }

    $event = OwnerContext::withOwner(
        $organization,
        fn (): Event => Event::query()->withoutOwnerScope()->where('title', $title)->sole(),
    );
    $occurrence = $event->primaryOccurrence()->first();

    expect($occurrence)->not->toBeNull()
        ->and($occurrence?->starts_at?->utc()->toDateTimeString())
        ->toBe(CarbonImmutable::parse($date.' 20:00', 'Asia/Kuala_Lumpur')->utc()->toDateTimeString())
        ->and($occurrence?->ends_at?->utc()->toDateTimeString())
        ->toBe(CarbonImmutable::parse($date.' 22:00', 'Asia/Kuala_Lumpur')->utc()->toDateTimeString());
})->with([
    'Asia/Kuala_Lumpur',
    'America/New_York',
]);

it('rejects invalid event timezone input without a datetime cast failure', function (): void {
    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Invalid Timezone Org']);
    $title = 'Invalid Timezone Organization Event';
    $date = now('Asia/Kuala_Lumpur')->addDays(5)->toDateString();

    activateUrusTenant($organization);
    $this->actingAs($owner);

    Livewire::actingAs($owner)
        ->test(OrganizationWorkspace::class)
        ->callAction(TestAction::make('createOrganizationEvent')->table(), data: [
            'title' => $title,
            'description' => 'Invalid timezone regression event.',
            'timezone' => 'Asia/Kuala_',
            'starts_at' => $date.' 20:00',
            'ends_at' => $date.' 22:00',
            'delivery_mode' => 'in_person',
            'visibility' => 'public',
            'registration_mode' => 'required',
            'pricing_mode' => 'free',
            'price' => 0,
            'event_category_ids' => [eventCategoryId('lain_lain')],
        ])
        ->assertHasActionErrors(['timezone']);

    expect(OwnerContext::withOwner(
        $organization,
        fn (): bool => Event::query()->withoutOwnerScope()->where('title', $title)->exists(),
    ))->toBeFalse();
});

it('sorts organization workspace events using the same occurrence selection as displayed dates', function (): void {
    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Sorted Organization Workspace']);

    $createEvent = static function (string $title, CarbonImmutable $startsAt) use ($organization): Event {
        return Event::factory()->create([
            'title' => $title,
            'status' => 'approved',
            'visibility' => 'public',
            'published_at' => now()->subDay(),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addHour(),
            'owner_type' => $organization->getMorphClass(),
            'owner_id' => (string) $organization->getKey(),
        ]);
    };

    $withPast = $createEvent('Ten Day Organization Event', now()->addDays(10)->toImmutable());
    EventOccurrence::factory()->create([
        'event_id' => (string) $withPast->getKey(),
        'status' => 'scheduled',
        'visibility' => 'public',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->subDay()->addHour(),
    ]);
    $oneDay = $createEvent('One Day Organization Event', now()->addDays(1)->toImmutable());
    $withHiddenDraft = $createEvent('Fifteen Day Organization Event', now()->addDays(15)->toImmutable());
    EventOccurrence::factory()->create([
        'event_id' => (string) $withHiddenDraft->getKey(),
        'status' => 'draft',
        'visibility' => 'public',
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->subDays(2)->addHour(),
    ]);
    $groupedPast = Event::factory()->create([
        'title' => 'Grouped Past Only Organization Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'owner_type' => $organization->getMorphClass(),
        'owner_id' => (string) $organization->getKey(),
        'metadata' => ['public_submission_group' => ['key' => 'grouped-past-only']],
        'starts_at' => now()->subDays(5)->toImmutable(),
        'ends_at' => now()->subDays(5)->addHour()->toImmutable(),
    ]);

    expect($groupedPast->fresh()->starts_at)->toBeNull();

    activateUrusTenant($organization);
    $this->actingAs($owner);

    $component = Livewire::actingAs($owner)
        ->test(OrganizationWorkspace::class)
        ->sortTable('starts_at', 'asc')
        ->assertCanSeeTableRecords([$oneDay, $withPast, $withHiddenDraft, $groupedPast], inOrder: true);

    $component
        ->sortTable('starts_at', 'desc')
        ->assertCanSeeTableRecords([$groupedPast, $withHiddenDraft, $withPast, $oneDay], inOrder: true);
});
