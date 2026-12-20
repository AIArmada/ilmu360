<?php

declare(strict_types=1);

namespace App\Features\Prayer\Services;

use App\Features\Prayer\Api\MonthlyPrayerTimesProvider;
use App\Features\Prayer\Api\PrayerQuery;
use App\Features\Prayer\Api\PrayerTimesProvider;
use App\Features\Prayer\Api\PrayerZoneResolver;
use App\Features\Prayer\Persistence\PrayerMappingMetrics;
use Illuminate\Support\Facades\Log;

final class PrayerProviderRegistry implements \App\Features\Prayer\Api\PrayerProviderRegistry
{
    /**
     * @return list<PrayerTimesProvider>
     */
    public function orderedFor(string $countryCode): array
    {
        $countryCode = strtoupper(trim($countryCode));
        $order = config("prayer.providers.{$countryCode}");

        if (! is_array($order)) {
            Log::warning('No prayer provider mapping for country; using global default.', [
                'country' => $countryCode,
            ]);

            app(PrayerMappingMetrics::class)->record($countryCode);

            $order = config('prayer.providers_default', []);
        }

        $map = config('prayer.provider_map', []);
        $providers = [];

        foreach ($order as $key) {
            $class = is_array($map) ? ($map[$key] ?? null) : null;

            if (! is_string($class) || ! class_exists($class)) {
                continue;
            }

            $provider = app($class);

            if ($provider instanceof PrayerTimesProvider && $provider->supports($countryCode)) {
                $providers[] = $provider;
            }
        }

        return $providers;
    }

    /**
     * @return list<PrayerTimesProvider>
     */
    public function allProviders(): array
    {
        $map = config('prayer.provider_map', []);
        $providers = [];

        if (! is_array($map)) {
            return [];
        }

        foreach ($map as $class) {
            if (! is_string($class) || ! class_exists($class)) {
                continue;
            }

            $provider = app($class);

            if ($provider instanceof PrayerTimesProvider) {
                $providers[] = $provider;
            }
        }

        return $providers;
    }

    public function zoneResolverFor(string $countryCode): PrayerZoneResolver
    {
        $countryCode = strtoupper(trim($countryCode));
        $map = config('prayer.zone_resolvers', []);
        $class = is_array($map) ? ($map[$countryCode] ?? null) : null;

        if (is_string($class) && class_exists($class)) {
            $resolver = app($class);

            if ($resolver instanceof PrayerZoneResolver) {
                return $resolver;
            }
        }

        $default = config('prayer.zone_resolver_default', NullZoneResolver::class);

        if (is_string($default) && class_exists($default)) {
            $resolver = app($default);

            if ($resolver instanceof PrayerZoneResolver) {
                return $resolver;
            }
        }

        return new NullZoneResolver;
    }

    /**
     * @return array{ummah: string|null, madhab: string|null}
     */
    public function methodsFor(string $countryCode): array
    {
        $countryCode = strtoupper(trim($countryCode));
        $methods = config("prayer.methods.{$countryCode}", config('prayer.methods.default', []));

        if (! is_array($methods)) {
            return ['ummah' => null, 'madhab' => null];
        }

        $ummah = $methods['ummah'] ?? null;
        $madhab = $methods['madhab'] ?? null;

        return [
            'ummah' => is_string($ummah) ? $ummah : null,
            'madhab' => is_string($madhab) ? $madhab : null,
        ];
    }

    public function timezoneFor(string $countryCode): string
    {
        return (string) config(
            'prayer.country_timezones.'.strtoupper(trim($countryCode)),
            config('prayer.country_timezone_default', 'UTC'),
        );
    }

    public function canonicalZoneQuery(string $countryCode, string $zone, string $date): PrayerQuery
    {
        $countryCode = strtoupper(trim($countryCode));
        $zone = strtoupper(trim($zone));
        $coords = $this->zoneResolverFor($countryCode)->coordsForZone($zone);

        return new PrayerQuery(
            $countryCode,
            $date,
            $this->timezoneFor($countryCode),
            $coords['lat'] ?? null,
            $coords['lng'] ?? null,
            $zone,
        );
    }

    public function primaryMonthlyKey(string $countryCode): ?string
    {
        foreach ($this->orderedFor($countryCode) as $provider) {
            if ($provider instanceof MonthlyPrayerTimesProvider) {
                return $provider->key();
            }
        }

        return null;
    }
}
