<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use App\Features\Contributions\Api\ContributionRequestLifecycle;
use App\Features\Contributions\Api\ContributionReviewAccess;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\EventCreationWriteContext;
use App\Features\Events\Support\UrusEventVisibility;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Api\MembershipCommands;
use App\Features\Membership\Api\MemberSubjectType;
use App\Features\References\Models\Reference;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenantContext;
use App\Platform\Admin\Filament\UrusTenantResolver;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

it('hides events and child records from guests and non-members end to end', function (): void {
    $institution = Institution::factory()->create();
    $event = Event::factory()->create([
        'title' => 'Review Regression Scoped Event',
        'institution_id' => (string) $institution->getKey(),
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $tenant = activateUrusTenant($institution);

    expect(Event::query()->whereKey($event->getKey())->exists())->toBeFalse()
        ->and($occurrence->newQuery()->whereKey($occurrence->getKey())->exists())->toBeFalse();

    $guestResponse = $this->get('/urus/'.$tenant->getKey().'/events');
    expect($guestResponse->isRedirect())->toBeTrue();

    $nonMember = User::factory()->create();
    $this->actingAs($nonMember);

    expect(Event::query()->whereKey($event->getKey())->exists())->toBeFalse()
        ->and($occurrence->newQuery()->whereKey($occurrence->getKey())->exists())->toBeFalse()
        ->and($this->get('/urus/'.$tenant->getKey().'/events')->getStatusCode())->toBeIn([403, 404]);

    $member = User::factory()->create();
    addTestMember($institution, $member, MemberRole::Admin);
    $this->actingAs($member);
    activateUrusTenant($institution);

    expect(Event::query()->pluck('id')->all())->toContain((string) $event->getKey());
    $this->get('/urus/'.$tenant->getKey().'/events')
        ->assertSuccessful()
        ->assertSee('Review Regression Scoped Event');
});

it('keeps unrelated events hidden while authoring and exposes only the bound new event to its creator', function (): void {
    $actor = User::factory()->create();
    $otherMember = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $actor, MemberRole::Admin);
    addTestMember($institution, $otherMember, MemberRole::Admin);

    $outside = Event::factory()->create(['institution_id' => (string) Institution::factory()->create()->getKey()]);
    $new = Event::factory()->create(['institution_id' => (string) Institution::factory()->create()->getKey()]);
    $outsideOccurrence = $outside->occurrences()->firstOrFail();
    $newOccurrence = $new->occurrences()->firstOrFail();

    $this->actingAs($actor);
    $tenant = activateUrusTenant($institution);
    $context = app(EventCreationWriteContext::class);

    $context->run($actor, (string) $tenant->getKey(), function () use ($context, $actor, $otherMember, $outside, $new, $outsideOccurrence, $newOccurrence): void {
        expect(Event::query()->whereKey($outside->getKey())->exists())->toBeFalse()
            ->and(Event::query()->whereKey($new->getKey())->exists())->toBeFalse();

        $context->bindEvent($new);

        expect(Event::query()->whereKey($new->getKey())->exists())->toBeTrue()
            ->and(Event::query()->whereKey($outside->getKey())->exists())->toBeFalse()
            ->and($newOccurrence->newQuery()->whereKey($newOccurrence->getKey())->exists())->toBeTrue()
            ->and($outsideOccurrence->newQuery()->whereKey($outsideOccurrence->getKey())->exists())->toBeFalse();

        $this->actingAs($otherMember);

        expect(Event::query()->whereKey($new->getKey())->exists())->toBeFalse()
            ->and($newOccurrence->newQuery()->whereKey($newOccurrence->getKey())->exists())->toBeFalse();

        $this->actingAs($actor);
    });

    expect(Event::query()->whereKey($new->getKey())->exists())->toBeFalse();
});

it('rejects event child reparenting even when the stale loaded event belongs to the workspace', function (): void {
    $actor = User::factory()->create();
    $institution = Institution::factory()->create();
    addTestMember($institution, $actor, MemberRole::Admin);

    $event = Event::factory()->create(['institution_id' => (string) $institution->getKey()]);
    $outside = Event::factory()->create();
    $occurrence = $event->occurrences()->with('event')->firstOrFail();
    $session = AIArmada\Events\Features\Catalog\Models\EventSession::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'title' => 'Stale Relation Session',
        'slug' => 'stale-relation-session',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'scheduled',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'sort_order' => 1,
    ])->fresh();

    $this->actingAs($actor);
    activateUrusTenant($institution);

    $occurrence->setRelation('event', $outside);
    expect(UrusEventVisibility::resolveEventForSubject($occurrence)?->is($event))->toBeTrue();

    $occurrence->setRelation('event', $event);
    $occurrence->event_id = $outside->getKey();
    expect(Gate::forUser($actor)->allows('update', $occurrence))->toBeFalse()
        ->and(fn () => $occurrence->save())->toThrow(AuthorizationException::class)
        ->and($occurrence->fresh()->event_id)->toBe((string) $event->getKey());

    $session->setRelation('event', $event);
    $session->event_id = $outside->getKey();
    expect(Gate::forUser($actor)->allows('update', $session))->toBeFalse()
        ->and(fn () => $session->save())->toThrow(AuthorizationException::class)
        ->and($session->fresh()->event_id)->toBe((string) $event->getKey());
});

