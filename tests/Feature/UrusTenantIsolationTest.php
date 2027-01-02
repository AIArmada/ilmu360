<?php

declare(strict_types=1);

use AIArmada\FilamentEvents\Resources\EventRegistrationParticipantResource;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Events\Models\EventSubmission;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenant;
use Illuminate\Support\Facades\Gate;

it('isolates institutions with different member roles while sharing a qualifying event', function (): void {
    $actor = User::factory()->create();
    $institutionA = Institution::factory()->create(['name' => 'Institution A']);
    $institutionB = Institution::factory()->create(['name' => 'Institution B']);

    addTestMember($institutionA, $actor, MemberRole::Owner);
    addTestMember($institutionB, $actor, MemberRole::Viewer);

    $sharedEvent = Event::factory()->create([
        'title' => 'Shared Institution Event',
        'status' => 'approved',
        'institution_id' => (string) $institutionB->getKey(),
    ]);
    $sharedEvent->setPrimaryOrganizer($institutionA);

    $onlyAEvent = Event::factory()->create(['title' => 'Only A Event', 'status' => 'approved']);
    $onlyAEvent->setPrimaryOrganizer($institutionA);

    $onlyBEvent = Event::factory()->create([
        'title' => 'Only B Event',
        'status' => 'approved',
        'institution_id' => (string) $institutionB->getKey(),
    ]);

    $this->actingAs($actor);
    activateUrusTenant($institutionA);

    expect(Event::query()->pluck('title')->all())->toEqualCanonicalizing(['Shared Institution Event', 'Only A Event'])
        ->and(Gate::forUser($actor)->allows('update', $sharedEvent))->toBeTrue();

    activateUrusTenant($institutionB);

    expect(Event::query()->pluck('title')->sort()->values()->all())->toBe(['Only B Event', 'Shared Institution Event'])
        ->and(Gate::forUser($actor)->allows('update', $sharedEvent))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('view', $sharedEvent))->toBeTrue();
});

it('isolates two speakers and keeps a shared speaker event visible with independent permissions', function (): void {
    $actor = User::factory()->create();
    $speakerA = Person::factory()->create(['name' => 'Speaker A']);
    $speakerB = Person::factory()->create(['name' => 'Speaker B']);
    addTestMember($speakerA, $actor, MemberRole::Admin);
    addTestMember($speakerB, $actor, MemberRole::Admin);

    $eventA = Event::factory()->create(['title' => 'Speaker A Event', 'status' => 'approved']);
    $eventA->setPrimaryOrganizer($speakerA);

    $eventB = Event::factory()->create(['title' => 'Speaker B Event', 'status' => 'approved']);
    $eventB->setPrimaryOrganizer($speakerB);

    $shared = Event::factory()->create(['title' => 'Shared Speaker Event', 'status' => 'approved']);
    $shared->setPrimaryOrganizer($speakerA);
    EventKeyPerson::query()->create([
        'event_id' => (string) $shared->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => (string) $speakerB->getKey(),
        'role_code' => 'speaker',
        'sort_order' => 1,
        'visibility' => 'public',
    ]);
    Registration::factory()
        ->for($eventB)
        ->withPrimaryParticipant('Speaker B Participant', 'speaker-b@example.test')
        ->create(['status' => 'confirmed']);

    $this->actingAs($actor);
    activateUrusTenant($speakerA);

    expect(Event::query()->pluck('title')->sort()->values()->all())->toBe(['Shared Speaker Event', 'Speaker A Event'])
        ->and(Gate::forUser($actor)->allows('publishChange', $shared))->toBeTrue();

    activateUrusTenant($speakerB);

    expect(Event::query()->pluck('title')->sort()->values()->all())->toBe(['Shared Speaker Event', 'Speaker B Event'])
        ->and(Gate::forUser($actor)->allows('update', $shared))->toBeTrue()
        ->and(Gate::forUser($actor)->allows('publishChange', $shared))->toBeFalse()
        ->and(EventRegistrationParticipantResource::getEloquentQuery()->pluck('event_id')->unique()->all())
        ->toBe([(string) $eventB->getKey()]);
});

it('rejects cross-workspace record urls and returns 404 for forged tenant identifiers', function (): void {
    $actor = User::factory()->create();
    $institutionA = Institution::factory()->create();
    $institutionB = Institution::factory()->create();
    addTestMember($institutionA, $actor, MemberRole::Admin);
    addTestMember($institutionB, $actor, MemberRole::Admin);

    $eventA = Event::factory()->create(['title' => 'Tenant A Event', 'status' => 'approved']);
    $eventA->setPrimaryOrganizer($institutionA);
    $eventB = Event::factory()->create(['title' => 'Tenant B Event', 'status' => 'approved']);
    $eventB->setPrimaryOrganizer($institutionB);

    $tenantA = urusTenantForSubject($institutionA);
    $tenantB = urusTenantForSubject($institutionB);

    $urlForEventBUnderTenantA = App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource::getUrl(
        'view',
        ['record' => $eventB->getKey()],
        panel: 'urus',
        tenant: $tenantA,
    );

    $this->actingAs($actor)
        ->get($urlForEventBUnderTenantA)
        ->assertNotFound();

    $this->actingAs($actor)
        ->get('/urus/'.UrusTenant::routeKey(
            App\Features\Membership\Api\MemberSubjectType::Institution,
            (string) $institutionB->getKey(),
        ).'/events/'.$eventA->getKey())
        ->assertNotFound();
});

