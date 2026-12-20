<?php

declare(strict_types=1);

namespace App\Platform\Location;

use AIArmada\Addressing\Data\AddressLevelDefinition;
use AIArmada\Addressing\Support\CountryAddressProfileResolver;
use App\Platform\Ui\Forms\AddressFields;
use App\Shared\Cache\SelectionCatalog;
use Illuminate\Support\Str;

final class LocationSlugResolver
{
    /**
     * @var array<string, array{slugToId: array<string, string>, idToSlug: array<string, string>, options: array<string, string>}>
     */
    private array $maps = [];

    /** @var array<string, array{?string, ?string}> */
    private array $slotRoles = [];

    public function __construct(private readonly SelectionCatalog $catalogCache) {}

    /**
     * @return array{slugToId: array<string, string>, idToSlug: array<string, string>, options: array<string, string>}
     */
    public function countryMaps(): array
    {
        return $this->mapsFor(
            'countries',
            fn (): array => $this->catalogCache->countryOptions(),
        );
    }

    /**
     * @return array{slugToId: array<string, string>, idToSlug: array<string, string>, options: array<string, string>}
     */
    public function stateMaps(string $countryId): array
    {
        if ($this->providerOmitsStateLevel($countryId)) {
            return ['slugToId' => [], 'idToSlug' => [], 'options' => []];
        }

        return $this->mapsFor(
            "states:{$countryId}",
            static fn (): array => AddressFields::stateOptionsForCountry($countryId),
        );
    }

    /**
     * @return array<int|string, string>
     */
    public function stateOptionsForCountry(?string $countryId): array
    {
        if ($countryId === null) {
            return [];
        }

        if ($this->providerOmitsStateLevel($countryId)) {
            return [];
        }

        return AddressFields::stateOptionsForCountry($countryId);
    }

    /**
     * @return array{slugToId: array<string, string>, idToSlug: array<string, string>, options: array<string, string>}
     */
    public function cityMaps(?string $stateId, ?string $countryId): array
    {
        return $this->mapsFor(
            'cities:'.($stateId ?? 'any').':'.($countryId ?? 'any'),
            static fn (): array => AddressFields::cityOptionsForState($stateId, $countryId),
        );
    }

    /**
     * @param  array<string, ?string>  $areaIds
     * @return array{slugToId: array<string, string>, idToSlug: array<string, string>, options: array<string, string>}
     */
    public function localityMaps(?string $stateId, ?string $countryId, array $areaIds = []): array
    {
        return $this->areaMapsForRole(
            $countryId,
            'postal_locality',
            $this->areaParentIdForRole($countryId, 'postal_locality', $stateId, $areaIds),
        );
    }

    /**
     * @return array{slugToId: array<string, string>, idToSlug: array<string, string>, options: array<string, string>}
     */
    public function districtMaps(?string $stateId, ?string $countryId): array
    {
        $role = $this->districtRoleForCountry($countryId);

        if ($role === null) {
            return ['slugToId' => [], 'idToSlug' => [], 'options' => []];
        }

        return $this->mapsFor(
            "districts:{$countryId}:{$stateId}",
            static fn (): array => AddressFields::areaOptionsForRole($countryId, $role, $stateId),
            static fn (): array => AddressFields::areaSlugsForRole($countryId, $role, $stateId),
        );
    }

    /**
     * @return array{slugToId: array<string, string>, idToSlug: array<string, string>, options: array<string, string>}
     */
    public function subdivisionMaps(?string $stateId, ?string $districtId, ?string $countryId): array
    {
        $role = $this->subdivisionRoleForCountry($countryId);

        if ($role === null) {
            return ['slugToId' => [], 'idToSlug' => [], 'options' => []];
        }

        return $this->mapsFor(
            "subdivisions:{$countryId}:{$stateId}:{$districtId}",
            static fn (): array => AddressFields::areaOptionsForRole($countryId, $role, $districtId ?? $stateId),
            static fn (): array => AddressFields::areaSlugsForRole($countryId, $role, $districtId ?? $stateId),
        );
    }

    /**
     * @return list<AddressLevelDefinition>
     */
    public function areaLevelsForCountry(?string $countryId): array
    {
        return $countryId === null ? [] : $this->administrativeAreaLevels($countryId);
    }

    /**
     * @return list<string>
     */
    public function areaRolesForCountry(?string $countryId): array
    {
        return array_values(array_filter(array_map(
            static fn (AddressLevelDefinition $level): ?string => $level->assignmentRole,
            $this->areaLevelsForCountry($countryId),
        )));
    }