it('does not expose refunds or arbitrary abilities through the child event gate override', function (): void {
    $actor = User::factory()->create();
    $event = Event::factory()->create();
    addTestMember($event, $actor, MemberRole::Admin);
    $registration = Registration::factory()->for($event)->create();

    $this->actingAs($actor);
    activateUrusTenant($event);

    expect($actor->can('update', $registration))->toBeTrue()
        ->and($actor->can('requestRefund', $registration))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('refund', $registration))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('unrecognizedAbility', $registration))->toBeFalse();
});

it('enforces configured membership role names for workspace access and route permissions', function (): void {
    $institution = Institution::factory()->create();

    $storedViewer = User::factory()->create();
    $storedAdmin = User::factory()->create();
    $unmapped = User::factory()->create();

    addTestMember($institution, $storedViewer, MemberRole::Viewer);
    addTestMember($institution, $storedAdmin, MemberRole::Admin);
    addTestMember($institution, $unmapped, MemberRole::Editor);

    config([
        'membership.role_mapping.viewer' => 'admin',
        'membership.role_mapping.admin' => 'viewer',
        'membership.role_mapping.editor' => 'contributor',
    ]);
    app()->forgetScopedInstances();

    $panel = Filament::getPanel('urus');
    $tenant = activateUrusTenant($institution);

    expect($storedViewer->canAccessTenant($tenant))->toBeTrue()
        ->and($storedViewer->can('update', $institution))->toBeTrue()
        ->and($storedAdmin->canAccessTenant($tenant))->toBeTrue()
        ->and($storedAdmin->can('update', $institution))->toBeFalse()
        ->and($unmapped->canAccessTenant($tenant))->toBeFalse()
        ->and($unmapped->getTenants($panel))->toBeEmpty();

    $this->actingAs($storedViewer);
    $this->get('/urus/'.$tenant->getKey().'/events/create')->assertSuccessful();

    $this->actingAs($storedAdmin);
    $this->get('/urus/'.$tenant->getKey().'/events/create')->assertForbidden();

    $this->actingAs($unmapped);
    expect($this->get('/urus/'.$tenant->getKey().'/dashboard')->getStatusCode())->toBeIn([403, 404]);
});

