<?php

declare(strict_types=1);

use App\Features\ShareTracking\Api\ShareTrackingContract;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;

it('removes the pass-through share tracking wrapper and unused null object', function (): void {
    expect(file_exists(app_path('Services/ShareTrackingService.php')))->toBeFalse()
        ->and(file_exists(app_path('Contracts/NullShareTrackingService.php')))->toBeFalse();
});

it('resolves the singleton share tracking contract with canonical providers and channels', function (): void {
    $contract = app(ShareTrackingContract::class);

    expect($contract)->toBeInstanceOf(AffiliatesShareTrackingService::class)
        ->and(app(ShareTrackingContract::class))->toBe($contract)
        ->and($contract)->toBeInstanceOf(ShareTrackingContract::class)
        ->and($contract->supportedProviders())->toBe([
            'whatsapp',
            'telegram',
            'threads',
            'facebook',
            'x',
            'instagram',
            'tiktok',
            'email',
        ])
        ->and($contract->supportedChannels())->toBe([
            'whatsapp',
            'telegram',
            'threads',
            'facebook',
            'x',
            'instagram',
            'tiktok',
            'email',
            'copy_link',
            'native_share',
        ]);
});
