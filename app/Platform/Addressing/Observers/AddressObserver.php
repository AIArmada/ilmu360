<?php

namespace App\Platform\Addressing\Observers;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Support\AddressCountryResolver;
use App\Shared\Contracts\AddressChangeEffects;
use App\Shared\Contracts\HasAddressRelatedEvents;
use Illuminate\Database\Eloquent\Model;

class AddressObserver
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
        $morphTypes = $address->addressableLinks()->pluck('addressable_type')
            ->map(static fn (mixed $type): string => (string) $type)->all();
        $this->effects->bumpAffectedDirectoryVersions(array_values($morphTypes));

        $snapshot = clone $address;
        $address->getConnection()->afterCommit(fn () => $this->syncSubjects($snapshot));
    }

    private function syncSubjects(Address $address): void
    {
        $address->load('addressableLinks.addressable');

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

        $this->effects->apply($subjects);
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
