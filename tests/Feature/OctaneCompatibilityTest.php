<?php

use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\PageViewsReport;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\SignalsDashboard;
use AIArmada\FilamentSignals\FilamentSignalsPlugin;
use App\Platform\Cache\ResetDiscoveryCacheMemo;
use App\Platform\Media\AuditedMediaObserver;
use App\Platform\Time\ResetPresentationTimeState;
use App\Providers\Filament\AdminPanelProvider;
use App\Shared\Cache\DiscoveryCache;
use Filament\Panel;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Listeners\CollectGarbage;
use Laravel\Octane\Listeners\DisconnectFromDatabases;

it('has octane reset listeners configured for long-lived workers', function () {
    $listeners = config('octane.listeners.'.OperationTerminated::class);

    expect($listeners)
        ->toBeArray()
        ->toContain(ResetPresentationTimeState::class)
        ->toContain(DisconnectFromDatabases::class)
        ->toContain(CollectGarbage::class);
});

it('enables permission reset listener in octane mode by default', function () {
    expect(config('permission.register_octane_reset_listener'))->toBeTrue();
});

it('registers octane commands', function () {
    $artisanCommands = collect(app(Kernel::class)->all());

    expect($artisanCommands->keys())
        ->toContain('octane:start')
        ->toContain('octane:stop')
        ->toContain('octane:status');
});

it('uses the package plugin with static config to include the signals dashboard in admin', function () {
    expect(config('filament-signals.features.dashboard'))->toBeTrue();

    $provider = new AdminPanelProvider(app());
    $panel = $provider->panel(new Panel);

    expect(collect($panel->getPlugins())->contains(
        static fn (mixed $plugin): bool => $plugin instanceof FilamentSignalsPlugin
    ))->toBeTrue()
        ->and($panel->getPages())->toContain(PageViewsReport::class)
        ->and($panel->getPages())->toContain(SignalsDashboard::class);
});

it('does not globally share blaze runtime state in the view factory', function () {
    expect(view()->getShared())->not->toHaveKey('__blaze');
});

it('stores audited media transient snapshots in weak maps', function () {
    $reflection = new ReflectionClass(AuditedMediaObserver::class);

    expect($reflection->getProperty('pendingUpdateSnapshots')->getType()?->getName())->toBe(WeakMap::class)
        ->and($reflection->getProperty('pendingDeleteSnapshots')->getType()?->getName())->toBe(WeakMap::class);
});

it('resets mutable timezone and Carbon locale between worker operations', function (): void {
    config()->set('app.locale', 'en');
    FilamentTimezone::set('Asia/Tokyo');
    Carbon::setLocale('ms');

    try {
        app(ResetPresentationTimeState::class)->handle();

        expect(FilamentTimezone::get())->not->toBe('Asia/Tokyo')
            ->and(Carbon::getLocale())->toBe('en');
    } finally {
        FilamentTimezone::set();
        Carbon::setLocale((string) config('app.locale'));
    }
});

it('clears the discovery generation memo at request termination', function (): void {
    expect(config('octane.listeners.'.RequestTerminated::class))->toContain(ResetDiscoveryCacheMemo::class);

    $cache = Mockery::mock(DiscoveryCache::class);
    $cache->shouldReceive('resetRequestMemo')->once();
    app()->instance(DiscoveryCache::class, $cache);

    app(ResetDiscoveryCacheMemo::class)->handle();
});
