<?php

namespace App\Platform\Api\Frontend\Data;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use Illuminate\Support\Str;
use Spatie\LaravelData\Data;

class CountryData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $iso2,
        public ?string $key,
    ) {}

    /** @return array{id: string, name: string, iso2: string, key: ?string} */
    public function payload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'iso2' => $this->iso2,
            'key' => $this->key,
        ];
    }

    public static function fromAddress(?Address $address): ?self
    {
        if (! $address instanceof Address || ! is_string($address->country_id)) {
            return null;
        }

        $address->loadMissing('country');
        $country = $address->getRelation('country');

        if (! $country instanceof AddressCountry) {
            return null;
        }

        return new self(
            id: (string) $country->id,
            name: (string) $country->name,
            iso2: strtoupper((string) $country->iso2),
            key: Str::slug((string) $country->name),
        );
    }
}
