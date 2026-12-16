<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

it('uses single-server and overlap protection for all application schedules', function (): void {
    $events = collect(app(Schedule::class)->events())->keyBy('description');

    $names = [
        'signals-durable-inbox',
        'signals-projections',
        'signals-report-exports',
        'signals-report-export-cleanup',
        'signals-alerts',
        'signals-retention',
        'committed-share-signals',
        'reward-gratitude-digests',
        'referrals-expire-invites',
        'reward-source-corrections',
        'reward-point-lot-expiry',
        'prune-orphaned-entities',
        'prune-share-cards',
        'media-library-clean',
        'media-library-regenerate-missing',
        'horizon-snapshot',
        'share-pending-effects',
        'prune-guest-share-profiles',
        'affiliate-commission-maturity',
        'affiliate-scheduled-payouts',
    ];

    foreach ($names as $name) {
        $event = $events->get($name);

        expect($event)->not->toBeNull()
            ->and($event->onOneServer)->toBeTrue()
            ->and($event->withoutOverlapping)->toBeTrue();
    }

    expect($events->get('media-library-clean')->mutexName())
        ->toBe($events->get('media-library-regenerate-missing')->mutexName())
        ->not->toBe($events->get('prune-share-cards')->mutexName());
});
