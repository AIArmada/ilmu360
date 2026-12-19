<?php

declare(strict_types=1);

namespace App\Features\Organizations\Actions;

use AIArmada\Addressing\Features\AddressLifecycle\Actions\SavePrimaryAddressAction;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use AIArmada\Organizations\Models\Organization;
use App\Features\DonationChannels\Api\DonationChannelCountryPolicy;
use App\Features\Organizations\Services\OrganizationProfileService;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Authorized write of the organization's canonical primary address.
 *
 * The package primary-address lifecycle handles persistence and attachment guards.
 * A null payload clears the stored address.
 */
final readonly class SaveOrganizationAddressAction
{
    public function __construct(private OrganizationProfileService $profiles) {}

    /**
     * @param  array<string, mixed>|null  $payload
     */
    public function handle(string $actorId, string $organizationId, ?array $payload): void
    {
        if (! Str::isUuid($organizationId)) {
            throw ValidationException::withMessages(['organization' => __('The selected organization is invalid.')]);
        }

        DB::transaction(function () use ($actorId, $organizationId, $payload): void {
            $organization = Organization::query()->whereKey($organizationId)->lockForUpdate()->firstOrFail();

            app(OrganizationAuthorization::class)->authorize(
                $this->actor($actorId),
                $organization,
                'organization.update',
            );

            OwnerContext::withOwner(null, fn () => $this->save($organizationId, $payload));
        });
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function save(string $organizationId, ?array $payload): void
    {
        $attachment = $this->profiles->primaryAttachmentFor($organizationId);
        $existing = $attachment instanceof Addressable
            ? Address::query()->whereKey($attachment->address_id)->firstOrFail()
            : null;

        if ($payload === null) {
            app(DonationChannelCountryPolicy::class)->assertOwnerChannelsAllowedForCountryId(
                $this->profiles->addressableType(),
                $organizationId,
                null,
            );

            if ($attachment instanceof Addressable) {
                app(SavePrimaryAddressAction::class)->clear($this->profiles->addressableType(), $organizationId, $attachment->address_id, 'primary');
            }

            return;
        }

        $countryId = $this->uuid($payload['country_id'] ?? null);
        $country = $countryId !== null ? AddressCountry::query()->find($countryId) : null;

        if (! $country instanceof AddressCountry) {
            throw ValidationException::withMessages([
                'address.country_id' => $countryId === null
                    ? __('The address country is required.')
                    : __('The selected country is invalid.'),
            ]);
        }

        $stateId = $this->uuid($payload['state_id'] ?? null);
        $stateName = $stateId !== null
            ? State::query()->whereKey($stateId)->where('country_id', $countryId)->value('name')
            : null;

        if (filled($payload['state_id'] ?? null) && $stateName === null) {
            throw ValidationException::withMessages([
                'address.state_id' => __('The selected state is invalid.'),
            ]);
        }

        $cityId = $this->uuid($payload['city_id'] ?? null);
        $cityName = $cityId !== null
            ? City::query()->whereKey($cityId)->where('country_id', $countryId)->where('state_id', $stateId)->value('name')
            : null;

        if (filled($payload['city_id'] ?? null) && $cityName === null) {
            throw ValidationException::withMessages([
                'address.city_id' => __('The selected city is invalid.'),
            ]);
        }

        $attributes = [
            'country_id' => $countryId,
            'state_id' => $stateId,
            'city_id' => $cityId,
            'line1' => $this->string($payload['line1'] ?? null),
            'line2' => $this->string($payload['line2'] ?? null),
            'postcode' => $this->string($payload['postcode'] ?? null),
            'country' => $country->getAttribute('name'),
            'country_code' => $country->getAttribute('iso2'),
            'state' => $stateName,
            'city' => $cityName,
        ];

        app(DonationChannelCountryPolicy::class)->assertOwnerChannelsAllowedForCountryId(
            $this->profiles->addressableType(),
            $organizationId,
            $countryId,
        );

        $regionChanged = $existing instanceof Address
            && ($existing->getAttribute('country_id') !== $countryId || $existing->getAttribute('state_id') !== $stateId);

        app(SavePrimaryAddressAction::class)->save(
            $this->profiles->addressableType(),
            $organizationId,
            $existing instanceof Address ? (string) $existing->getKey() : null,
            $attributes,
            $existing === null || $regionChanged ? [] : null,
            ['source' => 'ilmu360'],
            existingType: 'primary',
        );
    }

    private function actor(string $actorId): Model
    {
        $modelClass = MorphModelResolver::resolve('user');
        $actor = Str::isUuid($actorId) ? $modelClass::query()->find($actorId) : null;

        if (! $actor instanceof Model) {
            throw ValidationException::withMessages([
                'actor' => __('The acting account is invalid.'),
            ]);
        }

        return $actor;
    }

    private function uuid(mixed $value): ?string
    {
        $normalized = $this->string($value);

        return $normalized !== null && Str::isUuid($normalized) ? $normalized : null;
    }

    private function string(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }
}
