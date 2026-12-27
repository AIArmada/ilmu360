<?php

use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalSegmentResource;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DataHealth;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\EventExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportOperations;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use App\Features\Events\Api\ProductSignalsInsights;
use App\Features\Events\EntryPoints\Filament\Pages\ProductSignals;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

it('shows clearer guidance on the signal segment create form', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $this->actingAs($administrator)
        ->get(SignalSegmentResource::getUrl('create'))
        ->assertSuccessful()
        ->assertSee('Create a reusable audience group for reports, saved filters, and comparisons.')
        ->assertSee('Segment name')
        ->assertSee('Slug / internal key')
        ->assertSee('How rules should match')
        ->assertSee('Match every rule (AND)')
        ->assertSee('Choose a common field or type your own custom properties.* key.')
        ->assertSee('Add rule')
        ->assertSee('properties.checkout.gateway', false)
        ->assertSee('properties.goal_slug', false);
});

it('shows clearer guidance on the signal goal create form', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $this->actingAs($administrator)
        ->get(SignalGoalResource::getUrl('create'))
        ->assertSuccessful()
        ->assertSee('Define the event that counts as success, then add optional rules to narrow it down.')
        ->assertSee('Website or app')
        ->assertSee('Event name to count')
        ->assertSee('Event category (optional)')
        ->assertSee('Choose a common event name or type the exact event you want this goal to count.')
        ->assertSee('affiliate.conversion.recorded', false)
        ->assertSee('auth.login', false)
        ->assertSee('acquisition', false)
        ->assertSee('Add rule');
});

it('shows clearer wording on the signal segment index page', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $this->actingAs($administrator)
        ->get(SignalSegmentResource::getUrl('index'))
        ->assertSuccessful()
        ->assertSee('Audience Segments')
        ->assertSee('Group visitors or sessions with reusable rules for reports, filters, and comparisons.')
        ->assertSee('Segment name')
        ->assertSee('Internal key')
        ->assertSee('Rule match')
        ->assertSee('Rules')
        ->assertSee('No audience segments yet')
        ->assertSee('Create your first reusable audience group to filter reports and compare visitor behavior.')
        ->assertSee('New audience segment');
});

it('shows clearer wording on the signal goal index page', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $this->actingAs($administrator)
        ->get(SignalGoalResource::getUrl('index'))
        ->assertSuccessful()
        ->assertSee('Goals')
        ->assertSee('Track the events that count as success for dashboards, funnels, and alerts.')
        ->assertSee('Goal name')
        ->assertSee('Type')
        ->assertSee('Event name')
        ->assertSee('Website / app')
        ->assertSee('No goals yet')
        ->assertSee('Create your first success event definition so dashboards and funnels can measure it.')
        ->assertSee('New goal');
});

it('shows clearer guidance on the saved report funnel builder', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $savedReport = SavedSignalReport::withoutEvents(fn (): SavedSignalReport => SavedSignalReport::query()->create([
        'tracked_property_id' => null,
        'signal_segment_id' => null,
        'name' => 'Journey Funnel',
        'slug' => 'journey-funnel',
        'report_type' => 'conversion_funnel',
        'filters' => null,
        'settings' => [
            'funnel_steps' => [],
        ],
        'is_shared' => false,
        'owner_type' => null,
        'owner_id' => null,
    ]));

    $this->actingAs($administrator)
        ->get(SavedSignalReportResource::getUrl('edit', ['record' => $savedReport]))
        ->assertSuccessful()
        ->assertSee('Build the journey step by step using an existing goal, a page route, a simple event name, or a detailed event rule.')
        ->assertSee('Funnel steps')
        ->assertSee('Each step is one milestone in the journey you want to measure. Leave this empty to use the starter funnel template.')
        ->assertSee('Add step');
});

