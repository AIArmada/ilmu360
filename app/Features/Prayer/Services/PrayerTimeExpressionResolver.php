<?php

namespace App\Features\Prayer\Services;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\ResolvesEventTimeExpression;
use AIArmada\Events\Data\EventTimeExpressionData;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\PrayerProviderRegistry;
use App\Features\Prayer\Api\PrayerQuery;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\Prayer\Api\ResolvePrayerAnchorAction;
use App\Features\Prayer\Support\PrayerLocation;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Throwable;

readonly class PrayerTimeExpressionResolver implements ResolvesEventTimeExpression
{
    public function __construct(
        private ResolvePrayerAnchorAction $anchors,
        private PrayerProviderRegistry $providers,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function resolve(EventTimeExpressionData $expression, array $context = []): ?DateTimeInterface
    {
        if ($expression->anchorType !== 'prayer' || $expression->anchorCode === null) {
            return null;
        }

        $prayerReference = PrayerReference::tryFrom($expression->anchorCode);

        if ($prayerReference === null) {
            return null;
        }

        $event = app(EventAuthoring::class)->eventPrayerScope($expression->eventId);

        if ($event === null) {
            return null;
        }

        $offsetMinutes = abs($expression->offsetMinutes ?? 0);
        $signedMinutes = $expression->relation === 'before' ? -$offsetMinutes : $offsetMinutes;

        $provenance = is_array($expression->metadata) ? ($expression->metadata['prayer'] ?? null) : null;

        if (is_array($provenance) && config('prayer.enabled')) {
            $scoped = $this->resolveFromProvenance($expression, $event, $provenance, $prayerReference, $signedMinutes);

            if ($scoped instanceof CarbonImmutable) {
                return $scoped;
            }
        }

        return $expression->resolvedStartsAt;
    }

    /**
     * @param  array{timezone: string, venue_id: string|null, institution_id: string|null, persisted_address_id: string|null}  $event
     * @param  array<string, mixed>  $provenance
     */
    private function resolveFromProvenance(EventTimeExpressionData $expression, array $event, array $provenance, PrayerReference $prayerReference, int $signedMinutes): ?CarbonImmutable
    {
        $date = app(EventAuthoring::class)->normalizePrayerDateString($provenance['prayer_date'] ?? null);

        if ($date === null) {
            return null;
        }

        $scope = OwnerContext::withOwner(null, fn (): array => $this->resolveScope($expression, $event, $provenance));

        $inputs = PrayerLocation::fromAddress($scope['address']);

        $countryCode = is_string($provenance['country'] ?? null) ? strtoupper(trim($provenance['country'])) : '';

        if (preg_match('/^[A-Z]{2}$/', $countryCode) !== 1) {
            return null;
        }

        $resolver = $this->providers->zoneResolverFor($countryCode);

        $zone = $provenance['zone'] ?? null;
        $zone = is_string($zone) && trim($zone) !== '' ? trim($zone) : null;

        [$latitude, $longitude] = $this->provenanceCoords($provenance);

        if ($zone === null) {
            $resolved = $resolver->resolve(
                $inputs['latitude'],
                $inputs['longitude'],
                $inputs['stateCode'],
                $inputs['districtCandidates'],
            );
            $zone = $resolved['zone'];
            $latitude ??= $resolved['lat'];
            $longitude ??= $resolved['lng'];
        }

        $latitude ??= $inputs['latitude'];
        $longitude ??= $inputs['longitude'];

        if (($latitude === null || $longitude === null) && $zone !== null) {
            $representatives = $resolver->coordsForZone($zone);
            $latitude ??= $representatives['lat'] ?? null;
            $longitude ??= $representatives['lng'] ?? null;
        }

        $methods = $this->providers->methodsFor($countryCode);

        try {
            $anchor = $this->anchors->handle(
                new PrayerQuery(
                    $countryCode,
                    $date,
                    $scope['timezone'],
                    $latitude,
                    $longitude,
                    $zone,
                    $methods['ummah'],
                    $methods['madhab'],
                ),
                $prayerReference,
                false,
            );
        } catch (Throwable) {
            return null;
        }

        if (! is_array($anchor)) {
            return null;
        }

        try {
            $instant = CarbonImmutable::parse($anchor['instant'], 'UTC');
        } catch (Throwable) {
            return null;
        }

        // Offset math runs on the anchor instant — never on reconstructed
        // wall text — so DST folds cannot shift the re-resolved start.
        return $instant->addMinutes($signedMinutes);
    }

    /**
     * @param  array{timezone: string, venue_id: string|null, institution_id: string|null, persisted_address_id: string|null}  $event
     * @param  array<string, mixed>  $provenance
     * @return array{timezone: string, address: ?Address}
     */
    private function resolveScope(EventTimeExpressionData $expression, array $event, array $provenance): array
    {
        $eventTimezone = $event['timezone'] !== '' ? $event['timezone'] : 'Asia/Kuala_Lumpur';

        $session = $expression->sessionId === null
            ? null
            : EventSession::query()->find($expression->sessionId);

        if ($expression->sessionId !== null && ! $session instanceof EventSession) {
            return ['timezone' => $eventTimezone, 'address' => null];
        }

        $timezone = $session instanceof EventSession && is_string($session->timezone) && $session->timezone !== ''
            ? $session->timezone
            : $eventTimezone;

        $targetAddress = PrayerLocation::forTargets(
            $this->provenanceId($provenance['venue_id'] ?? null),
            $this->provenanceId($provenance['institution_id'] ?? null),
        );

        if ($targetAddress instanceof Address) {
            return ['timezone' => $timezone, 'address' => $targetAddress];
        }

        if (! $session instanceof EventSession) {
            return ['timezone' => $timezone, 'address' => $this->eventPersistedAddress($event)];
        }

        $location = $session->locations()->where('location_role', 'primary')->first()
            ?? $session->locations()->first();

        if (! $location instanceof EventLocation) {
            return ['timezone' => $timezone, 'address' => null];
        }

        return [
            'timezone' => $timezone,
            'address' => $this->sessionLocationAddress($location),
        ];
    }

    /**
     * @param  array{timezone: string, venue_id: string|null, institution_id: string|null, persisted_address_id: string|null}  $event
     */
    private function eventPersistedAddress(array $event): ?Address
    {
        $address = $event['persisted_address_id'] !== null
            ? Address::query()->find($event['persisted_address_id'])
            : null;

        return $address instanceof Address
            ? $address
            : PrayerLocation::forTargets($event['venue_id'], $event['institution_id']);
    }

    private function sessionLocationAddress(EventLocation $location): ?Address
    {
        $locationable = $location->locationable;

        if ($locationable instanceof Institution) {
            return PrayerLocation::forTargets(null, (string) $locationable->getKey());
        }

        if ($locationable instanceof Venue) {
            return PrayerLocation::forTargets((string) $locationable->getKey(), null);
        }

        if (is_string($location->venue_id) && $location->venue_id !== '') {
            return PrayerLocation::forTargets($location->venue_id, null);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $provenance
     * @return array{0: float|null, 1: float|null}
     */
    private function provenanceCoords(array $provenance): array
    {
        $latitude = $provenance['lat'] ?? null;
        $longitude = $provenance['lng'] ?? null;

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return [null, null];
        }

        return [(float) $latitude, (float) $longitude];
    }

    private function provenanceId(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