it('does not grant direct event membership approval rights but allows publishing own event', function (): void {
    $owner = User::factory()->create();
    $event = Event::factory()->create(['title' => 'Direct Event Workspace', 'status' => 'pending']);
    addTestMember($event, $owner, MemberRole::Owner);

    EventSubmission::factory()->for($event)->create();

    $this->actingAs($owner);
    activateUrusTenant($event);

    expect(Gate::forUser($owner)->allows('update', $event))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('approve', $event))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('publishChange', $event))->toBeTrue();
});

it('scopes reference workspaces to their subject without event administration', function (): void {
    $actor = User::factory()->create();
    $reference = Reference::factory()->create(['title' => 'Scoped Reference']);
    $other = Reference::factory()->create(['title' => 'Other Reference']);
    addTestMember($reference, $actor, MemberRole::Admin);

    $this->actingAs($actor);
    activateUrusTenant($reference);

    expect(App\Features\References\EntryPoints\Filament\Urus\Resources\References\ReferenceResource::getEloquentQuery()
        ->pluck('title')
        ->all())->toBe(['Scoped Reference'])
        ->and(Event::query()->exists())->toBeFalse();
});

it('denies event and child queries without an authenticated workspace member', function (): void {
    $institution = Institution::factory()->create();
    $event = Event::factory()->create(['institution_id' => $institution->getKey()]);
    $occurrence = $event->occurrences()->firstOrFail();

    activateUrusTenant($institution);

    expect(Event::query()->whereKey($event->getKey())->exists())->toBeFalse()
        ->and($occurrence->newQuery()->whereKey($occurrence->getKey())->exists())->toBeFalse();
});

it('keeps unrelated events and their children hidden while authoring a new event', function (): void {
    $actor = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $actor, MemberRole::Admin);
    $outside = Event::factory()->create();
    $new = Event::factory()->create();
    $outsideOccurrence = $outside->occurrences()->firstOrFail();
    $newOccurrence = $new->occurrences()->firstOrFail();

    $this->actingAs($actor);
    $tenant = activateUrusTenant($institution);
    $context = app(App\Features\Events\Support\EventCreationWriteContext::class);

    $context->run($actor, $tenant->getKey(), function () use ($context, $outside, $new, $outsideOccurrence, $newOccurrence): void {
        expect(Event::query()->whereKey($outside->getKey())->exists())->toBeFalse();

        $context->bindEvent($new);

        expect(Event::query()->whereKey($new->getKey())->exists())->toBeTrue()
            ->and(Event::query()->whereKey($outside->getKey())->exists())->toBeFalse()
            ->and($newOccurrence->newQuery()->whereKey($newOccurrence->getKey())->exists())->toBeTrue()
            ->and($outsideOccurrence->newQuery()->whereKey($outsideOccurrence->getKey())->exists())->toBeFalse();
    });

    expect(Event::query()->whereKey($new->getKey())->exists())->toBeFalse();
});

it('rejects reparenting an occurrence when the loaded event still belongs to the workspace', function (): void {
    $actor = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $actor, MemberRole::Admin);
    $event = Event::factory()->create(['institution_id' => $institution->getKey()]);
    $outside = Event::factory()->create();
    $occurrence = $event->occurrences()->with('event')->firstOrFail();

    $this->actingAs($actor);
    activateUrusTenant($institution);

    $occurrence->event_id = $outside->getKey();
    expect(Gate::forUser($actor)->allows('update', $occurrence))->toBeFalse()
        ->and(fn () => $occurrence->save())->toThrow(Illuminate\Auth\Access\AuthorizationException::class)
        ->and($occurrence->fresh()->event_id)->toBe($event->getKey());
});

it('does not grant a registration refund or arbitrary abilities through event management', function (): void {
    $actor = User::factory()->create();
    $event = Event::factory()->create();
    addTestMember($event, $actor, MemberRole::Admin);
    $registration = Registration::factory()->for($event)->create();

    $this->actingAs($actor);
    activateUrusTenant($event);

    expect($actor->can('update', $registration))->toBeTrue()
        ->and($actor->can('requestRefund', $registration))->toBeFalse()
        ->and($actor->can('unrecognizedAbility', $registration))->toBeFalse();
});
