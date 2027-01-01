<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use App\Features\Contributions\Api\ContributionReviewAccess;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Filament\Resources\ContributionRequests\ContributionRequestResource;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Registration\Models\Registration;
use App\Models\User;
use App\Platform\Admin\Filament\UrusTenantResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('resolves urus workspaces with a bounded query budget and request cache', function (): void {
    $user = User::factory()->create();
    $institutions = Institution::factory()->count(12)->create(['status' => 'verified']);

    foreach ($institutions as $institution) {
        addTestMember($institution, $user, MemberRole::Admin);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    $tenants = app(UrusTenantResolver::class)->forUser($user);
    $firstQueries = count(DB::getQueryLog());

    DB::flushQueryLog();
    $cachedTenants = app(UrusTenantResolver::class)->forUser($user);
    $secondQueries = count(DB::getQueryLog());

    expect($tenants)->toHaveCount(12)
        ->and($cachedTenants)->toHaveCount(12)
        ->and($firstQueries)->toBeLessThanOrEqual(25)
        ->and($secondQueries)->toBe(0);
});

it('renders institution urus lists with flat fresh-request query counts as records grow', function (): void {
    $user = User::factory()->create();
    $proposer = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Budget Institution', 'status' => 'verified']);
    addTestMember($institution, $user, MemberRole::Admin);

    DB::enableQueryLog();

    foreach (range(1, 12) as $index) {
        $event = Event::factory()->create([
            'title' => "Budget Event {$index}",
            'status' => 'approved',
            'institution_id' => (string) $institution->getKey(),
        ]);

        if ($index <= 3) {
            $registration = Registration::factory()
                ->for($event)
                ->withPrimaryParticipant("Budget Participant {$index}", "budget-{$index}@example.test")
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
        }

        ContributionRequest::factory()->create([
            'type' => ContributionRequestType::Update,
            'subject_type' => ContributionSubjectType::Event,
            'entity_type' => $event->getMorphClass(),
            'entity_id' => (string) $event->getKey(),
            'proposer_id' => $proposer->id,
            'status' => ContributionRequestStatus::Pending,
        ]);
    }

    foreach (range(1, 6) as $index) {
        $pending = Event::factory()->create([
            'title' => "Budget Pending {$index}",
            'status' => 'pending',
            'institution_id' => (string) $institution->getKey(),
        ]);
        EventSubmission::factory()->for($pending)->create();
    }

    $tenant = urusTenantForSubject($institution);
    activateUrusTenant($institution);
    $this->actingAs($user);

    $budgets = [
        '/dashboard' => 60,
        '/events' => 60,
        '/event-occurrences' => 45,
        '/event-sessions' => 45,
        '/event-registrations' => 50,
        '/event-registration-participants' => 50,
        '/event-attendances' => 40,
        '/event-change-logs' => 40,
        '/events/approvals' => 45,
        '/events/check-in' => 45,
        '/contribution-requests' => 65,
    ];

    foreach ($budgets as $path => $budget) {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        $this->get('/urus/'.$tenant->getKey().$path)->assertSuccessful();
        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual($budget, $path.' query budget exceeded');
    }

    app()->forgetScopedInstances();
    DB::flushQueryLog();
    $this->get('/urus/'.$tenant->getKey().'/dashboard')
        ->assertSuccessful()
        ->assertSee('Budget Pending 1');
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(60);

    app()->forgetScopedInstances();
    DB::flushQueryLog();
    $this->get('/urus/'.$tenant->getKey().'/contribution-requests')
        ->assertSuccessful()
        ->assertSee('Budget Event 1');
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(65);
});

it('renders person and organization urus lists with flat fresh-request query counts', function (): void {
    $user = User::factory()->create();
    $person = Person::factory()->create(['name' => 'Budget Speaker', 'status' => 'verified']);
    addTestMember($person, $user, MemberRole::Owner);

    DB::enableQueryLog();

    foreach (range(1, 12) as $index) {
        $event = Event::factory()->create([
            'title' => "Speaker Budget Event {$index}",
            'status' => 'approved',
            'institution_id' => null,
        ]);
        $event->setPrimaryOrganizer($person);
    }

    $personTenant = urusTenantForSubject($person);
    activateUrusTenant($person);
    $this->actingAs($user);

    $personBudgets = [
        '/dashboard' => 55,
        '/events' => 55,
        '/event-occurrences' => 45,
        '/event-sessions' => 45,
    ];

    foreach ($personBudgets as $path => $budget) {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        $this->get('/urus/'.$personTenant->getKey().$path)->assertSuccessful();
        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual($budget, 'person '.$path.' query budget exceeded');
    }

    app()->forgetScopedInstances();
    DB::flushQueryLog();
    $this->get('/urus/'.$personTenant->getKey().'/events')
        ->assertSuccessful()
        ->assertSee('Speaker Budget Event 1');
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(55);

    Filament\Facades\Filament::setCurrentPanel(null);
    Filament\Facades\Filament::setTenant(null, isQuiet: true);

    $organization = OwnerContext::withOwner(null, fn () => CreateOrganizationAction::make()->handle($user, ['name' => 'Budget Organization']));
    foreach (range(1, 12) as $index) {
        Event::factory()->create([
            'title' => "Organization Budget Event {$index}",
            'status' => 'approved',
            'owner_type' => $organization->getMorphClass(),
            'owner_id' => (string) $organization->getKey(),
        ]);
    }

    $organizationTenant = urusTenantForSubject($organization);
    activateUrusTenant($organization);

    $organizationBudgets = [
        '/dashboard' => 60,
        '/workspace' => 60,
        '/organization' => 45,
        '/events' => 60,
    ];

    foreach ($organizationBudgets as $path => $budget) {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        $this->get('/urus/'.$organizationTenant->getKey().$path)->assertSuccessful();
        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual($budget, 'organization '.$path.' query budget exceeded');
    }

    app()->forgetScopedInstances();
    DB::flushQueryLog();
    $this->get('/urus/'.$organizationTenant->getKey().'/workspace')
        ->assertSuccessful()
        ->assertSee('Organization Budget Event 1');
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(60);
});

it('loads organization workspaces without issuing a separate authorization query for each membership', function (): void {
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

    OwnerContext::withOwner(null, fn () => CreateOrganizationAction::make()->handle($actor, ['name' => 'Initial Workspace']));
    [$initialCount, $initialQueries] = $measure();

    foreach (range(1, 5) as $index) {
        OwnerContext::withOwner(null, fn () => CreateOrganizationAction::make()->handle($actor, ['name' => "Extra Workspace {$index}"]));
    }

    [$expandedCount, $expandedQueries] = $measure();

    expect($initialCount)->toBe(1)
        ->and($expandedCount)->toBe(6)
        ->and($expandedQueries)->toBeLessThanOrEqual($initialQueries);
});

it('counts and pages contribution reviews in sql without materializing every pending request', function (): void {
    $reviewer = User::factory()->create();
    $proposer = User::factory()->create();
    $institution = Institution::factory()->create(['name' => 'Contribution Scale Institution', 'status' => 'verified']);
    $event = Event::factory()->create([
        'title' => 'Bulk Contribution Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'institution_id' => (string) $institution->getKey(),
    ]);
    addTestMember($institution, $reviewer, MemberRole::Admin);

    $now = now();
    $rows = [];

    foreach (range(1, 130) as $index) {
        $rows[] = [
            'id' => (string) Str::uuid(),
            'type' => ContributionRequestType::Update->value,
            'subject_type' => ContributionSubjectType::Event->value,
            'entity_type' => $event->getMorphClass(),
            'entity_id' => (string) $event->getKey(),
            'proposer_id' => (string) $proposer->getKey(),
            'reviewer_id' => null,
            'status' => ContributionRequestStatus::Pending->value,
            'proposed_data' => json_encode(['title' => 'Bulk Update '.$index]),
            'original_data' => json_encode(['title' => $event->title]),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (range(1, 3) as $index) {
        $rows[] = [
            'id' => (string) Str::uuid(),
            'type' => ContributionRequestType::Update->value,
            'subject_type' => ContributionSubjectType::Event->value,
            'entity_type' => $event->getMorphClass(),
            'entity_id' => (string) $event->getKey(),
            'proposer_id' => (string) $reviewer->getKey(),
            'reviewer_id' => null,
            'status' => ContributionRequestStatus::Pending->value,
            'proposed_data' => json_encode(['title' => 'Own Update '.$index]),
            'original_data' => json_encode(['title' => $event->title]),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (range(1, 2) as $index) {
        $rows[] = [
            'id' => (string) Str::uuid(),
            'type' => ContributionRequestType::Create->value,
            'subject_type' => ContributionSubjectType::Institution->value,
            'entity_type' => null,
            'entity_id' => null,
            'proposer_id' => (string) $proposer->getKey(),
            'reviewer_id' => null,
            'status' => ContributionRequestStatus::Pending->value,
            'proposed_data' => json_encode(['name' => 'Bulk Create '.$index]),
            'original_data' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    DB::table('contribution_requests')->insert($rows);

    $tenant = activateUrusTenant($institution);
    $this->actingAs($reviewer);
    $access = app(ContributionReviewAccess::class);

    app()->forgetScopedInstances();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $count = $access->pendingRequestCount((string) $reviewer->getKey());
    $countLog = DB::getQueryLog();
    $countQueries = count($countLog);
    $countRequestQueries = collect($countLog)
        ->filter(static fn (array $entry): bool => str_contains($entry['query'], 'from "contribution_requests"'))
        ->count();

    app()->forgetScopedInstances();
    DB::flushQueryLog();
    $page = $access->pendingRequestIdsPage((string) $reviewer->getKey(), 1, 50);
    $pageLog = DB::getQueryLog();
    $pageQueries = count($pageLog);
    $pageRequestQueries = collect($pageLog)
        ->filter(static fn (array $entry): bool => str_contains($entry['query'], 'from "contribution_requests"'))
        ->count();

    expect($count)->toBe(130)
        ->and($countRequestQueries)->toBe(1)
        ->and($countQueries)->toBeLessThanOrEqual(15)
        ->and($page['ids'])->toHaveCount(50)
        ->and($page['has_more'])->toBeTrue()
        ->and($pageRequestQueries)->toBe(1)
        ->and($pageQueries)->toBeLessThanOrEqual(15)
        ->and(ContributionRequestResource::getNavigationBadge())->toBe('130');

    $this->get('/urus/'.$tenant->getKey().'/contribution-requests')
        ->assertSuccessful()
        ->assertSee('Bulk Contribution Event');
});
