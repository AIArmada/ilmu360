<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventApprovalWorkflow;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\FilamentEvents\Pages\ApprovalQueue;
use AIArmada\FilamentEvents\Pages\CheckInConsole;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use App\Features\Events\Actions\Submission\EnsureSubmissionApprovalRequestAction;
use App\Features\Events\EntryPoints\Filament\Resources\Events\Pages\EditEvent;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Institutions\Models\Institution;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

function urusOperationPass(Event $event, string $name, string $email): Pass
{
    $registration = Registration::factory()
        ->for($event)
        ->withPrimaryParticipant($name, $email)
        ->create(['status' => 'confirmed']);
    $participant = $registration->participants()->firstOrFail();

    $pass = Pass::factory()->forHost($event)->create([
        'registration_type' => $registration->getMorphClass(),
        'registration_id' => $registration->getKey(),
    ]);

    PassHolder::factory()->create([
        'pass_id' => $pass->getKey(),
        'holder_type' => $participant->getMorphClass(),
        'holder_id' => $participant->getKey(),
    ]);

    return $pass;
}

function urusOperationApproval(Institution $institution, string $title): array
{
    return OwnerContext::withOwner(null, function () use ($institution, $title): array {
        $event = Event::factory()->create([
            'title' => $title,
            'status' => 'pending',
            'visibility' => 'public',
            'institution_id' => (string) $institution->getKey(),
        ]);
        OwnerContext::withOwner(null, fn () => $event->setPrimaryOrganizer($institution));

        $submission = EventSubmission::factory()->for($event)->create();
        $request = app(EnsureSubmissionApprovalRequestAction::class)->handle((string) $submission->getKey());
        expect($request)->not->toBeNull();

        return ['event' => $event, 'submission' => $submission, 'request' => $request];
    });
}

it('scopes check-in passes to the selected workspace and checks in only scoped passes', function (): void {
    $actor = User::factory()->create();
    $institutionA = Institution::factory()->create(['status' => 'verified']);
    $institutionB = Institution::factory()->create(['status' => 'verified']);
    addTestMember($institutionA, $actor, MemberRole::Admin);
    addTestMember($institutionB, $actor, MemberRole::Admin);

    $eventA = Event::factory()->create([
        'title' => 'Check-in Alpha Event',
        'status' => 'approved',
        'visibility' => 'public',
        'institution_id' => (string) $institutionA->getKey(),
    ]);
    OwnerContext::withOwner(null, fn () => $eventA->setPrimaryOrganizer($institutionA));
    $eventA->accessPolicy()->delete();
    $eventA->accessPolicy()->create([
        'registration_required' => true,
        'capacity' => 50,
        'walk_in_allowed' => true,
        'opens_at' => now()->subDay(),
        'closes_at' => now()->addDay(),
    ]);

    $eventB = Event::factory()->create([
        'title' => 'Check-in Beta Event',
        'status' => 'approved',
        'visibility' => 'public',
        'institution_id' => (string) $institutionB->getKey(),
    ]);
    OwnerContext::withOwner(null, fn () => $eventB->setPrimaryOrganizer($institutionB));
    $eventB->accessPolicy()->delete();
    $eventB->accessPolicy()->create([
        'registration_required' => true,
        'capacity' => 50,
        'walk_in_allowed' => true,
        'opens_at' => now()->subDay(),
        'closes_at' => now()->addDay(),
    ]);

    $passA = urusOperationPass($eventA, 'Alpha Check-In', 'alpha-checkin@example.test');
    $passB = urusOperationPass($eventB, 'Beta Check-In', 'beta-checkin@example.test');

    $tenant = activateUrusTenant($institutionA);
    $this->actingAs($actor);

    $this->get('/urus/'.$tenant->getKey().'/events/check-in')
        ->assertSuccessful()
        ->assertSee($passA->pass_no)
        ->assertDontSee($passB->pass_no);

    Livewire::actingAs($actor)
        ->test(CheckInConsole::class)
        ->assertCanSeeTableRecords([$passA])
        ->assertCanNotSeeTableRecords([$passB])
        ->callTableAction('checkIn', $passA)
        ->assertHasNoActionErrors();

    expect(EventAttendance::query()->where('event_id', (string) $eventA->getKey())->where('pass_id', (string) $passA->getKey())->exists())->toBeTrue()
        ->and(EventAttendance::query()->where('event_id', (string) $eventB->getKey())->where('pass_id', (string) $passB->getKey())->exists())->toBeFalse();

    app(AIArmada\Events\Contracts\EventAdministrativeCheckIn::class)
        ->checkInWalkIn((string) $eventA->getKey(), $actor, 'Alpha Walk-In', 'alpha-walkin@example.test');

    expect(EventAttendance::query()->where('event_id', (string) $eventA->getKey())->where('attendance_type', 'walk_in')->exists())->toBeTrue()
        ->and(fn () => app(AIArmada\Events\Contracts\EventAdministrativeCheckIn::class)
            ->checkInWalkIn((string) $eventB->getKey(), $actor, 'Beta Walk-In', 'beta-walkin@example.test'))->toThrow(ModelNotFoundException::class)
        ->and(EventAttendance::query()->where('event_id', (string) $eventB->getKey())->where('attendance_type', 'walk_in')->exists())->toBeFalse();
});