    /**
     * @return array{slugToId: array<string, string>, idToSlug: array<string, string>, options: array<string, string>}
     */
    public function areaMapsForRole(?string $countryId, string $role, ?string $parentId = null): array
    {
        if ($countryId === null) {
            return ['slugToId' => [], 'idToSlug' => [], 'options' => []];
        }

        return $this->mapsFor(
            "areas:{$countryId}:{$role}:".($parentId ?? 'root'),
            static fn (): array => AddressFields::areaOptionsForRole($countryId, $role, $parentId),
            static fn (): array => AddressFields::areaSlugsForRole($countryId, $role, $parentId),
        );
    }

    /**
     * @param  array<string, ?string>  $areaIds
     */
    public function areaParentIdForRole(?string $countryId, string $role, ?string $stateId, array $areaIds = []): ?string
    {
        if ($countryId === null) {
            return null;
        }

        return app(CountryAddressProfileResolver::class)->parentAreaIdForRole(
            $countryId,
            $role,
            $stateId,
            $areaIds,
            fn (string $probeRole, string $probeParentId): bool => $this->areaMapsForRole($countryId, $probeRole, $probeParentId)['options'] !== [],
        );
    }

    /**
     * @return list<string>
     */
    public function areaSuccessorRolesForCountry(?string $countryId, string $role): array
    {
        if ($countryId === null) {
            return [];
        }

        return app(CountryAddressProfileResolver::class)->successorRoles($countryId, $role);
    }

    public function areaEffectiveParentRoleForCountry(?string $countryId, string $role, ?string $stateId): ?string
    {
        if ($countryId === null) {
            return null;
        }

        $parent = app(CountryAddressProfileResolver::class)->effectiveParentLevel($countryId, $role, $stateId);

        if (! $parent instanceof AddressLevelDefinition) {
            return null;
        }

        return $parent->kind === 'state' ? 'state' : $parent->assignmentRole;
    }

    public function shouldGroupSubdivisionLocality(?string $countryId, ?string $stateId): bool
    {
        if ($countryId === null) {
            return false;
        }

        return app(CountryAddressProfileResolver::class)->shouldGroupSubdivisionLocality($countryId, $stateId);
    }

    /**
     * @param  array<string, ?string>  $slugs
     * @return array<string, ?string>
     */
    public function areaIdsForSlugs(?string $countryId, ?string $stateId, array $slugs): array
    {
        $ids = [];

        foreach ($this->areaRolesForCountry($countryId) as $role) {
            $slug = self::cleanSlug($slugs[$role] ?? null);

            if ($slug === null) {
                $ids[$role] = null;

                continue;
            }

            $parentId = $this->areaParentIdForRole($countryId, $role, $stateId, $ids);
            $ids[$role] = $this->areaMapsForRole($countryId, $role, $parentId)['slugToId'][$slug] ?? null;
        }

        return $ids;
    }

    public function districtRoleForCountry(?string $countryId): ?string
    {
        return $this->slotRolesForCountry($countryId)[0];
    }

    public function subdivisionRoleForCountry(?string $countryId): ?string
    {
        return $this->slotRolesForCountry($countryId)[1];
    }

    /**
     * @param  array{search?: ?string, country?: ?string, state?: ?string, city?: ?string, locality?: ?string, areas?: array<string, ?string>}  $slugs
     * @return array{country_id: ?string, state_id: ?string, city_id: ?string, locality_id: ?string, area_ids: array<string, ?string>}
     */
    public function idsForSlugs(array $slugs): array
    {
        $countrySlug = self::cleanSlug($slugs['country'] ?? null);
        $countryId = $countrySlug !== null
            ? ($this->countryMaps()['slugToId'][$countrySlug] ?? null)
            : null;

        $stateSlug = self::cleanSlug($slugs['state'] ?? null);
        $stateId = $countryId !== null && $stateSlug !== null
            ? ($this->stateMaps($countryId)['slugToId'][$stateSlug] ?? null)
            : null;

        $citySlug = self::cleanSlug($slugs['city'] ?? null);
        $cityId = $citySlug !== null
            ? ($this->cityMaps($stateId, $countryId)['slugToId'][$citySlug] ?? null)
            : null;

        $areaSlugs = is_array($slugs['areas'] ?? null) ? $slugs['areas'] : [];
        $areaIds = $this->areaIdsForSlugs($countryId, $stateId, $areaSlugs);

        $localitySlug = self::cleanSlug($slugs['locality'] ?? null);
        $localityId = $localitySlug !== null
            ? ($this->localityMaps($stateId, $countryId, $areaIds)['slugToId'][$localitySlug] ?? null)
            : null;

        return [
            'country_id' => $countryId,
            'state_id' => $stateId,
            'city_id' => $cityId,
            'locality_id' => $localityId,
            'area_ids' => $areaIds,
        ];
    }

