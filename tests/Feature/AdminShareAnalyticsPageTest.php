<?php

use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\EventExplorer;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\LiveActivityReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\PageViewsReport;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use App\Features\Events\EntryPoints\Filament\Pages\ProductSignals;
use App\Features\Events\Models\Event;
use App\Features\ShareTracking\EntryPoints\Filament\Pages\ShareAnalytics;
use App\Features\ShareTracking\Services\Analytics\AdminShareAnalyticsService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    config(['share-tracking.reporting.reporting_start' => '2026-10-01']);
});

it('registers the signals reports inside the admin panel', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');
    $trackedProperty = TrackedProperty::query()->firstOrFail();

    SignalEvent::query()->create([
        'tracked_property_id' => $trackedProperty->id,
        'signal_session_id' => null,
        'signal_identity_id' => null,
        'occurred_at' => now(),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/dashboard',
        'url' => url('/dashboard'),
        'currency' => 'MYR',
        'revenue_minor' => 0,
        'properties' => null,
        'property_types' => null,
    ]);

    $this->actingAs($administrator)
        ->get(PageViewsReport::getUrl(panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('Page Views');
});

it('renders the admin share analytics page', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $this->actingAs($administrator)
        ->get(ShareAnalytics::getUrl(panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('Share Analytics')
        ->assertSee('Provider Breakdown')
        ->assertSee('Top Sharers')
        ->assertSee('Top Links');
});

it('shows the configured reporting start as the measurement status', function () {
    config(['share-tracking.reporting.reporting_start' => '2026-10-16']);
    app()->setLocale('en');

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $this->actingAs($administrator)
        ->get(ShareAnalytics::getUrl(panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('Measurement status')
        ->assertSee('Measurement active since 2026-10-16');
});

it('shows not configured and withholds share measurements without a reporting start', function () {
    config(['share-tracking.reporting.reporting_start' => null]);
    app()->setLocale('ms');

    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $report = app(AdminShareAnalyticsService::class)->dashboard($administrator);

    expect($report['summary'])->toBe([
        'affiliates' => 0,
        'shared_links' => 0,
        'outbound_shares' => 0,
        'visits' => 0,
        'distinct_browsers' => 0,
        'signups' => 0,
        'event_registrations' => 0,
        'event_checkins' => 0,
        'event_submissions' => 0,
        'total_outcomes' => 0,
    ]);

    $this->actingAs($administrator)
        ->get(ShareAnalytics::getUrl(panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('Status pengukuran')
        ->assertSee('Belum dikonfigurasi')
        ->assertSee('Pelaporan belum dikonfigurasikan. Pengukuran akan dipaparkan selepas operator mengisytiharkan tarikh mula pelaporan.');
});

it('renders native client platform and version breakdowns in the admin explorer', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');
    $property = TrackedProperty::query()->firstOrFail();
    $date = now($property->timezone ?? 'UTC')->toDateString();

    foreach ([
        ['ios', '1.2.3', 'catalog'],
        ['ipados', '2.0.0', 'discovery'],
    ] as [$platform, $version, $screen]) {
        SignalEvent::query()->create([
            'tracked_property_id' => $property->id,
            'occurred_at' => now(),
            'event_name' => 'custom.mobile.screen',
            'event_category' => 'screen_view',
            'properties' => [
                'client_origin' => 'mobile',
                'client_platform' => $platform,
                'app_version' => $version,
                'screen' => $screen,
            ],
        ]);
    }

    $report = SavedSignalReport::withoutEvents(fn (): SavedSignalReport => SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Native client versions',
        'slug' => 'native-client-versions',
        'report_type' => 'event_explorer',
        'settings' => [
            'metric' => 'count',
            'event_names' => ['custom.mobile.screen'],
            'dimensions' => ['client_platform', 'app_version'],
        ],
        'is_shared' => true,
        'owner_type' => null,
        'owner_id' => null,
    ]));

    $this->actingAs($administrator)
        ->get(EventExplorer::getUrl([
            'savedReportId' => $report->getKey(),
            'trackedPropertyId' => $property->id,
            'dateFrom' => $date,
            'dateTo' => $date,
        ], panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('client platform:')
        ->assertSee('app version:')
        ->assertSee('ios')
        ->assertSee('ipados')
        ->assertSee('1.2.3')
        ->assertSee('2.0.0');
});

it('does not expose the product scorecard to unauthorised users', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(ProductSignals::getUrl(panel: 'admin'))
        ->assertForbidden();
});

it('shows copy link activity on the admin share analytics page', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $sharer = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $trackingToken = $this->actingAs($sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk()
        ->json('tracking_token');

    $this->actingAs($sharer)
        ->postJson(route('share.track'), [
            'provider' => 'copy_link',
            'tracking_token' => $trackingToken,
        ])
        ->assertNoContent();

    $this->actingAs($administrator)
        ->get(ShareAnalytics::getUrl(panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('Copy Link');
});

it('shows threads activity on the admin share analytics page', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole('super_admin');

    $sharer = User::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
    ]);

    $trackingToken = $this->actingAs($sharer)
        ->getJson(route('share.payload', [
            'url' => route('events.show', $event),
            'text' => 'Share this event',
            'title' => $event->title,
        ]))
        ->assertOk()
        ->json('tracking_token');

    $this->actingAs($sharer)
        ->postJson(route('share.track'), [
            'provider' => 'threads',
            'tracking_token' => $trackingToken,
        ])
        ->assertNoContent();

    $this->actingAs($administrator)
        ->get(ShareAnalytics::getUrl(panel: 'admin'))
        ->assertSuccessful()
        ->assertSee('Threads');
});

it('resolves a single global tracked property for all surfaces', function () {
    $property = TrackedProperty::query()->firstOrFail();
    $default = TrackedProperty::query()
        ->withoutOwnerScope()
        ->whereNull('owner_type')
        ->whereNull('owner_id')
        ->where('slug', (string) config('signals.integrations.browser.tracked_property.slug', 'ilmu360'))
        ->first();

    expect($default)->not->toBeNull()
        ->and($default?->getKey())->toBe($property->getKey())
        ->and($default?->slug)->toBe('ilmu360');
});

it('renders native live activity timestamps in the viewer timezone', function () {
    $administrator = User::factory()->create(['timezone' => 'UTC']);
    $administrator->assignRole('super_admin');
    $property = TrackedProperty::query()->firstOrFail();
    $occurredAt = CarbonImmutable::now('UTC')->subDay()->setTime(10, 0);

    SignalEvent::query()->create([
        'tracked_property_id' => $property->id,
        'occurred_at' => $occurredAt,
        'event_name' => 'search.executed',
        'event_category' => 'search',
        'path' => '/live-activity-timezone-check',
        'properties' => ['client_origin' => 'web'],
    ]);

    $url = LiveActivityReport::getUrl(['trackedPropertyId' => $property->id], panel: 'admin');

    $this->actingAs($administrator)
        ->get($url)
        ->assertSuccessful()
        ->assertSee('live-activity-timezone-check')
        ->assertSee('10:00 AM');

    $administrator->update(['timezone' => 'Asia/Tokyo']);

    $this->actingAs($administrator)
        ->get($url)
        ->assertSuccessful()
        ->assertSee('live-activity-timezone-check')
        ->assertSee('7:00 PM');
});

it('denies analytics dashboard access to a non-administrator', function (): void {
    $user = User::factory()->create();

    expect(fn () => app(AdminShareAnalyticsService::class)->dashboard($user))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
});
