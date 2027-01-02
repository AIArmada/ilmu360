<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Drivers\EmailInvitationChannel;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use App\Features\Events\Models\Event;
use App\Features\Membership\EntryPoints\Livewire\Pages\ShowInvitation;
use App\Features\Membership\Models\MemberInvitation;
use App\Features\Organizations\Api\OrganizationAccess;
use App\Features\Organizations\Api\OrganizationCommands;
use App\Features\Organizations\Api\OrganizationEventCreator;
use App\Features\Organizations\EntryPoints\Filament\Urus\Pages\OrganizationWorkspace;
use App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations\OrganizationResource;
use App\Models\User;
use Livewire\Livewire;

it('removes legacy frontend organization management routes', function (): void {
    foreach ([
        'dashboard.organizations.index',
        'dashboard.organizations.create',
        'dashboard.organizations.show',
        'dashboard.organizations.events.create',
    ] as $routeName) {
        expect(Route::has($routeName))->toBeFalse();
    }

    $this->get('/organisasi')->assertNotFound();
    $this->get('/organisasi/cipta')->assertNotFound();
});

it('shows organizations to their members inside the urus panel only', function (): void {
    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Ilmu Organizers']);
    $tenant = activateUrusTenant($organization);

    $url = OrganizationResource::getUrl('index', panel: 'urus', tenant: $tenant);

    $this->actingAs($owner)
        ->get($url)
        ->assertSuccessful()
        ->assertSee('Ilmu Organizers');

    $this->actingAs($outsider)
        ->get($url)
        ->assertForbidden();

    $this->actingAs($outsider)
        ->get(OrganizationResource::getUrl('view', ['record' => $organization], panel: 'urus', tenant: $tenant))
        ->assertForbidden();
});

it('serves the public organization profile for public organizations', function (): void {
    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Public Org']);
    app(OrganizationCommands::class)->makePublic((string) $organization->getKey(), (string) $owner->getKey());

    $this->get(route('organizations.show', $organization->fresh()))
        ->assertSuccessful()
        ->assertSee('Public Org');
});

it('lets an invited organization member accept the invitation and land in urus', function (): void {
    $owner = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'invitee@example.com']);
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Invitation Workspace']);
    $tenant = urusTenantForSubject($organization);

    $rawToken = 'organization-invitation-token';
    $invitation = new MemberInvitation;
    $invitation->fill([
        'subject_type' => 'organization',
        'subject_id' => $organization->getKey(),
        'channel' => EmailInvitationChannel::CHANNEL,
        'recipient' => $invitee->email,
        'role' => MemberRole::Viewer->spatieRoleName(),
        'invited_by' => $owner->getKey(),
    ]);
    $invitation->issue($rawToken)->save();

    Livewire::actingAs($invitee)
        ->test(ShowInvitation::class, ['token' => $rawToken])
        ->call('accept')
        ->assertRedirect(OrganizationResource::getUrl('view', ['record' => $organization->getKey()], panel: 'urus', tenant: $tenant));

    expect($organization->members()->whereKey($invitee->getKey())->first()?->pivot?->role)
        ->toBe(MemberRole::Viewer->spatieRoleName());
});

it('lets organization owners create events through the canonical organization event creator', function (): void {
    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Event Organization']);
    $category = eventCategoryId('lain_lain');

    expect(app(OrganizationAccess::class)->canCreateEvent((string) $owner->getKey(), (string) $organization->getKey()))->toBeTrue();

    $eventId = app(OrganizationEventCreator::class)->create(
        (string) $owner->getKey(),
        (string) $organization->getKey(),
        [
            'title' => 'Free Community Class',
            'description' => 'Created for the organization.',
            'timezone' => 'Asia/Kuala_Lumpur',
            'starts_at' => now('Asia/Kuala_Lumpur')->addDays(5)->setTime(20, 0)->toIso8601String(),
            'ends_at' => now('Asia/Kuala_Lumpur')->addDays(5)->setTime(22, 0)->toIso8601String(),
            'delivery_mode' => 'in_person',
            'visibility' => 'public',
            'registration_mode' => 'required',
            'pricing_mode' => 'free',
            'check_in_enabled' => true,
            'participant_identity' => 'none',
            'refunds_enabled' => false,
            'event_category_ids' => [$category],
            'tickets' => [[
                'name' => 'General admission',
                'code' => 'GENERAL',
                'price' => '0.00',
                'quota' => 50,
                'max_quantity' => 1,
                'seating_mode' => 'none',
            ]],
            'seating' => [
                'mode' => 'general_admission',
                'map_name' => 'Main seating map',
                'sections' => [[
                    'name' => 'Main hall',
                    'code' => 'MAIN',
                    'capacity' => '100',
                    'rows' => '10',
                    'seats_per_row' => '10',
                    'color' => '#0f766e',
                ]],
            ],
        ],
    );

    OwnerContext::withOwner($organization, function () use ($organization, $eventId): void {
        $event = Event::query()->withoutOwnerScope()->findOrFail($eventId);

        expect($event->owner_type)->toBe($organization->getMorphClass())
            ->and($event->owner_id)->toBe((string) $organization->getKey())
            ->and($event->title)->toBe('Free Community Class')
            ->and($event->pricing_mode?->value)->toBe('free')
            ->and($event->primaryOccurrence?->ticketTypes()->first()?->price)->toBe(0);
    });
});

it('serves the scoped organization workspace page only to members', function (): void {
    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Workspace Organization']);
    activateUrusTenant($organization);

    Livewire::actingAs($owner)
        ->test(OrganizationWorkspace::class)
        ->assertSuccessful();

    Livewire::actingAs($outsider)
        ->test(OrganizationWorkspace::class)
        ->assertNotFound();
});

it('denies organization event creation to non-members and viewers', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $outsider = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Locked Org']);
    addTestMember($organization, $viewer, MemberRole::Viewer);

    expect(app(OrganizationAccess::class)->canCreateEvent((string) $outsider->getKey(), (string) $organization->getKey()))->toBeFalse()
        ->and(app(OrganizationAccess::class)->canCreateEvent((string) $viewer->getKey(), (string) $organization->getKey()))->toBeFalse();
});