it('scopes approval queue actions and rejects cross-workspace review attempts', function (): void {
    $reviewer = User::factory()->create();
    $institutionA = Institution::factory()->create(['status' => 'verified']);
    $institutionB = Institution::factory()->create(['status' => 'verified']);
    addTestMember($institutionA, $reviewer, MemberRole::Admin);
    addTestMember($institutionB, $reviewer, MemberRole::Admin);

    $alpha = urusOperationApproval($institutionA, 'Approval Alpha Event');
    $beta = urusOperationApproval($institutionB, 'Approval Beta Event');

    $tenantA = activateUrusTenant($institutionA);
    $this->actingAs($reviewer);

    Livewire::actingAs($reviewer)
        ->test(ApprovalQueue::class)
        ->assertCanSeeTableRecords([$alpha['request']])
        ->assertCanNotSeeTableRecords([$beta['request']])
        ->callTableAction('approve', $alpha['request'], ['notes' => 'Approved inside Alpha workspace'])
        ->assertHasNoActionErrors();

    expect(DB::table('event_approval_requests')->where('id', (string) $alpha['request']->getKey())->value('status'))->toBe('approved')
        ->and(DB::table('event_approval_requests')->where('id', (string) $beta['request']->getKey())->value('status'))->toBe('pending');

    $this->get('/urus/'.$tenantA->getKey().'/events/approvals')
        ->assertSuccessful()
        ->assertDontSee((string) $beta['submission']->getKey());

    expect(fn () => app(EventApprovalWorkflow::class)->approve((string) $beta['request']->getKey(), $reviewer, 'Cross-workspace attempt'))
        ->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(EventApprovalWorkflow::class)->reject((string) $beta['request']->getKey(), $reviewer, 'unauthorized', 'Cross-workspace attempt'))
        ->toThrow(ModelNotFoundException::class)
        ->and(DB::table('event_approval_requests')->where('id', (string) $beta['request']->getKey())->value('status'))->toBe('pending');

    activateUrusTenant($institutionB);

    expect(fn () => app(EventApprovalWorkflow::class)->approve((string) $alpha['request']->getKey(), $reviewer, 'Already decided'))
        ->toThrow(ModelNotFoundException::class);

    Livewire::actingAs($reviewer)
        ->test(ApprovalQueue::class)
        ->assertCanSeeTableRecords([$beta['request']])
        ->callTableAction('reject', $beta['request'], ['reason' => 'Not suitable for publication', 'notes' => 'Rejected inside Beta workspace'])
        ->assertHasNoActionErrors();

    expect(DB::table('event_approval_requests')->where('id', (string) $beta['request']->getKey())->value('status'))->toBe('rejected');
});

it('keeps public submission approvals hidden from event and reference workspaces', function (): void {
    $actor = User::factory()->create();
    $eventTenant = Event::factory()->create(['title' => 'Approval Isolated Event', 'status' => 'pending']);
    addTestMember($eventTenant, $actor, MemberRole::Owner);
    $referenceTenant = App\Features\References\Models\Reference::factory()->create(['title' => 'Approval Isolated Reference']);
    addTestMember($referenceTenant, $actor, MemberRole::Owner);

    $approval = urusOperationApproval(Institution::factory()->create(['status' => 'verified']), 'Outside Pending Event');

    activateUrusTenant($eventTenant);
    $this->actingAs($actor);

    expect(ApprovalQueue::canAccess())->toBeFalse()
        ->and(App\Features\Events\EntryPoints\Filament\Widgets\PendingApprovalEventsWidget::canView())->toBeFalse();

    $this->get('/urus/'.urusTenantForSubject($eventTenant)->getKey().'/events/approvals')->assertForbidden();
    $this->get('/urus/'.urusTenantForSubject($eventTenant)->getKey().'/dashboard')->assertSuccessful()->assertDontSee('Events Needing Approval');

    activateUrusTenant($referenceTenant);

    expect(ApprovalQueue::canAccess())->toBeFalse()
        ->and(App\Features\Events\EntryPoints\Filament\Widgets\PendingApprovalEventsWidget::canView())->toBeFalse();

    $this->get('/urus/'.urusTenantForSubject($referenceTenant)->getKey().'/events/approvals')->assertForbidden();
    $this->get('/urus/'.urusTenantForSubject($referenceTenant)->getKey().'/dashboard')->assertSuccessful()->assertDontSee('Events Needing Approval');

    expect(fn () => app(EventApprovalWorkflow::class)->approve((string) $approval['request']->getKey(), $actor))
        ->toThrow(ModelNotFoundException::class);
});

it('allows direct event owners to delete only draft events through the urus edit page', function (): void {
    $actor = User::factory()->create();
    $events = [];

    foreach (['approved', 'pending', 'draft'] as $status) {
        $event = Event::factory()->create([
            'title' => 'Delete Scope '.ucfirst($status),
            'status' => $status,
            'visibility' => 'public',
            'published_at' => $status === 'approved' ? now()->subDay() : null,
        ]);
        addTestMember($event, $actor, MemberRole::Owner);
        $events[$status] = $event;
    }

    foreach (['approved', 'pending'] as $status) {
        activateUrusTenant($events[$status]);
        $this->actingAs($actor);

        expect(Gate::forUser($actor)->allows('delete', $events[$status]))->toBeFalse();

        Livewire::actingAs($actor)
            ->test(EditEvent::class, ['record' => $events[$status]->getRouteKey()])
            ->assertActionHidden('delete');
    }

    activateUrusTenant($events['draft']);
    $this->actingAs($actor);

    expect(Gate::forUser($actor)->allows('delete', $events['draft']))->toBeTrue();

    Livewire::actingAs($actor)
        ->test(EditEvent::class, ['record' => $events['draft']->getRouteKey()])
        ->assertActionVisible('delete')
        ->callAction('delete')
        ->assertRedirect(route('home'));

    expect($events['draft']->fresh())->toBeNull();
    $this->get(route('home'))->assertSuccessful();
});
