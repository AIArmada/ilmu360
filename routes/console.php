<?php

use App\Shared\Contracts\SearchEngineResolver;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('discovery:refresh-search-health')
    ->everyThirtySeconds()
    ->name('discovery-search-health')
    ->when(static fn (): bool => app(SearchEngineResolver::class)->usesTypesense())
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('discovery:process-search-outbox --limit=250 --prune')
    ->everyMinute()
    ->timezone('UTC')
    ->name('discovery-search-outbox')
    ->when(static fn (): bool => (bool) config('discovery.typesense.outbox_enabled', false))
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('signals:process-inbox --limit=1000')
    ->everyMinute()
    ->timezone('UTC')
    ->name('signals-durable-inbox')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('signals:process-projections')
    ->everyMinute()
    ->timezone('UTC')
    ->name('signals-projections')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('signals:process-report-exports')
    ->everyMinute()
    ->timezone('UTC')
    ->name('signals-report-exports')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('signals:cleanup-report-export-artifacts')
    ->everyMinute()
    ->timezone('UTC')
    ->name('signals-report-export-cleanup')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('signals:process-alerts')
    ->everyFifteenMinutes()
    ->timezone('UTC')
    ->name('signals-alerts')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('signals:prune')
    ->dailyAt('04:15')
    ->timezone('UTC')
    ->name('signals-retention')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('signals:drain-committed-shares')
    ->everyFiveMinutes()
    ->timezone('UTC')
    ->name('committed-share-signals')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('rewards:dispatch-gratitude-digests')
    ->hourly()
    ->timezone('UTC')
    ->name('reward-gratitude-digests')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('referrals:expire-invites')
    ->hourly()
    ->timezone('UTC')
    ->name('referrals-expire-invites')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('rewards:apply-source-corrections')
    ->dailyAt('02:15')
    ->timezone('UTC')
    ->name('reward-source-corrections')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('rewards:expire-point-lots')
    ->dailyAt('03:05')
    ->timezone('UTC')
    ->name('reward-point-lot-expiry')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('app:prune-orphaned-entities')
    ->daily()
    ->timezone('Asia/Kuala_Lumpur')
    ->name('prune-orphaned-entities')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('app:prune-share-cards')
    ->dailyAt('03:30')
    ->timezone('Asia/Kuala_Lumpur')
    ->name('prune-share-cards')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('media-library:clean --delete-orphaned --force')
    ->dailyAt('02:30')
    ->timezone('Asia/Kuala_Lumpur')
    ->name('media-library-clean')
    ->createMutexNameUsing('framework/schedule-media-library-maintenance')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('media-library:regenerate --only-missing --with-responsive-images --force')
    ->weeklyOn(0, '03:00')
    ->timezone('Asia/Kuala_Lumpur')
    ->name('media-library-regenerate-missing')
    ->createMutexNameUsing('framework/schedule-media-library-maintenance')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('horizon:snapshot')
    ->everyFiveMinutes()
    ->timezone('UTC')
    ->name('horizon-snapshot')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('share:dispatch-pending-effects')
    ->everyFiveMinutes()
    ->timezone('UTC')
    ->name('share-pending-effects')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('share:prune-guest-profiles')
    ->dailyAt('03:45')
    ->timezone('UTC')
    ->name('prune-guest-share-profiles')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('affiliates:process-maturity')
    ->dailyAt('01:30')
    ->timezone('UTC')
    ->name('affiliate-commission-maturity')
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('affiliates:process-payouts')
    ->everyFifteenMinutes()
    ->timezone('UTC')
    ->name('affiliate-scheduled-payouts')
    ->onOneServer()
    ->withoutOverlapping();
