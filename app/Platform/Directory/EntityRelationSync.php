<?php

declare(strict_types=1);

namespace App\Platform\Directory;

use AIArmada\Addressing\Features\AddressLifecycle\Actions\SavePrimaryAddressAction;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressAssignments;
use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressFormState;
use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressOwnerGuard;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Addressing\Features\Geography\Support\AddressAreaStateBridge;
use AIArmada\Addressing\Support\ModelResolver;
use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Shared address/contact/social relation synchronization for directory
 * entities (institutions, speakers, references, venues).
 */
final readonly class EntityRelationSync
{
    public function lockExistingPrimaryAddress(Model $model): void
    {
        if (! $model->exists || ! method_exists($model, 'primaryAddress')) {
            return;
        }

        if ($model->getConnection()->transactionLevel() < 1) {
            throw new RuntimeException('Directory address locking requires an active owner transaction.');
        }

        /** @var Address|null $address */
        $address = $model->primaryAddress();

        if ($address instanceof Address) {
            AddressOwnerGuard::lockAddressForWrite((string) $address->getKey(), $address::class);

            $addressableClass = ModelResolver::addressableClass();
            $addressableClass::query()
                ->forOwner()
                ->where('addressable_type', $model->getMorphClass())
                ->where('addressable_id', (string) $model->getKey())
                ->where('address_id', (string) $address->getKey())
                ->where('is_primary', true)
                ->validNow()
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
        }
    }

    public function syncAddress(Model $model, mixed $addressPayload, bool $allowCountryOnly = false): void
    {
        if (! method_exists($model, 'primaryAddress') || ! method_exists($model, 'attachAddress')) {
            return;
        }

        if ($addressPayload !== null && ! is_array($addressPayload)) {
            throw ValidationException::withMessages(['address' => __('The address must be an array.')]);
        }

        $model->getConnection()->transaction(function () use ($model, $addressPayload, $allowCountryOnly): void {
            $locked = $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
            $this->syncLockedAddress($locked, $addressPayload ?? [], $allowCountryOnly);
        });

        $model->unsetRelation('addresses');
    }

    /** @param array<array-key, mixed> $payload */
    private function syncLockedAddress(Model $model, array $payload, bool $allowCountryOnly): void
    {
        if (! method_exists($model, 'primaryAddress') || ! method_exists($model, 'attachAddress')) {
            return;
        }

        $hasContent = collect([
            $payload['line1'] ?? null,
            $payload['line2'] ?? null,
            $payload['postcode'] ?? null,
            $payload['area_assignments'] ?? [],
            $payload['latitude'] ?? null,
            $payload['longitude'] ?? null,
            $payload['google_maps_url'] ?? null,
            $payload['google_place_id'] ?? null,
            $payload['waze_url'] ?? null,
            $allowCountryOnly ? ($payload['country_id'] ?? null) : null,
        ])->contains(fn (mixed $value): bool => filled($value));

        /** @var Address|null $existingAddress */
        $existingAddress = $model->primaryAddress();

        if (! $hasContent) {
            if ($existingAddress instanceof Address && method_exists($model, 'addresses')) {
                app(SavePrimaryAddressAction::class)->clear($model->getMorphClass(), (string) $model->getKey(), (string) $existingAddress->getKey());
            }

            return;
        }

        $this->coordinate($payload['latitude'] ?? null, 90, 'latitude');
        $this->coordinate($payload['longitude'] ?? null, 180, 'longitude');

        $countryProvided = AddressFormState::countrySelectionProvided($payload);
        $payload = AddressFormState::prepareAddressPersistenceData($payload);

        $payload = $this->syncCanonicalRegionText($payload);

        $countryId = $this->normalizeUuid($payload['country_id'] ?? null);

        if ($countryId === null && ! $countryProvided) {
            $countryId = $this->normalizeUuid($existingAddress?->country_id);
        }

        if ($countryId === null) {
            throw ValidationException::withMessages([
                'address.country_id' => $countryProvided
                    ? __('The selected country is invalid.')
                    : __('The address country is required.'),
            ]);
        }

        $stateChanged = $existingAddress instanceof Address
            && array_key_exists('state_id', $payload)
            && $this->normalizeUuid($payload['state_id']) !== $this->normalizeUuid($existingAddress->state_id);

        $countryChanged = $existingAddress instanceof Address
            && $countryId !== $this->normalizeUuid($existingAddress->country_id);

        if ($countryChanged && ! array_key_exists('state_id', $payload)) {
            $payload['state_id'] = null;
            $payload['state'] = null;
        }

        if (($stateChanged || $countryChanged) && ! array_key_exists('city_id', $payload)) {
            $payload['city_id'] = null;
            $payload['city'] = null;
        }

        if ($existingAddress instanceof Address) {
            foreach ([
                'line1',
                'line2',
                'postcode',
                'state_id',
                'city_id',
                'state',
                'city',
                'latitude',
                'longitude',
                'google_maps_url',
                'google_place_id',
                'google_feature_id',
                'google_cid',
                'google_entity_id',
                'formatted_address',
                'components',
                'metadata',
                'navigation_links',
                'waze_url',
            ] as $field) {
                if (! array_key_exists($field, $payload)) {
                    $payload[$field] = $existingAddress->{$field};
                }
            }
        }

        $assignmentsProvided = array_key_exists('area_assignments', $payload);
        $assignments = AddressAssignments::normalize((array) ($payload['area_assignments'] ?? []));
        $stateId = $this->normalizeUuid($payload['state_id'] ?? null);
        $cityId = $this->normalizeUuid($payload['city_id'] ?? null);

        if ($stateId !== null && ! State::query()->whereKey($stateId)->where('country_id', $countryId)->exists()) {
            throw ValidationException::withMessages(['address.state_id' => __('The selected state does not belong to the selected country.')]);
        }

        if ($cityId !== null && ! City::query()->whereKey($cityId)->where('country_id', $countryId)
            ->when($stateId !== null, static fn ($query) => $query->where('state_id', $stateId))->exists()) {
            throw ValidationException::withMessages(['address.city_id' => __('The selected city does not belong to the selected state or country.')]);
        }
        $latitude = $this->coordinate($payload['latitude'] ?? null, 90, 'latitude');
        $longitude = $this->coordinate($payload['longitude'] ?? null, 180, 'longitude');
        $googlePlaceId = $payload['google_place_id'] ?? null;
        $googleFeatureId = $payload['google_feature_id'] ?? null;
        $googleCid = $payload['google_cid'] ?? null;
        $googleEntityId = $payload['google_entity_id'] ?? null;
        $addressMetadata = $this->resolveAddressMetadata(
            $countryId,
            $assignments,
        );

        $attributes = [
            'country_id' => $countryId,
            'state_id' => $stateId,
            'city_id' => $cityId,
            'line1' => $payload['line1'] ?? null,
            'line2' => $payload['line2'] ?? null,
            'postcode' => $payload['postcode'] ?? null,
            'country' => $addressMetadata['country'],
            'country_code' => $addressMetadata['country_code'],
            'state' => $payload['state'] ?? $addressMetadata['state'],
            'city' => $payload['city'] ?? $addressMetadata['city'],
            'latitude' => $latitude,
            'longitude' => $longitude,
            'google_maps_url' => $payload['google_maps_url'] ?? null,
            'google_place_id' => $googlePlaceId,
            'google_feature_id' => $googleFeatureId,
            'google_cid' => $googleCid,
            'google_entity_id' => $googleEntityId,
            'formatted_address' => $payload['formatted_address'] ?? null,
            'components' => $payload['components'] ?? [],
            'metadata' => $payload['metadata'] ?? [],
            'navigation_links' => $payload['navigation_links'] ?? [],
            'waze_url' => $payload['waze_url'] ?? null,
        ];

        $areaAssignments = $existingAddress instanceof Address
            ? ($assignmentsProvided || $stateChanged || $countryChanged
                ? ($assignmentsProvided || $countryChanged ? $assignments : AddressAssignments::forAddress($existingAddress))
                : null)
            : $assignments;

        app(SavePrimaryAddressAction::class)->save(
            $model->getMorphClass(),
            (string) $model->getKey(),
            $existingAddress instanceof Address ? (string) $existingAddress->getKey() : null,
            $attributes,
            $areaAssignments,
            ['source' => 'ilmu360'],
        );
    }

    public function syncContactMethods(Model $model, mixed $contactPayload): void
    {
        if (! method_exists($model, 'contactMethods')) {
            return;
        }

        if ($contactPayload !== null && ! is_array($contactPayload)) {
            throw ValidationException::withMessages(['contactMethods' => __('The contact methods must be an array.')]);
        }

        $contacts = collect($contactPayload ?? [])
            ->values()
            ->map(function (mixed $contact, int $index): ?array {
                if (! is_array($contact)) {
                    throw ValidationException::withMessages(["contactMethods.{$index}" => __('The contact method must be an array.')]);
                }

                $type = $this->normalizeContactMethodType($contact['type'] ?? $contact['category'] ?? null);
                $value = match ($type) {
                    ContactMethodType::Phone, ContactMethodType::Whatsapp, ContactMethodType::Mobile => is_string($contact['phone_value'] ?? null)
                        ? trim($contact['phone_value'])
                        : (is_string($contact['value'] ?? null) ? trim($contact['value']) : null),
                    default => is_string($contact['value'] ?? null)
                        ? trim($contact['value'])
                        : null,
                };
                $purpose = $this->normalizeContactPurpose($contact['purpose'] ?? null);

                if (! $type instanceof ContactMethodType || $value === null || $value === '') {
                    return null;
                }

                return [
                    'type' => $type->value,
                    'label' => is_string($contact['label'] ?? null) ? $contact['label'] : null,
                    'purpose' => $purpose->value,
                    'value' => $value,
                    'is_primary' => $this->normalizeFlag($contact, 'is_primary', false),
                    'is_public' => $this->normalizeFlag($contact, 'is_public', true),
                    'sort_order' => is_numeric($contact['sort_order'] ?? $contact['order_column'] ?? null)
                        ? (int) ($contact['sort_order'] ?? $contact['order_column'])
                        : $index + 1,
                ];
            })
            ->filter()
            ->values();

        $model->getConnection()->transaction(function () use ($model, $contacts): void {
            $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
            $model->contactMethods()->delete();
            $contacts->each(function (array $contact) use ($model): void {
                $created = $model->contactMethods()->create($contact);

                if (! $created->exists) {
                    throw new RuntimeException('Directory contact method was not created.');
                }
            });
        });

        $model->unsetRelation('contactMethods');
    }

    public function syncSocialMedia(Model $model, mixed $socialMediaPayload): void
    {
        if (! method_exists($model, 'socialProfiles')) {
            return;
        }

        if ($socialMediaPayload !== null && ! is_array($socialMediaPayload)) {
            throw ValidationException::withMessages(['social_media' => __('The social profiles must be an array.')]);
        }

        $entries = collect($socialMediaPayload ?? [])
            ->values()
            ->map(function (mixed $entry, int $index): ?array {
                if (! is_array($entry)) {
                    throw ValidationException::withMessages(["social_media.{$index}" => __('The social profile must be an array.')]);
                }

                $platform = is_string($entry['platform'] ?? null) ? trim($entry['platform']) : null;
                $handle = is_string($entry['handle'] ?? $entry['username'] ?? null) ? trim($entry['handle'] ?? $entry['username']) : null;
                $url = is_string($entry['url'] ?? null) ? trim($entry['url']) : null;

                if ($platform === null || $platform === '' || ($handle === null || $handle === '') && ($url === null || $url === '')) {
                    return null;
                }

                return [
                    'platform' => $platform,
                    'label' => is_string($entry['label'] ?? null) ? $entry['label'] : null,
                    'purpose' => ContactPurpose::General->value,
                    'handle' => $handle !== '' ? $handle : null,
                    'url' => $url !== '' ? $url : null,
                    'is_primary' => $this->normalizeFlag($entry, 'is_primary', false),
                    'is_public' => $this->normalizeFlag($entry, 'is_public', true),
                    'sort_order' => is_numeric($entry['sort_order'] ?? $entry['order_column'] ?? null)
                        ? (int) ($entry['sort_order'] ?? $entry['order_column'])
                        : $index + 1,
                ];
            })
            ->filter()
            ->values();

        $model->getConnection()->transaction(function () use ($model, $entries): void {
            $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
            $model->socialProfiles()->delete();
            $entries->each(function (array $entry) use ($model): void {
                $created = $model->socialProfiles()->create($entry);

                if (! $created->exists) {
                    throw new RuntimeException('Directory social profile was not created.');
                }
            });
        });

        $model->unsetRelation('socialProfiles');
    }

    /** @param array<string, mixed> $row */
    private function normalizeFlag(array $row, string $key, bool $default): bool
    {
        if (! array_key_exists($key, $row)) {
            return $default;
        }

        $value = $row[$key];

        if (is_bool($value)) {
            return $value;
        }

        if (in_array($value, [1, '1', 'true', 'on', 'yes'], true)) {
            return true;
        }

        if (in_array($value, [0, '0', 'false', 'off', 'no'], true)) {
            return false;
        }

        throw ValidationException::withMessages([$key => __('The selected value must be boolean.')]);
    }

    private function normalizeContactMethodType(mixed $value): ?ContactMethodType
    {
        if ($value instanceof ContactMethodType) {
            return $value;
        }

        if (! is_string($value)) {
            return null;
        }

        return ContactMethodType::tryFrom(trim($value));
    }

    private function normalizeContactPurpose(mixed $value): ContactPurpose
    {
        if ($value instanceof ContactPurpose) {
            return $value;
        }

        if (! is_string($value)) {
            return ContactPurpose::General;
        }

        return ContactPurpose::tryFrom(trim($value)) ?? ContactPurpose::General;
    }

    /**
     * @param  array<string, string>  $assignments
     * @return array{country: ?string, country_code: ?string, state: ?string, city: ?string}
     */
    private function resolveAddressMetadata(
        ?string $countryId,
        array $assignments,
    ): array {
        $country = $countryId !== null
            ? AddressCountry::query()->find($countryId)
            : null;
        $areaIds = array_values(array_unique(array_filter($assignments, is_string(...))));
        $areasById = $areaIds === []
            ? collect()
            : AddressArea::query()->whereIn('id', $areaIds)->get()->keyBy(fn (AddressArea $area): string => (string) $area->getKey());

        while (true) {
            $pendingParentIds = $areasById
                ->pluck('parent_id')
                ->filter(fn (mixed $id): bool => is_string($id) && $id !== '')
                ->unique()
                ->values()
                ->all();
            $missingParentIds = array_values(array_diff($pendingParentIds, $areasById->keys()->all()));

            if ($missingParentIds === []) {
                break;
            }

            $parents = AddressArea::query()->whereIn('id', $missingParentIds)->get();

            if ($parents->isEmpty()) {
                break;
            }

            $areasById = $areasById->union($parents->keyBy(fn (AddressArea $area): string => (string) $area->getKey()));
        }

        $areas = collect($areaIds)
            ->map(fn (string $areaId): ?AddressArea => $areasById->get($areaId))
            ->filter(fn (?AddressArea $area): bool => $area instanceof AddressArea)
            ->values();

        $stateName = null;
        $stateNames = [];

        foreach ($areas->reverse() as $area) {
            $stateId = AddressAreaStateBridge::stateIdForArea((string) $area->getKey());

            if ($stateId !== null) {
                if (! array_key_exists($stateId, $stateNames)) {
                    $stateNames[$stateId] = State::query()->whereKey($stateId)->value('name');
                }

                $stateName = is_string($stateNames[$stateId] ?? null) ? $stateNames[$stateId] : null;

                if ($stateName !== null && $stateName !== '') {
                    break;
                }
            }

            $parent = $area;
            $visited = [(string) $area->getKey() => true];

            while (is_string($parent->parent_id) && $parent->parent_id !== '' && ! isset($visited[$parent->parent_id])) {
                $visited[$parent->parent_id] = true;
                $parent = $areasById->get($parent->parent_id);

                if (! $parent instanceof AddressArea) {
                    break;
                }

                if (in_array($parent->type, ['state', 'wilayah_persekutuan'], true)) {
                    $stateName = $parent->name;
                    break 2;
                }
            }
        }

        $locality = $areas->reverse()->first();

        return [
            'country' => $country?->name,
            'country_code' => $country?->iso2,
            'state' => is_string($stateName) && $stateName !== '' ? $stateName : null,
            'city' => $locality?->name,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function syncCanonicalRegionText(array $payload): array
    {
        $stateId = $this->normalizeUuid($payload['state_id'] ?? null);
        $cityId = $this->normalizeUuid($payload['city_id'] ?? null);

        if ($stateId !== null) {
            $payload['state'] = State::query()->whereKey($stateId)->value('name');

            if ($cityId !== null) {
                $payload['city'] = City::query()
                    ->whereKey($cityId)
                    ->where('state_id', $stateId)
                    ->value('name');
            } else {
                $payload['city'] = null;
            }
        } elseif ($cityId !== null) {
            $payload['city'] = City::query()->whereKey($cityId)->value('name');
        }

        return $payload;
    }

    private function coordinate(mixed $value, int $maximum, string $field): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || ! is_finite((float) $value) || abs((float) $value) > $maximum) {
            throw ValidationException::withMessages(['address.'.$field => __('The selected coordinate is invalid.')]);
        }

        return (float) $value;
    }

    private function normalizeUuid(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        return Str::isUuid($trimmed) ? $trimmed : null;
    }
}
