<?php

declare(strict_types=1);

use App\Features\Events\Api\AdminEventModeration;
use App\Features\Events\Api\EventDirectoryProjectionProvider;
use App\Features\Events\Api\EventRegistrationNotifications;
use App\Features\Registration\Api\RegistrationConfirmationFactsReader;
use App\Features\Registration\Api\RegistrationNotificationAudience;
use App\Features\ShareTracking\Api\ActiveGuestClaimants;
use App\Features\ShareTracking\Api\ShareTrackingAnalytics;

it('keeps corrected cross-feature contracts pure and free of mutable Eloquent types', function (): void {
    $interfaces = [
        AdminEventModeration::class,
        EventDirectoryProjectionProvider::class,
        EventRegistrationNotifications::class,
        RegistrationConfirmationFactsReader::class,
        RegistrationNotificationAudience::class,
        ActiveGuestClaimants::class,
        ShareTrackingAnalytics::class,
    ];

    foreach ($interfaces as $interface) {
        $reflection = new ReflectionClass($interface);
        expect($reflection->isInterface())->toBeTrue();

        foreach ($reflection->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (! $type instanceof ReflectionNamedType) {
                    continue;
                }

                expect($type->getName())->not->toStartWith('Illuminate\\')
                    ->not->toStartWith('App\\Features\\Registration\\Models\\')
                    ->not->toStartWith('App\\Features\\Events\\Models\\');
            }

            $type = $method->getReturnType();
            if ($type instanceof ReflectionNamedType) {
                expect($type->getName())->not->toStartWith('Illuminate\\');
            }
        }
    }
});

it('does not expose cross-feature ORM ports from feature APIs', function (): void {
    $ports = glob(dirname(__DIR__, 3).'/app/Features/*/Api/Orm', GLOB_ONLYDIR);

    expect($ports === false ? [] : $ports)->toBeEmpty();
});
