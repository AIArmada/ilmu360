<?php

declare(strict_types=1);

use AIArmada\Authz\Facades\Authz;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\FilamentEvents\Pages\ApprovalQueue;
use AIArmada\FilamentEvents\Pages\CheckInConsole;
use AIArmada\FilamentEvents\Resources\EventOccurrenceResource;
use AIArmada\Membership\Enums\MemberRole;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

it('scopes package event occurrence queries and update abilities on the urus panel', function (): void {
    $member = User::factory()->create();
    $viewer = User::factory()->create();
    $institution = Institution::factory()->create();
    $outsideInstitution = Institution::factory()->create();
    addTestMember($institution, $member, MemberRole::Admin);
    addTestMember($institution, $viewer, MemberRole::Viewer);

    $ownEvent = Event::factory()->create(['title' => 'Own Event']);
    $ownEvent->setPrimaryOrganizer($institution);

    $outsideEvent = Event::factory()->create(['title' => 'Outside Event']);
    $outsideEvent->setPrimaryOrganizer($outsideInstitution);

    $ownOccurrence = $ownEvent->occurrences()->firstOrFail();
    $outsideOccurrence = $outsideEvent->occurrences()->firstOrFail();

    $this->actingAs($member);
    activateUrusTenant($institution);

    $ids = EventOccurrenceResource::getEloquentQuery()->pluck('id')->all();

    expect($ids)->toContain((string) $ownOccurrence->getKey())
        ->and($ids)->not->toContain((string) $outsideOccurrence->getKey())
        ->and(Gate::forUser($member)->allows('update', $ownOccurrence))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows('update', $ownOccurrence))->toBeFalse();
});

it('limits the Urus approval queue to reviewers and exposes event title global search', function (): void {
    $owner = User::factory()->create();
    $administrator = User::factory()->create();
    $editor = User::factory()->create();
    $viewer = User::factory()->create();
    $globalAdmin = User::factory()->create();
    $institution = Institution::factory()->create();

    addTestMember($institution, $owner, MemberRole::Owner);
    addTestMember($institution, $administrator, MemberRole::Admin);
    addTestMember($institution, $editor, MemberRole::Editor);
    addTestMember($institution, $viewer, MemberRole::Viewer);

    Authz::withScope(null, function () use ($globalAdmin): void {
        Role::findOrCreate('admin', 'web');
        $globalAdmin->syncRoles(['admin']);
    }, $globalAdmin);

    activateUrusTenant($institution);

    expect(EventResource::getRecordTitleAttribute())->toBe('title')
        ->and(Gate::forUser($owner)->allows('viewAny', ModelResolver::submissionClass()))->toBeTrue()
        ->and(Gate::forUser($administrator)->allows('viewAny', ModelResolver::submissionClass()))->toBeTrue()
        ->and(Gate::forUser($editor)->allows('viewAny', ModelResolver::submissionClass()))->toBeFalse()
        ->and(Gate::forUser($viewer)->allows('viewAny', ModelResolver::submissionClass()))->toBeFalse()
        ->and(Gate::forUser($globalAdmin)->allows('viewAny', ModelResolver::submissionClass()))->toBeFalse();

    auth()->login($owner);
    expect(ApprovalQueue::canAccess())->toBeTrue();
    auth()->login($viewer);
    expect(ApprovalQueue::canAccess())->toBeFalse();
    auth()->login($globalAdmin);
    expect(CheckInConsole::canAccess())->toBeFalse();
});
