<?php

declare(strict_types=1);

namespace App\Platform\Addressing;

use AIArmada\Addressing\Contracts\AddressAssignmentWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressOwnerGuard;
use AIArmada\Addressing\Support\ModelResolver;
use App\Shared\Contracts\AddressChangeEffects;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final readonly class EffectsAwareAssignmentWriter implements AddressAssignmentWriter
{
    public function __construct(
        private AddressAssignmentWriter $delegate,
        private Container $app,
    ) {}

    public function execute(string $addressId, array $assignments, ?string $stateId = null, array $metadata = [], ?string $addressModelClass = null): void
    {
        $addressClass = $addressModelClass ?? ModelResolver::addressClass();
        if (! is_a($addressClass, Address::class, true)) {
            throw new InvalidArgumentException('Address assignment model must extend Address.');
        }

        (new $addressClass)->getConnection()->transaction(function () use ($addressId, $assignments, $stateId, $metadata, $addressClass): void {
            AddressOwnerGuard::lockAddressForWrite($addressId, $addressClass);
            $before = $this->snapshot($addressId);
            $this->delegate->execute($addressId, $assignments, $stateId, $metadata, $addressClass);
            $this->bumpIfChanged($addressId, $before);
        });
    }

    public function validate(?string $countryCode, ?string $persistedStateId, array $assignments, ?string $stateId = null): array
    {
        return $this->delegate->validate($countryCode, $persistedStateId, $assignments, $stateId);
    }

    public function pruneIncompatibleAssignments(string $addressId): void
    {
        $addressClass = ModelResolver::addressClass();

        (new $addressClass)->getConnection()->transaction(function () use ($addressId, $addressClass): void {
            AddressOwnerGuard::lockAddressForWrite($addressId, $addressClass);
            $before = $this->snapshot($addressId);
            $this->delegate->pruneIncompatibleAssignments($addressId);
            $this->bumpIfChanged($addressId, $before);
        });
    }

    public function narrowToValidAssignments(?string $countryCode, ?string $persistedStateId, array $assignments): array
    {
        return $this->delegate->narrowToValidAssignments($countryCode, $persistedStateId, $assignments);
    }

    /**
     * @return array<string, string>
     */
    private function snapshot(string $addressId): array
    {
        $assignmentClass = ModelResolver::areaAssignmentClass();

        $current = [];

        foreach ($assignmentClass::query()->where('address_id', $addressId)->get(['role', 'address_area_id', 'is_primary']) as $assignment) {
            $current[(string) $assignment->getAttribute('role')] = $assignment->getAttribute('address_area_id')
                .':'.($assignment->getAttribute('is_primary') ? '1' : '0');
        }

        ksort($current);

        return $current;
    }

    /**
     * @param  array<string, string>  $before
     */
    private function bumpIfChanged(string $addressId, array $before): void
    {
        if ($this->snapshot($addressId) === $before) {
            return;
        }

        $morphTypes = array_values(array_unique(array_map(
            static fn (mixed $type): string => (string) $type,
            Addressable::query()->where('address_id', $addressId)->pluck('addressable_type')->all(),
        )));

        /** @var AddressChangeEffects $effects */
        $effects = $this->app->make(AddressChangeEffects::class);
        $effects->bumpAffectedDirectoryVersions($morphTypes);
    }
}
