<?php

namespace App\Platform\Addressing\Observers;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Support\AddressCountryResolver;
use App\Shared\Contracts\AddressChangeEffects;
use App\Shared\Contracts\HasAddressRelatedEvents;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;

class AddressObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(
        protected AddressChangeEffects $effects,
        protected AddressCountryResolver $addressingCountryResolver,
    ) {}

    public function saving(Address $address): void
    {
        if (filled($address->country_id)) {
            return;
        }

        $defaultCountryCode = config('addressing.defaults.country_code');

        if (is_string($defaultCountryCode) && trim($defaultCountryCode) !== '') {
            $address->country_id = $this->addressingCountryResolver->resolveId($defaultCountryCode);
        }
    }

    public function saved(Address $address): void
    {
        if (! $address->wasRecentlyCreated && ! $address->wasChanged()) {
            return;
        }

        $this->dispatchChanges($address);
    }

    public function deleted(Address $address): void
    {
        $this->dispatchChanges($address);
    }

    private function dispatchChanges(Address $address): void
    {
        $address->loadMissing('addressableLinks.addressable');

        $subjects = [];
        foreach ($address->addressableLinks as $link) {
            /** @var Model|null $addressable */
            $addressable = $link->addressable;
            if (! $addressable instanceof Model) {
                continue;
            }

            $subjects[] = [
                'morph_type' => (string) $addressable->getMorphClass(),
                'id' => (string) $addressable->getKey(),
                'name' => (string) ($addressable->name ?? ''),
                'event_ids' => $this->eventIds($addressable),
            ];
        }

        $morphTypes = $address->addressableLinks
            ->map(static fn (Addressable $link): string => (string) $link->addressable_type)
            ->values()
            ->all();

        $this->effects->apply($subjects, array_values($morphTypes));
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
