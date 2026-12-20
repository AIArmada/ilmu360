<?php

declare(strict_types=1);

namespace App\Features\Prayer\Support;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Places\Api\PlaceCatalog;

final class PrayerLocation
{
    /**
     * @var array<string, array{district: string, subdivision: string}>
     */
    private const array CANDIDATE_ROLES = [
        'default' => ['district' => 'administrative_district', 'subdivision' => 'administrative_subdivision'],
        'MY' => ['district' => 'administrative_district', 'subdivision' => 'administrative_subdivision'],
    ];

    private const int MAX_PARENT_HOPS = 5;

    public static function forTargets(?string $venueId, ?string $institutionId): ?Address
    {
        return self::withinOwnerContext(static fn (): ?Address => self::forTargetsQuery($venueId, $institutionId));
    }

    private static function forTargetsQuery(?string $venueId, ?string $institutionId): ?Address
    {
        if ($institutionId !== null && $institutionId !== '') {
            $addressId = app(InstitutionLookup::class)->primaryAddressId($institutionId);

            if ($addressId !== null) {
                $address = Address::query()->find($addressId);

                if ($address instanceof Address) {
                    return $address;
                }
            }
        }

        if ($venueId !== null && $venueId !== '') {
            $addressId = app(PlaceCatalog::class)->resolvedPrimaryAddressId($venueId);

            if ($addressId !== null) {
                $address = Address::query()->find($addressId);

                if ($address instanceof Address) {
                    return $address;
                }
            }
        }

        return null;
    }

    /**
     * @return array{countryCode: string|null, latitude: float|null, longitude: float|null, stateCode: string|null, districtCandidates: list<string>}
     */
    public static function fromAddress(?Address $address, ?string $countryFallback = null): array
    {
        if (! $address instanceof Address) {
            return [
                'countryCode' => $countryFallback,
                'latitude' => null,
                'longitude' => null,
                'stateCode' => null,
                'districtCandidates' => [],
            ];
        }

        $stateCode = $address->state()->value('code');
        $countryCode = $countryFallback ?? $address->country()->value('iso2');
        $countryCode = is_string($countryCode) ? $countryCode : null;

        return [
            'countryCode' => $countryCode,
            'latitude' => $address->latitude !== null ? (float) $address->latitude : null,
            'longitude' => $address->longitude !== null ? (float) $address->longitude : null,
            'stateCode' => is_string($stateCode) ? $stateCode : null,
            'districtCandidates' => self::districtCandidates($address, $countryCode),
        ];
    }

    /**
     * @return list<string>
     */
    private static function districtCandidates(Address $address, ?string $countryCode): array
    {
        if (! config('prayer.enabled')) {
            return [];
        }

        $roles = $countryCode !== null
            ? (self::CANDIDATE_ROLES[strtoupper($countryCode)] ?? self::CANDIDATE_ROLES['default'])
            : self::CANDIDATE_ROLES['default'];

        return self::withinOwnerContext(static fn (): array => self::districtCandidatesWithinGlobalScope($address, $roles));
    }

    /**
     * @param  array{district: string, subdivision: string}  $roles
     * @return list<string>
     */
    private static function districtCandidatesWithinGlobalScope(Address $address, array $roles): array
    {
        $candidates = [];

        $subdivision = self::primaryArea($address, $roles['subdivision']);

        // Finer areas first: mukim literals appear verbatim in some zone
        // listings (`Mukim Chiku` under KTN01) and must outrank their
        // broader parent district (`Gua Musang` under KTN02).
        $subdivisionName = $subdivision?->getAttribute('name');
        if (is_string($subdivisionName) && trim($subdivisionName) !== '') {
            $candidates[] = trim($subdivisionName);
        }

        $district = self::primaryAreaName($address, $roles['district']);

        if ($district !== null) {
            $candidates[] = $district;
        }

        if ($subdivision instanceof AddressArea) {
            $parentDistrict = self::parentDistrictName($subdivision);

            if ($parentDistrict !== null) {
                $candidates[] = $parentDistrict;
            }
        }

        $city = $address->city_id !== null
            ? $address->city()->value('name')
            : $address->getAttribute('city');

        if (is_string($city) && trim($city) !== '') {
            $candidates[] = $city;
        }

        $candidates = array_filter(array_map(
            trim(...),
            $candidates,
        ));

        return array_values(array_unique($candidates));
    }

    private static function primaryAreaName(Address $address, string $role): ?string
    {
        $area = self::primaryArea($address, $role);

        return $area?->name !== null && trim((string) $area->name) !== ''
            ? trim((string) $area->name)
            : null;
    }

    private static function primaryArea(Address $address, string $role): ?AddressArea
    {
        $assignment = $address->areaAssignments()
            ->where('role', $role)
            ->where('is_primary', true)
            ->with('area')
            ->first();

        return $assignment?->area;
    }

    private static function withinOwnerContext(callable $callback): mixed
    {
        if (OwnerContext::resolve() instanceof \Illuminate\Database\Eloquent\Model || OwnerContext::isExplicitGlobal()) {
            return $callback();
        }

        return OwnerContext::withOwner(null, $callback);
    }

    private static function parentDistrictName(AddressArea $area): ?string
    {
        $current = $area;

        for ($hop = 0; $hop < self::MAX_PARENT_HOPS; $hop++) {
            $parent = $current->parent;

            if (! $parent instanceof AddressArea) {
                return null;
            }

            if (in_array($parent->type, PrayerAreaTypes::DISTRICT_TYPES, true)) {
                $name = trim((string) $parent->name);

                return $name !== '' ? $name : null;
            }

            $current = $parent;
        }

        return null;
    }
}