    /** @return array{?string, ?string} */
    private function slotRolesForCountry(?string $countryId): array
    {
        $key = $countryId ?? 'any';

        if (isset($this->slotRoles[$key])) {
            return $this->slotRoles[$key];
        }

        $roles = [null, null];

        if ($countryId !== null) {
            $levels = $this->areaLevelsForCountry($countryId);

            $structuralLevels = count($levels) >= 2
                && $levels[1]->parentKey === $levels[0]->key
                ? array_slice($levels, 0, 2)
                : array_slice($levels, -2);

            $structural = array_map(
                static fn (AddressLevelDefinition $level): ?string => $level->assignmentRole,
                $structuralLevels,
            );
            $count = count($structural);

            if ($count >= 2) {
                $roles = [$structural[$count - 2], $structural[$count - 1]];
            } elseif ($count === 1) {
                $roles = [$structural[0], null];
            }
        }

        return $this->slotRoles[$key] = $roles;
    }

    /**
     * @return list<AddressLevelDefinition>
     */
    private function administrativeAreaLevels(string $countryId): array
    {
        $resolver = app(CountryAddressProfileResolver::class);
        $selected = $resolver->hierarchy($countryId, 'administrative')
            ?? $resolver->firstAreaHierarchy($countryId);

        if ($selected === null) {
            return [];
        }

        return array_values(array_filter(
            $selected->levels,
            static fn (AddressLevelDefinition $level): bool => $level->kind === 'area' && $level->assignmentRole !== null,
        ));
    }

    private function providerOmitsStateLevel(string $countryId): bool
    {
        $resolver = app(CountryAddressProfileResolver::class);

        return $resolver->hierarchies($countryId) !== []
            && $resolver->stateLevel($countryId) === null;
    }

    public static function cleanSlug(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $cleaned = Str::slug(trim($value));

        return $cleaned === '' ? null : $cleaned;
    }

    /**
     * @param  callable(): array<int|string, string>  $optionsResolver  id => name, the dropdown source
     * @param  (callable(): array<int|string, string|null>)|null  $slugResolver  id => stored slug, when available
     * @return array{slugToId: array<string, string>, idToSlug: array<string, string>, options: array<string, string>}
     */
    private function mapsFor(string $key, callable $optionsResolver, ?callable $slugResolver = null): array
    {
        if (isset($this->maps[$key])) {
            return $this->maps[$key];
        }

        /** @var array{slugToId: array<string, string>, idToSlug: array<string, string>, options: array<string, string>} $map */
        $map = $this->catalogCache->rememberAddressData("slug-maps:{$key}", static function () use ($optionsResolver, $slugResolver): array {
            $options = $optionsResolver();
            $storedSlugs = $slugResolver !== null ? $slugResolver() : [];

            $ids = array_keys($options);
            usort($ids, static fn (mixed $a, mixed $b): int => [(string) $options[$a], (string) $a] <=> [(string) $options[$b], (string) $b]);

            $slugToId = [];
            $idToSlug = [];
            $slugOptions = [];
            $usedSlugs = [];

            foreach ($ids as $id) {
                $stored = $storedSlugs[$id] ?? null;
                $base = is_string($stored) && trim($stored) !== ''
                    ? strtolower(trim($stored))
                    : Str::slug((string) $options[$id]);

                if ($base === '') {
                    $base = 'loc';
                }

                $slug = $base;
                $suffix = 2;

                while (isset($usedSlugs[$slug])) {
                    $slug = "{$base}-{$suffix}";
                    $suffix++;
                }

                $usedSlugs[$slug] = true;
                $slugToId[$slug] = (string) $id;
                $idToSlug[(string) $id] = $slug;
                $slugOptions[$slug] = (string) $options[$id];
            }

            return [
                'slugToId' => $slugToId,
                'idToSlug' => $idToSlug,
                'options' => $slugOptions,
            ];
        });

        return $this->maps[$key] = $map;
    }
}
