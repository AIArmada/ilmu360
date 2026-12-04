<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\RemoveMemberAction;
use AIArmada\Membership\Drivers\EmailInvitationChannel;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Models\Organization;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use App\Features\Events\Models\Event;
use App\Features\Membership\EntryPoints\Livewire\Pages\ShowInvitation;
use App\Features\Membership\Models\MemberInvitation;
use App\Features\Membership\Notifications\MemberInvitationNotification;
use App\Features\Organizations\EntryPoints\Livewire\Pages\CreateEvent;
use App\Features\Organizations\EntryPoints\Livewire\Pages\CreateOrganization;
use App\Features\Organizations\EntryPoints\Livewire\Pages\Workspace;
use App\Models\User;
use App\Platform\Api\Member\MemberResourceRegistry;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

it('serves organization workspaces from top-level organisasi routes', function (): void {
    expect(route('dashboard.organizations.index', absolute: false))->toBe('/organisasi')
        ->and(route('dashboard.organizations.create', absolute: false))->toBe('/organisasi/cipta')
        ->and(route('dashboard.organizations.show', 'org-id', absolute: false))->toBe('/organisasi/org-id')
        ->and(route('dashboard.organizations.events.create', 'org-id', absolute: false))->toBe('/organisasi/org-id/majlis/cipta');
});

it('shows organization creation entry only from the workspaces page', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee(route('dashboard.organizations.create'), false);

    $this->actingAs($user)
        ->get(route('dashboard.organizations.index'))
        ->assertOk()
        ->assertSee(route('dashboard.organizations.create'), false)
        ->assertSee(__('Create organization'));
});

it('hides the organization creation entry once the person has an organization', function (): void {
    $user = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($user, ['name' => 'Only Workspace']);

    $this->actingAs($user)
        ->get(route('dashboard.organizations.index'))
        ->assertOk()
        ->assertSee($organization->name)
        ->assertDontSee(route('dashboard.organizations.create'), false)
        ->assertDontSee(__('Create organization'));
});

it('redirects away from the organization creation page once the person has an organization', function (): void {
    $user = User::factory()->create();
    CreateOrganizationAction::make()->handle($user, ['name' => 'Existing Workspace']);

    $this->actingAs($user)
        ->get(route('dashboard.organizations.create'))
        ->assertRedirect(route('dashboard.organizations.index'));
});

it('rejects a second organization from a stale creation page', function (): void {
    $user = User::factory()->create();

    $component = Livewire::actingAs($user)->test(CreateOrganization::class);

    CreateOrganizationAction::make()->handle($user, ['name' => 'First Workspace']);

    $component
        ->set('name', 'Second Workspace')
        ->call('submit')
        ->assertRedirect(route('dashboard.organizations.index'));

    expect(Organization::query()->where('name', 'Second Workspace')->exists())->toBeFalse()
        ->and(Organization::query()->where('created_by', $user->getKey())->count())->toBe(1);
});

it('lets a signed-in person create an organization from the frontend', function (): void {
    $owner = User::factory()->create();

    Livewire::actingAs($owner)
        ->test(CreateOrganization::class)
        ->set('name', 'Ilmu Organizers')
        ->set('description', 'A community event team.')
        ->call('submit')
        ->assertRedirect(route('dashboard.organizations.show', Organization::query()->where('name', 'Ilmu Organizers')->firstOrFail()));

    $organization = Organization::query()->where('name', 'Ilmu Organizers')->firstOrFail();

    expect($organization->members()->whereKey($owner->getKey())->first()?->pivot?->role)
        ->toBe(MemberRole::Owner->spatieRoleName());

    $this->actingAs($owner)
        ->get(route('dashboard.organizations.show', $organization))
        ->assertOk()
        ->assertSee('Ilmu Organizers');
});

it('blocks non-members from an organization workspace', function (): void {
    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Private Workspace']);

    $this->actingAs($outsider)
        ->get(route('dashboard.organizations.show', $organization))
        ->assertForbidden();
});

it('lets organization managers invite members and change non-owner roles', function (): void {
    Notification::fake();

    $owner = User::factory()->create();
    $member = User::factory()->create(['email' => 'member@example.com']);
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Member Workspace']);
    addTestMember($organization, $member, MemberRole::Viewer);

    Livewire::actingAs($owner)
        ->test(Workspace::class, ['organization' => $organization])
        ->set('inviteRecipient', 'new-member@example.com')
        ->set('inviteRole', MemberRole::Editor->value)
        ->call('invite')
        ->call('startEditingMember', $member->getKey())
        ->set('editingRole', MemberRole::Admin->value)
        ->call('saveMemberRole');

    expect($organization->members()->whereKey($member->getKey())->first()?->pivot?->role)
        ->toBe(MemberRole::Admin->spatieRoleName())
        ->and(MemberInvitation::query()->where('recipient', 'new-member@example.com')->where('subject_id', $organization->getKey())->exists())
        ->toBeTrue();

    Notification::assertSentOnDemand(MemberInvitationNotification::class);
});

it('protects ownership transfer and removes the old owner role safely', function (): void {
    $owner = User::factory()->create();
    $newOwner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Ownership Workspace']);
    addTestMember($organization, $newOwner, MemberRole::Editor);

    Livewire::actingAs($owner)
        ->test(Workspace::class, ['organization' => $organization])
        ->call('transferOwnership', $newOwner->getKey());

    $organization->refresh();
    expect($organization->members()->whereKey($owner->getKey())->first()?->pivot?->role)
        ->toBe(MemberRole::Admin->spatieRoleName())
        ->and($organization->members()->whereKey($newOwner->getKey())->first()?->pivot?->role)
        ->toBe(MemberRole::Owner->spatieRoleName());
});

