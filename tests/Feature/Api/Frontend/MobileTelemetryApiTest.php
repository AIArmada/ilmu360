<?php

declare(strict_types=1);

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

it('exposes only the shared Signals batch collector for native telemetry', function (): void {
    expect(Route::has('signals.collect.browser-batch'))->toBeTrue()
        ->and(Route::has('api.client.mobile-telemetry.consent'))->toBeTrue()
        ->and(Route::has('api.client.mobile-telemetry.store'))->toBeFalse()
        ->and(Route::has('api.client.forms.mobile-telemetry'))->toBeFalse()
        ->and(RateLimiter::limiter('mobile-telemetry'))->toBeNull();
});