it('forgets a rolled-back workspace grant and denies subsequent requests', function (): void {
    $actor = User::factory()->create();
    $institution = Institution::factory()->create();
    $tenant = activateUrusTenant($institution);
    $this->actingAs($actor);
    $context = app(UrusTenantContext::class);
    $panel = Filament::getPanel('urus');

    DB::beginTransaction();

    try {
        app(MembershipCommands::class)->addMember(
            MemberSubjectType::Institution,
            (string) $institution->getKey(),
            (string) $actor->getKey(),
            MemberRole::Admin->value,
        );

        expect($context->canAccessTenant())->toBeTrue()
            ->and($context->canSelected('institution.update'))->toBeTrue()
            ->and($actor->canAccessTenant($tenant))->toBeTrue()
            ->and($actor->getTenants($panel))->toHaveCount(1);
    } finally {
        DB::rollBack();
    }

    expect($context->canAccessTenant())->toBeFalse()
        ->and($context->canSelected('institution.update'))->toBeFalse()
        ->and($actor->canAccessTenant($tenant))->toBeFalse()
        ->and($actor->getTenants($panel))->toBeEmpty()
        ->and($this->get('/urus/'.$tenant->getKey().'/dashboard')->getStatusCode())->toBeIn([403, 404]);
});

it('checks contribution ownership against the explicit actor and refreshes pending reviews after submission', function (): void {
    $reviewer = User::factory()->create();
    $proposer = User::factory()->create();
    $reference = Reference::factory()->create(['status' => 'verified']);
    addTestMember($reference, $reviewer, MemberRole::Admin);

    $this->actingAs($reviewer);
    $tenant = activateUrusTenant($reference);
    $access = app(ContributionReviewAccess::class);

    expect($access->pendingRequestIds((string) $reviewer->getKey()))->toBeEmpty();

    $id = app(ContributionRequestLifecycle::class)->submitUpdate(
        $reference->getMorphClass(),
        (string) $reference->getKey(),
        (string) $proposer->getKey(),
        ['title' => 'Review regression reference title'],
    );
    $request = ContributionRequest::query()->findOrFail($id);

    expect($access->pendingRequestIds((string) $reviewer->getKey()))->toBe([$id])
        ->and($proposer->can('view', $request))->toBeFalse()
        ->and($reviewer->can('review', $request))->toBeTrue();

    $this->get('/urus/'.$tenant->getKey().'/contribution-requests/'.$id)
        ->assertSuccessful();
});

it('batches organization workspace enumeration without per-membership authorization queries', function (): void {
    $actor = User::factory()->create();

    $measure = static function () use ($actor): array {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $tenants = app(UrusTenantResolver::class)->forUser($actor);

            return [count($tenants), count(DB::getQueryLog())];
        } finally {
            DB::disableQueryLog();
        }
    };

    OwnerContext::withOwner(null, fn () => CreateOrganizationAction::make()->handle($actor, ['name' => 'Enumerated Workspace 1']));
    [$initialCount, $initialQueries] = $measure();

    foreach (range(2, 6) as $index) {
        OwnerContext::withOwner(null, fn () => CreateOrganizationAction::make()->handle($actor, ['name' => "Enumerated Workspace {$index}"]));
    }

    [$expandedCount, $expandedQueries] = $measure();

    expect($initialCount)->toBe(1)
        ->and($expandedCount)->toBe(6)
        ->and($expandedQueries)->toBeLessThanOrEqual($initialQueries);
});

it('respects custom organization authorization decisions for switcher and direct access', function (): void {
    $actor = User::factory()->create();
    $organization = OwnerContext::withOwner(null, fn () => CreateOrganizationAction::make()->handle($actor, ['name' => 'Custom Auth Workspace']));

    $this->mock(OrganizationAuthorization::class)
        ->shouldReceive('authorize')
        ->andThrow(new AuthorizationException);
    app()->forgetScopedInstances();

    $panel = Filament::getPanel('urus');

    expect($actor->getTenants($panel))->toBeEmpty()
        ->and($actor->canAccessTenant(urusTenantForSubject($organization)))->toBeFalse();
});
