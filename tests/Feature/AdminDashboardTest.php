<?php

use AIArmada\Events\Data\EventVisibility;
use App\Features\Events\EntryPoints\Filament\Pages\ModerationQueue;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource;
use App\Features\Events\EntryPoints\Filament\Widgets\EventInventoryOverview;
use App\Features\Events\Models\Event;
use App\Features\Events\States\EventStatus\Draft;
use App\Features\Institutions\EntryPoints\Filament\Resources\Institutions\InstitutionResource;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\EntryPoints\Filament\Resources\Persons\PersonResource;
use App\Features\Persons\Models\Person;
use App\Features\Places\EntryPoints\Filament\Resources\Venues\VenueResource;
use App\Features\Places\Models\Venue;
use App\Features\References\EntryPoints\Filament\Resources\References\ReferenceResource;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Admin\EntryPoints\Filament\Pages\AdminDashboard;
use App\Platform\Admin\EntryPoints\Filament\Widgets\StatsOverview;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

/**
 * @return array<int, Stat>
 */
function getDashboardStats(string $widgetClass): array
{
    $widget = app($widgetClass);
    $method = new ReflectionMethod($widget, 'getStats');

    /** @var array<int, Stat> $stats */
    $stats = $method->invoke($widget);

    return $stats;
}

it('renders the admin dashboard with moderation actions before event overview information', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    Livewire::withoutLazyLoading();

    $this->actingAs($administrator)
        ->get(AdminDashboard::getUrl(panel: 'admin'))
        ->assertSuccessful()
        ->assertSeeInOrder([
            'Needs Approval',
            'Events Needing Approval',
            'Persons Needing Approval',
            'Institutions Needing Approval',
            'References Needing Approval',
            'Venues Needing Approval',
            'Event Overview',
            'Upcoming Events',
            'Past Events',
            'Featured Occurrences',
        ])
        ->assertSee(ModerationQueue::getUrl(panel: 'admin').'?tab=pending', false)
        ->assertSee(PersonResource::getUrl('index', panel: 'admin').'?tableFilters[status][value]=pending', false)
        ->assertSee(InstitutionResource::getUrl('index', panel: 'admin').'?tableFilters[status][value]=pending', false)
        ->assertSee(ReferenceResource::getUrl('index', panel: 'admin').'?tableFilters[status][value]=pending', false)
        ->assertSee(VenueResource::getUrl('index', panel: 'admin').'?tableFilters[status][value]=pending', false);
});

it('uses Dashboard as the admin dashboard label in Malay locale', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $this->actingAs($administrator)
        ->get(AdminDashboard::getUrl(panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('Dashboard')
        ->assertDontSee('Papan pemuka');
});

it('allows global admins into the admin home and registered affiliate resources only', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole('admin');

    expect($administrator->can('affiliate.viewAny'))
        ->toBeTrue()
        ->and($administrator->can('affiliate-conversion.update'))
        ->toBeTrue()
        ->and($administrator->can('affiliate.approve'))
        ->toBeTrue()
        ->and($administrator->can('affiliate.reviewEvidence'))
        ->toBeTrue()
        ->and($administrator->can('affiliate-fraud-signal.viewAny'))
        ->toBeTrue()
        ->and($administrator->can('affiliate-fraud-signal.view'))
        ->toBeTrue()
        ->and($administrator->can('affiliate-payout.viewAny'))
        ->toBeTrue()
        ->and($administrator->can('affiliate-payout.view'))
        ->toBeTrue()
        ->and($administrator->can('affiliate-payout.create'))
        ->toBeFalse()
        ->and($administrator->can('affiliate-payout.delete'))
        ->toBeFalse()
        ->and($administrator->can('affiliate-fraud-signal.create'))
        ->toBeFalse()
        ->and($administrator->can('affiliate-fraud-signal.delete'))
        ->toBeFalse()
        ->and($administrator->can('affiliate.create'))
        ->toBeFalse()
        ->and($administrator->can('affiliate.delete'))
        ->toBeFalse();

    $this->actingAs($administrator)
        ->get(AdminDashboard::getUrl(panel: 'admin'))
        ->assertSuccessful()
        ->assertDontSee('affiliate-portal.css');

    $resources = Filament::getPanel('admin')->getResources();
    $affiliateResources = array_values(array_filter(
        $resources,
        static fn (string $resource): bool => str_starts_with($resource, 'AIArmada\\FilamentAffiliates\\') && str_contains($resource, '\\Resources\\'),
    ));

    expect($affiliateResources)->not->toBeEmpty();

    foreach ($affiliateResources as $resource) {
        $this->actingAs($administrator)
            ->get($resource::getUrl('index', panel: 'admin'))
            ->assertSuccessful()
            ->assertDontSee('affiliate-portal.css');
    }

    $member = User::factory()->create();

    $this->actingAs($member)
        ->get(AdminDashboard::getUrl(panel: 'admin'))
        ->assertForbidden();

    foreach ($affiliateResources as $resource) {
        $this->actingAs($member)
            ->get($resource::getUrl('index', panel: 'admin'))
            ->assertForbidden();
    }
});