it('gates native analytics and the host product dashboard in the admin panel', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');
    $this->actingAs($administrator);
    $this->get(EventExplorer::getUrl(panel: 'admin'))->assertSuccessful();
    $this->get(ReportOperations::getUrl(panel: 'admin'))->assertSuccessful();
    $this->get(ProductSignals::getUrl(panel: 'admin'))->assertSuccessful()
        ->assertSee('Discovery &amp; Moderation Scorecard', false)
        ->assertSee(EventExplorer::getUrl(['preset' => 'mobile-screens'], panel: 'admin'), false)
        ->assertSee(EventExplorer::getUrl(['preset' => 'client-activity'], panel: 'admin'), false)
        ->assertSee(EventExplorer::getUrl(['preset' => 'client-versions'], panel: 'admin'), false)
        ->assertSee(DataHealth::getUrl(panel: 'admin'), false)
        ->assertDontSee('Recent Product Events')
        ->assertDontSee('Client Origins');

    $member = User::factory()->create();
    $member->assignRole('admin');
    $this->actingAs($member);
    $this->get(ProductSignals::getUrl(panel: 'admin'))->assertForbidden();
});

it('limits the product scorecard to relevant discovery observations and positive moderation durations', function (): void {
    $property = TrackedProperty::query()->firstOrFail();
    $occurredAt = now()->subHour();
    foreach ([
        ['search.executed', ['result_count' => 0, 'surface' => 'events', 'filter_keys' => ['district']], $occurredAt],
        ['listing.filtered', ['result_count' => 4, 'surface' => 'events', 'filter_keys' => ['district']], $occurredAt->copy()->addMinute()],
        ['custom.mobile.screen', ['screen' => 'catalog'], now()],
    ] as [$name, $properties, $time]) {
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id,
            'event_name' => $name,
            'event_category' => 'engagement',
            'consent_basis' => 'anonymous',
            'properties' => $properties,
            'property_types' => array_map(
                static fn (mixed $value): string => is_int($value) || is_float($value) ? 'number' : (is_array($value) ? 'array' : 'string'),
                $properties,
            ),
            'occurred_at' => $time,
        ]);
    }

    $publishedAt = now()->subMinute();
    $event = Event::factory()->create(['published_at' => $publishedAt]);
    EventSubmission::factory()->create(['event_id' => $event->id, 'submitted_at' => $publishedAt->copy()->subMinutes(30)]);

    $negative = Event::factory()->create(['published_at' => $publishedAt]);
    EventSubmission::factory()->create(['event_id' => $negative->id, 'submitted_at' => $publishedAt->copy()->addMinutes(15)]);
    $historical = Event::factory()->create(['published_at' => now()->subDays(31)]);
    EventSubmission::factory()->create(['event_id' => $historical->id, 'submitted_at' => now()->subDays(32)]);

    $report = app(ProductSignalsInsights::class)->dashboard(limit: 2);
    expect($report['search_to_result'])->toBe(['searches' => 2, 'with_results' => 1, 'rate' => 50.0])
        ->and($report['zero_result_filters'])->toBe([['key' => 'events · district', 'count' => 1]])
        ->and($report['moderation_minutes'])->toBe(['median' => 30.0, 'p90' => 30.0])
        ->and($report)->not->toHaveKeys(['summary', 'origin_breakdown', 'platform_breakdown', 'transport_breakdown', 'recent_events']);
});

it('bounds moderation observations to the requested reporting window and sample limit', function (): void {
    foreach ([10, 20, 60] as $minutes) {
        $publishedAt = now()->subMinute();
        $event = Event::factory()->create(['published_at' => $publishedAt]);
        EventSubmission::factory()->create(['event_id' => $event->id, 'submitted_at' => $publishedAt->subMinutes($minutes)]);
    }

    expect(app(ProductSignalsInsights::class)->dashboard(days: 1, limit: 2)['moderation_minutes'])
        ->toBe(['median' => 10.0, 'p90' => 20.0]);
});