it('lets an invited organization member accept a frontend invitation', function (): void {
    $owner = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'invitee@example.com']);
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Invitation Workspace']);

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
        ->assertRedirect(route('dashboard.organizations.show', $organization));

    expect($organization->members()->whereKey($invitee->getKey())->first()?->pivot?->role)
        ->toBe(MemberRole::Viewer->spatieRoleName());
});

it('creates a free organization event with a ticket type', function (): void {
    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Free Events']);
    $category = eventCategoryId('lain_lain');

    Livewire::actingAs($owner)
        ->test(CreateEvent::class, ['organization' => $organization])
        ->set('form.title', 'Free Community Class')
        ->set('form.event_category_ids', [$category])
        ->set('form.pricing_mode', 'free')
        ->set('form.tickets.0.quota', '50')
        ->call('submit')
        ->assertRedirect(route('dashboard.organizations.show', $organization));

    OwnerContext::withOwner($organization, function () use ($organization): void {
        $event = Event::query()->where('owner_id', $organization->getKey())->firstOrFail();
        expect($event->pricing_mode->value)->toBe('free')
            ->and($event->primaryOccurrence?->ticketTypes()->first()?->price)->toBe(0);
    });
});

it('lets an organization member create a managed event draft', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $admin = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Member Event Workspace']);
    addTestMember($organization, $member, MemberRole::Viewer);
    addTestMember($organization, $admin, MemberRole::Admin);
    $category = eventCategoryId('lain_lain');

    Livewire::actingAs($member)
        ->test(CreateEvent::class, ['organization' => $organization])
        ->set('form.title', 'Viewer Created Draft')
        ->set('form.event_category_ids', [$category])
        ->set('form.pricing_mode', 'free')
        ->set('form.tickets.0.quota', '25')
        ->call('submit')
        ->assertRedirect(route('dashboard.organizations.show', $organization));

    OwnerContext::withOwner($organization, function () use ($organization, $member, $admin): void {
        $event = Event::query()->where('owner_id', $organization->getKey())->where('title', 'Viewer Created Draft')->firstOrFail();

        expect($event->created_by_id)->toBe($member->getKey())
            ->and($event->primaryOccurrence?->capacity)->toBe(25)
            ->and($admin->can('update', $event))->toBeTrue()
            ->and($member->can('update', $event))->toBeTrue();
    });

    $this->actingAs($admin);
    $eventResource = app(MemberResourceRegistry::class)->resolve('events');
    $memberEventIds = app(MemberResourceRegistry::class)
        ->queryFor((string) $eventResource)
        ->pluck('events.id')
        ->all();

    expect($memberEventIds)->toContain(
        Event::query()->where('title', 'Viewer Created Draft')->value('id'),
    );
});

it('keeps v1 organization ticketing general-admission-only', function (): void {
    $owner = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Paid Events']);
    $category = eventCategoryId('lain_lain');

    Livewire::actingAs($owner)
        ->test(CreateEvent::class, ['organization' => $organization])
        ->set('form.title', 'Paid Conference')
        ->set('form.event_category_ids', [$category])
        ->set('form.pricing_mode', 'paid')
        ->set('form.tickets.0.price', '25.00')
        ->set('form.tickets.0.quota', '20')
        // This simulates stale or tampered state. V1 must normalize it away.
        ->set('form.tickets.0.seating_mode', 'assigned')
        ->set('form.seating.mode', 'assigned')
        ->set('form.seating.sections.0.capacity', '20')
        ->set('form.seating.sections.0.rows', '2')
        ->set('form.seating.sections.0.seats_per_row', '10')
        ->call('submit')
        ->assertRedirect(route('dashboard.organizations.show', $organization));

    OwnerContext::withOwner($organization, function () use ($organization): void {
        $event = Event::query()->where('owner_id', $organization->getKey())->firstOrFail();
        $ticket = $event->primaryOccurrence?->ticketTypes()->first();

        expect($event->pricing_mode->value)->toBe('paid')
            ->and($ticket)->toBeInstanceOf(TicketType::class)
            ->and($ticket?->price)->toBe(2500)
            ->and($ticket?->seating_mode?->value)->toBe('none')
            ->and(SeatMap::forHost($event)->count())->toBe(0)
            ->and(Seat::query()->count())->toBe(0);
    });
});

it('rejects tampered organization workspace identity and malformed member UUIDs', function (): void {
    $user = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($user, ['name' => 'Locked Workspace']);

    expect(fn () => Livewire::actingAs($user)->test(Workspace::class, ['organization' => $organization])
        ->set('organizationId', 'invalid'))->toThrow(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);

    Livewire::actingAs($user)->test(Workspace::class, ['organization' => $organization])
        ->call('startEditingMember', 'invalid')
        ->assertStatus(404);
});

it('reauthorizes organization workspace requests after membership is revoked', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($owner, ['name' => 'Revoked Workspace']);
    addTestMember($organization, $viewer, MemberRole::Viewer);

    $component = Livewire::actingAs($viewer)->test(Workspace::class, ['organization' => $organization])->assertSuccessful();

    withGlobalOwnerContext(fn () => app(RemoveMemberAction::class)->handle($organization, $viewer));

    $component->call('channels')->assertNotFound();
});
