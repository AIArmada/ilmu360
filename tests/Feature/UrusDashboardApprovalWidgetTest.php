<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\EntryPoints\Filament\Widgets\PendingApprovalEventsWidget;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Models\User;
use App\Platform\Admin\EntryPoints\Filament\Pages\UrusDashboard;
use Livewire\Livewire;

it('shows only pending public-submitted events from the selected workspace on the dashboard widget', function () {
    $user = User::factory()->create();
    $memberInstitution = Institution::factory()->create();
    $memberPerson = Person::factory()->create();
    $outsidePerson = Person::factory()->create();
    $outsideInstitution = Institution::factory()->create();

    addTestMember($memberInstitution, $user, MemberRole::Owner);
    addTestMember($memberPerson, $user, MemberRole::Owner);

    $institutionEvent = Event::factory()->create([
        'title' => 'Institution Pending Approval',
        'status' => 'pending',
    ]);
    OwnerContext::withOwner(null, fn () => $institutionEvent->setPrimaryOrganizer($memberInstitution));

    $personEvent = Event::factory()->create([
        'title' => 'Person Pending Approval',
        'status' => 'pending',
    ]);
    OwnerContext::withOwner(null, fn () => $personEvent->setPrimaryOrganizer($memberPerson));

    $institutionLinkedPersonEvent = Event::factory()->for($memberInstitution)->create([
        'title' => 'Institution Linked Person Pending Approval',
        'status' => 'pending',
    ]);
    OwnerContext::withOwner(null, fn () => $institutionLinkedPersonEvent->setPrimaryOrganizer($outsidePerson));

    $outsideEvent = Event::factory()->create([
        'title' => 'Outside Pending Approval',
        'status' => 'pending',
    ]);
    OwnerContext::withOwner(null, fn () => $outsideEvent->setPrimaryOrganizer($outsideInstitution));

    $draftEvent = Event::factory()->create([
        'title' => 'Draft Institution Event',
        'status' => 'draft',
    ]);
    OwnerContext::withOwner(null, fn () => $draftEvent->setPrimaryOrganizer($memberInstitution));

    $pendingWithoutSubmission = Event::factory()->create([
        'title' => 'Pending Without Submission',
        'status' => 'pending',
    ]);
    OwnerContext::withOwner(null, fn () => $pendingWithoutSubmission->setPrimaryOrganizer($memberInstitution));

    EventSubmission::factory()->for($institutionEvent)->create();
    EventSubmission::factory()->for($personEvent)->create();
    EventSubmission::factory()->for($institutionLinkedPersonEvent)->create();
    EventSubmission::factory()->for($outsideEvent)->create();
    EventSubmission::factory()->for($draftEvent)->create();

    activateUrusTenant($memberInstitution);

    OwnerContext::withOwner(null, fn () => Livewire::actingAs($user)
        ->test(PendingApprovalEventsWidget::class)
        ->assertCountTableRecords(2)
        ->assertCanSeeTableRecords([$institutionEvent, $institutionLinkedPersonEvent])
        ->assertCanNotSeeTableRecords([$personEvent, $outsideEvent, $draftEvent, $pendingWithoutSubmission]));

    activateUrusTenant($memberPerson);

    OwnerContext::withOwner(null, fn () => Livewire::actingAs($user)
        ->test(PendingApprovalEventsWidget::class)
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$personEvent])
        ->assertCanNotSeeTableRecords([$institutionEvent, $institutionLinkedPersonEvent, $outsideEvent]));
});

it('renders the dashboard with the pending approval queue for the selected workspace', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();

    addTestMember($institution, $user, MemberRole::Owner);

    $event = Event::factory()->create([
        'title' => 'Dashboard Approval Event',
        'status' => 'pending',
    ]);
    OwnerContext::withOwner(null, fn () => $event->setPrimaryOrganizer($institution));

    EventSubmission::factory()->for($event)->create();

    $tenant = activateUrusTenant($institution);

    OwnerContext::withOwner(null, fn () => $this->actingAs($user)
        ->get(UrusDashboard::getUrl(panel: 'urus', tenant: $tenant))
        ->assertSuccessful()
        ->assertSee('Events Needing Approval')
        ->assertSee('Dashboard Approval Event'));
});

it('links submitter phone numbers to whatsapp in the approval widget', function () {
    $user = User::factory()->create();
    $submitter = User::factory()->create([
        'phone' => '60123456789',
    ]);
    $institution = Institution::factory()->create();

    addTestMember($institution, $user, MemberRole::Owner);

    $event = Event::factory()->create([
        'title' => 'Widget WhatsApp Contact Event',
        'status' => 'pending',
    ]);
    OwnerContext::withOwner(null, fn () => $event->setPrimaryOrganizer($institution));

    EventSubmission::query()->create([
        'event_id' => $event->id,
        'status' => 'pending',
        'submitted_at' => now(),
        'submitter_type' => $submitter->getMorphClass(),
        'submitter_id' => $submitter->id,
        'submission_data' => ['submitter_name' => $submitter->name, 'submission_kind' => 'event'],
    ]);

    activateUrusTenant($institution);

    OwnerContext::withOwner(null, fn () => Livewire::actingAs($user)
        ->test(PendingApprovalEventsWidget::class)
        ->assertSee('https://wa.me/60123456789'));
});

it('does not expose pending approval submitter contact to viewer memberships', function () {
    $user = User::factory()->create();
    $submitter = User::factory()->create(['phone' => '60123456789']);
    $institution = Institution::factory()->create();

    addTestMember($institution, $user, MemberRole::Viewer);

    $event = Event::factory()->create([
        'title' => 'Viewer Hidden Approval Event',
        'status' => 'pending',
    ]);
    OwnerContext::withOwner(null, fn () => $event->setPrimaryOrganizer($institution));

    EventSubmission::query()->create([
        'event_id' => $event->id,
        'status' => 'pending',
        'submitted_at' => now(),
        'submitter_type' => $submitter->getMorphClass(),
        'submitter_id' => $submitter->id,
        'submission_data' => ['submitter_name' => $submitter->name, 'submission_kind' => 'event'],
    ]);

    activateUrusTenant($institution);

    $this->actingAs($user);

    expect(PendingApprovalEventsWidget::canView())->toBeFalse();
});

it('links scoped reviewers to the event view page from the approval widget', function (): void {
    $user = User::factory()->create();
    $institution = Institution::factory()->create();

    addTestMember($institution, $user, MemberRole::Owner);

    $event = Event::factory()->create([
        'title' => 'Widget Review Link Event',
        'status' => 'pending',
    ]);
    OwnerContext::withOwner(null, fn () => $event->setPrimaryOrganizer($institution));

    EventSubmission::factory()->for($event)->create();

    $tenant = activateUrusTenant($institution);

    OwnerContext::withOwner(null, fn () => Livewire::actingAs($user)
        ->test(PendingApprovalEventsWidget::class)
        ->assertSee(EventResource::getUrl('view', ['record' => $event], panel: 'urus', tenant: $tenant), false));
});
