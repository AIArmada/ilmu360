<?php

declare(strict_types=1);

namespace App\Platform\Addressing;

use AIArmada\Addressing\Features\Geography\Api\GeographyReferenceMaintenance;
use AIArmada\Addressing\Support\ModelResolver;
use App\Shared\Contracts\AddressChangeEffects;
use Illuminate\Contracts\Container\Container;

final readonly class EffectsAwareGeographyMaintenance implements GeographyReferenceMaintenance
{
    public function __construct(
        private GeographyReferenceMaintenance $delegate,
        private Container $app,
    ) {}

    public function clearState(string $stateId): void
    {
        $modelClass = ModelResolver::stateClass();

        (new $modelClass)->getConnection()->transaction(function () use ($stateId): void {
            $this->delegate->clearState($stateId);
            $this->bumpAllDirectoryVersions();
        });
    }

    public function clearCity(string $cityId): void
    {
        $modelClass = ModelResolver::cityClass();

        (new $modelClass)->getConnection()->transaction(function () use ($cityId): void {
            $this->delegate->clearCity($cityId);
            $this->bumpAllDirectoryVersions();
        });
    }

    public function clearArea(string $areaId): void
    {
        $modelClass = ModelResolver::areaClass();

        (new $modelClass)->getConnection()->transaction(function () use ($areaId): void {
            $this->delegate->clearArea($areaId);
            $this->bumpAllDirectoryVersions();
        });
    }

    public function clearCountry(string $countryId): void
    {
        $modelClass = ModelResolver::countryClass();

        (new $modelClass)->getConnection()->transaction(function () use ($countryId): void {
            $this->delegate->clearCountry($countryId);
            $this->bumpAllDirectoryVersions();
        });
    }

    private function bumpAllDirectoryVersions(): void
    {
        /** @var AddressChangeEffects $effects */
        $effects = $this->app->make(AddressChangeEffects::class);
        $effects->bumpAffectedDirectoryVersions(['institution', 'person', 'venue']);
    }
}
