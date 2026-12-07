<?php

use AIArmada\Communications\Contracts\QuietHoursResolver;
use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

it('uses the canonical quiet hours window for persisted recipient preferences', function (): void {
    $user = User::factory()->create(['timezone' => 'Asia/Kuala_Lumpur']);
    Sanctum::actingAs($user);

    $this->putJson('/api/v1/notification-settings', [
        'settings' => [
            'timezone' => 'Asia/Kuala_Lumpur',
            'quiet_hours_start' => '22:30',
            'quiet_hours_end' => '06:30',
            'channels' => ['in_app', 'email', 'push'],
        ],
    ])->assertOk();

    $resolver = app(QuietHoursResolver::class);
    $type = $user->getMorphClass();
    $id = (string) $user->getKey();

    try {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07T06:30:00+08:00'));

        expect($resolver->isInQuietHours($type, $id))->toBeTrue()
            ->and($resolver->nextAllowedAt($type, $id))->toBe('2026-12-07T06:30:01+08:00');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07T06:30:01+08:00'));

        expect($resolver->isInQuietHours($type, $id))->toBeFalse()
            ->and($resolver->nextAllowedAt($type, $id))->toBeNull()
            ->and($resolver->isInQuietHours(null, null))->toBeFalse()
            ->and($resolver->nextAllowedAt(null, null))->toBeNull()
            ->and($resolver->isInQuietHours(DateTimeZone::class, $id))->toBeFalse();
    } finally {
        CarbonImmutable::setTestNow();
    }
});
