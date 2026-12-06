<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Actions;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\CreateSavedSearch;
use AIArmada\CommerceSupport\Features\UserPreferences\Api\NotificationCadence;
use AIArmada\CommerceSupport\Features\UserPreferences\Exceptions\SavedSearchQuotaExceeded;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use App\Features\Discovery\Api\SearchFilterNormalizer;
use App\Features\SavedSearches\Exceptions\SavedSearchLimitReachedException;
use App\Features\SavedSearches\Queries\ResolveSavedSearchOwner;
use App\Shared\Auth\UserMorphType;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class CreateSavedSearchAction
{
    use AsAction;

    public function __construct(
        private SearchFilterNormalizer $filterNormalizer,
        private ResolveSavedSearchOwner $owners,
        private CreateSavedSearch $writer,
        private UserMorphType $userMorphType,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(string $ownerType, string $ownerId, array $attributes): SavedSearch
    {
        if ($ownerType !== $this->userMorphType->morphClass() || ! Str::isUuid($ownerId)) {
            throw ValidationException::withMessages(['owner' => __('The selected account is invalid.')]);
        }

        Validator::make($attributes, [
            'name' => 'required|string|max:100',
            'query' => 'nullable|string|max:255',
            'filters' => 'nullable|array',
            'radius_km' => 'nullable|integer|min:1|max:1000',
            'lat' => 'nullable|required_with:radius_km|numeric|between:-90,90',
            'lng' => 'nullable|required_with:radius_km|numeric|between:-180,180',
            'notify' => ['required', Rule::enum(NotificationCadence::class)],
        ])->validate();

        try {
            return $this->writer->execute($this->owners->resolve($ownerType, $ownerId), $this->normalizeAttributes($attributes));
        } catch (SavedSearchQuotaExceeded $exception) {
            throw new SavedSearchLimitReachedException($exception->maximum);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{
     *     name: string,
     *     query: string|null,
     *     filters: array<string, mixed>|null,
     *     radius_km: int|null,
     *     lat: float|null,
     *     lng: float|null,
     *     notify: string
     * }
     */
    private function normalizeAttributes(array $attributes): array
    {
        return [
            'name' => (string) $attributes['name'],
            'query' => array_key_exists('query', $attributes) && $attributes['query'] !== null
                ? (string) $attributes['query']
                : null,
            'filters' => $this->filterNormalizer->normalizeForStorage($attributes['filters'] ?? null),
            'radius_km' => array_key_exists('radius_km', $attributes) && $attributes['radius_km'] !== null
                ? (int) $attributes['radius_km']
                : null,
            'lat' => array_key_exists('lat', $attributes) && $attributes['lat'] !== null
                ? (float) $attributes['lat']
                : null,
            'lng' => array_key_exists('lng', $attributes) && $attributes['lng'] !== null
                ? (float) $attributes['lng']
                : null,
            'notify' => (string) $attributes['notify'],
        ];
    }
}
