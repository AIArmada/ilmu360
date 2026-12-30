<?php

declare(strict_types=1);

use AIArmada\Events\Data\EventFormat;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\EntryPoints\Livewire\Pages\Dashboard\Events\Edit;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Models\Venue;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../Support/ContributionPagesFixtures.php';

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(EventRoleSeeder::class);
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function frontendEventEditEvent(Institution $institution): Event
{
    $event = Event::factory()->for($institution)->create([
        'title' => 'Frontend Editable Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subMinute(),
        'delivery_mode' => EventFormat::InPerson,
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
        'starts_at' => now()->addDays(4)->setTime(20, 0),
        'ends_at' => now()->addDays(4)->setTime(22, 0),
        'timing_mode' => TimingMode::Absolute,
    ]);
    $event->setPrimaryOrganizer($institution);
    $event->syncLanguages([languageId('ms')]);

    return $event->refresh();
}

it('requires authentication and event update permission for the frontend editor', function (): void {
    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = frontendEventEditEvent($institution);
    $viewer = User::factory()->create();
    $institution->members()->syncWithoutDetaching([$viewer->id => ['role' => 'viewer']]);

    $this->get(route('dashboard.events.edit', ['event' => $event->id]))
        ->assertRedirect(route('login'));

    $this->actingAs($viewer)
        ->get(route('dashboard.events.edit', ['event' => $event->id]))
        ->assertForbidden();

    $maintainer = User::factory()->create();
    $institution->members()->syncWithoutDetaching([$maintainer->id => ['role' => 'admin']]);

    $returnUrl = route('dashboard.institutions', ['institution' => $institution->id]);

    $this->actingAs($maintainer)
        ->get(route('dashboard.events.edit', ['event' => $event->id, 'return_to' => $returnUrl]))
        ->assertOk()
        ->assertSee(__('Edit Event'))
        ->assertSee('href="'.$returnUrl.'"', false);
});

it('lets global administrators edit an event directly from the frontend and returns to the dashboard', function (): void {
    config(['events.features.owner.enabled' => false]);

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = frontendEventEditEvent($institution);
    $returnUrl = route('dashboard.institutions', ['institution' => $institution->id]);

    Livewire::actingAs($admin)
        ->test(Edit::class, [
            'event' => $event,
            'returnTo' => $returnUrl,
        ])
        ->assertSee(__('Edit Event'))
        ->set('data.title', 'Updated Frontend Event')
        ->set('data.domain_tags', [submitEventTerm('domain')->getKey()])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('changeReviewDecision', 'clarification_required')
        ->assertSee(__('Change Review'))
        ->call('confirmChangeReview')
        ->assertHasNoErrors()
        ->assertRedirect($returnUrl);

    expect($event->fresh()?->title)->toBe('Updated Frontend Event')
        ->and(ContributionRequest::query()->count())->toBe(0);
});

it('stages a review request when an institution maintainer edits an event without publishing permission', function (): void {
    config(['events.features.owner.enabled' => false]);

    $maintainer = User::factory()->create();
    $institution = Institution::factory()->create(['status' => 'verified']);
    $institution->members()->syncWithoutDetaching([$maintainer->id => ['role' => 'admin']]);
    $event = frontendEventEditEvent($institution);

    Livewire::actingAs($maintainer)
        ->test(Edit::class, [
            'event' => $event,
            'returnTo' => route('dashboard.institutions', ['institution' => $institution->id]),
        ])
        ->assertSee(__('Edit Event'))
        ->set('data.title', 'Maintainer Proposed Event Title')
        ->set('data.domain_tags', [submitEventTerm('domain')->getKey()])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('contributions.index'));

    $request = ContributionRequest::query()->latest('created_at')->first();

    expect($request)->not->toBeNull()
        ->and($request?->type)->toBe(ContributionRequestType::Update)
        ->and($request?->status)->toBe(ContributionRequestStatus::Pending)
        ->and($request?->entity_id)->toBe($event->id)
        ->and(data_get($request?->proposed_data, 'title'))->toBe('Maintainer Proposed Event Title');
});

it('ignores unsafe return urls and falls back to the public event page', function (): void {
    config(['events.features.owner.enabled' => false]);

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = frontendEventEditEvent($institution);

    Livewire::actingAs($admin)
        ->test(Edit::class, [
            'event' => $event,
            'returnTo' => 'https://evil.example/dashboard/institusi',
        ])
        ->set('data.title', 'Unsafe Return Event Title')
        ->set('data.domain_tags', [submitEventTerm('domain')->getKey()])
        ->call('submit')
        ->assertHasNoErrors()
        ->call('confirmChangeReview')
        ->assertHasNoErrors()
        ->assertRedirect(route('events.show', $event));
});

it('creates a replacement draft from the frontend review flow without changing the original', function (): void {
    config(['events.features.owner.enabled' => false]);

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $institution = Institution::factory()->create(['status' => 'verified']);
    $venue = Venue::factory()->create();
    $event = frontendEventEditEvent($institution);

    Livewire::actingAs($admin)
        ->test(Edit::class, ['event' => $event])
        ->set('data.location_type', 'venue')
        ->set('data.location_same_as_institution', false)
        ->set('data.location_venue_id', (string) $venue->getKey())
        ->set('data.domain_tags', [submitEventTerm('domain')->getKey()])
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('changeReviewDecision', 'replacement_required')
        ->assertSee(__('Create replacement draft'))
        ->call('createReplacementDraft')
        ->assertRedirect();

    $replacement = Event::query()->whereKeyNot($event->getKey())->latest('created_at')->first();

    expect($event->fresh()?->default_venue_id)->toBeNull()
        ->and((string) $event->fresh()?->status)->toBe('approved')
        ->and($replacement)->not->toBeNull()
        ->and((string) $replacement?->status)->toBe('draft')
        ->and($replacement?->default_venue_id)->toBe((string) $venue->getKey())
        ->and($replacement?->slug)->not->toBe($event->slug);
});

it('re-authorizes the event update ability on hydrate', function (): void {
    config(['events.features.owner.enabled' => false]);

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $institution = Institution::factory()->create(['status' => 'verified']);
    $event = frontendEventEditEvent($institution);

    $component = Livewire::actingAs($admin)
        ->test(Edit::class, ['event' => $event]);

    $admin->removeRole('admin');
    $admin->unsetRelation('roles');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(fn () => $component->instance()->hydrate())
        ->toThrow(HttpException::class);
});

it('requires a fresh review when the proposed title changes before confirmation', function (): void {
    config(['events.features.owner.enabled' => false]);
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $event = frontendEventEditEvent(Institution::factory()->create(['status' => 'verified']));

    Livewire::actingAs($admin)->test(Edit::class, ['event' => $event])
        ->set('data.title', 'First proposed title')
        ->set('data.domain_tags', [submitEventTerm('domain')->getKey()])
        ->call('submit')
        ->assertSet('changeReviewDecision', 'clarification_required')
        ->set('data.title', 'Unreviewed title')
        ->call('confirmChangeReview')
        ->assertNoRedirect()
        ->assertSet('changeReview.diff.title.after', 'Unreviewed title');

    expect($event->fresh()->title)->toBe('Frontend Editable Event');
});

it('discards ambiguous return URLs with credentials or backslashes', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $event = frontendEventEditEvent(Institution::factory()->create(['status' => 'verified']));
    $returnUrl = str_replace('://', '://outside.example\@', url('/dashboard'));

    Livewire::actingAs($admin)->test(Edit::class, ['event' => $event, 'returnTo' => $returnUrl])
        ->assertSet('subjectPresentation.redirect_url', route('events.show', $event));
});
