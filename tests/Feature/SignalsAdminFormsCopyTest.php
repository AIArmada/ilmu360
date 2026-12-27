<?php

use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\DataHealth;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\EventExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportOperations;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use App\Features\Events\Api\ProductSignalsInsights;
use App\Features\Events\EntryPoints\Filament\Pages\ProductSignals;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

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
            'properties' => $properties,
            'occurred_at' => $time,
            'consent_basis' => ConsentBasis::Anonymous->value,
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
