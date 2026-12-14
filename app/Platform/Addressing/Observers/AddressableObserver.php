<?php

namespace App\Platform\Addressing\Observers;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use App\Shared\Contracts\AddressableChangeEffects;
use App\Shared\Contracts\HasAddressRelatedEvents;
use Illuminate\Database\Eloquent\Model;

class AddressableObserver
{
    public function __construct(private readonly AddressableChangeEffects $effects) {}

    public function created(Addressable $addressable): void
    {
        $this->dispatchChanges($addressable);
    }

    public function updated(Addressable $addressable): void
    {
        if (! $addressable->wasChanged(['type', 'is_primary', 'valid_from', 'valid_until', 'address_id', 'addressable_type', 'addressable_id'])) {
            return;
        }

        $this->dispatchChanges($addressable);
    }

    public function deleted(Addressable $addressable): void
    {
        $this->dispatchChanges($addressable, deleted: true);
    }

    private function dispatchChanges(Addressable $addressable, bool $deleted = false): void
    {
        $this->effects->bumpAffectedDirectoryVersions([(string) $addressable->addressable_type]);

        $snapshot = clone $addressable;
        $address = $deleted ? $addressable->address : null;
        $addressable->getConnection()->afterCommit(fn () => $this->syncAddressable($snapshot, $address instanceof Address ? $address : null));
    }

    private function syncAddressable(Addressable $addressable, ?Address $deletedAddress = null): void
    {
        $addressable->loadMissing('addressable');
        /** @var Model|null $subject */
        $subject = $addressable->addressable;

        if (! $subject instanceof Model) {
            return;
        }

        $deletedAddressSnapshot = $deletedAddress instanceof Address ? [
            'city' => $deletedAddress->city,
            'state' => $deletedAddress->state,
            'country_id' => $deletedAddress->country_id,
            'country_code' => $deletedAddress->country_code,
        ] : null;

        $this->effects->syncAddressable(
            (string) $subject->getMorphClass(),
            (string) $subject->getKey(),
            (string) ($subject->name ?? ''),
            $this->eventIds($subject),
            $deletedAddressSnapshot,
        );
    }

    /**
     * @return list<string>
     */
    private function eventIds(Model $model): array
    {
        if (! $model instanceof HasAddressRelatedEvents) {
            return [];
        }

        $relation = $model->events();

        return array_values($relation->pluck($relation->getRelated()->getQualifiedKeyName())
            ->map(static fn (mixed $id): string => (string) $id)->all());
    }
}