it('renders the admin event edit page without missing dashboard navigation routes', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $event = Event::factory()->create(['status' => Draft::class]);

    $this->actingAs($administrator)
        ->get(EventResource::getUrl('edit', ['record' => $event], panel: 'admin'))
        ->assertSuccessful();
});

it('computes approval and event overview dashboard stats from the intended datasets', function () {
    Event::factory()->count(2)->create([
        'status' => 'pending',
        'visibility' => EventVisibility::Private,
    ]);

    Person::factory()->create([
        'status' => 'pending',
    ]);

    Institution::factory()->create([
        'status' => 'pending',
    ]);

    Reference::factory()->create([
        'status' => 'pending',
    ]);

    Venue::factory()->create([
        'status' => 'pending',
    ]);

    Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => Carbon::now()->addDay(),
    ]);

    Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => Carbon::now()->subDay(),
    ]);

    $featuredEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => Carbon::now()->addDays(2),
    ]);
    $featuredEvent->occurrences()->update(['is_featured' => true]);

    $approvalStats = getDashboardStats(StatsOverview::class);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $overviewStats = getDashboardStats(EventInventoryOverview::class);

        expect(DB::getQueryLog())->toHaveCount(2);
    } finally {
        DB::disableQueryLog();
    }

    expect(collect($approvalStats)->map(fn (Stat $stat): array => [
        'label' => (string) $stat->getLabel(),
        'value' => (int) $stat->getValue(),
        'url' => $stat->getUrl(),
    ])->all())->toBe([
        [
            'label' => 'Events Needing Approval',
            'value' => 2,
            'url' => ModerationQueue::getUrl(panel: 'admin').'?tab=pending',
        ],
        [
            'label' => 'Persons Needing Approval',
            'value' => 1,
            'url' => PersonResource::getUrl('index', panel: 'admin').'?tableFilters[status][value]=pending',
        ],
        [
            'label' => 'Institutions Needing Approval',
            'value' => 1,
            'url' => InstitutionResource::getUrl('index', panel: 'admin').'?tableFilters[status][value]=pending',
        ],
        [
            'label' => 'References Needing Approval',
            'value' => 1,
            'url' => ReferenceResource::getUrl('index', panel: 'admin').'?tableFilters[status][value]=pending',
        ],
        [
            'label' => 'Venues Needing Approval',
            'value' => 1,
            'url' => VenueResource::getUrl('index', panel: 'admin').'?tableFilters[status][value]=pending',
        ],
    ])
        ->and(collect($overviewStats)->map(fn (Stat $stat): array => [
            'label' => (string) $stat->getLabel(),
            'value' => (int) $stat->getValue(),
        ])->all())->toBe([
            [
                'label' => 'Upcoming Events',
                'value' => 2,
            ],
            [
                'label' => 'Past Events',
                'value' => 1,
            ],
            [
                'label' => 'Featured Occurrences',
                'value' => 1,
            ],
        ]);
});

it('returns zero event inventory counts when no public events are active', function (): void {
    Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Private,
        'starts_at' => now()->addDay(),
    ]);

    expect(collect(getDashboardStats(EventInventoryOverview::class))->map(fn (Stat $stat): int => (int) $stat->getValue())->all())
        ->toBe([0, 0, 0]);
});
