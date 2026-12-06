<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Actions;

use AIArmada\CommerceSupport\Features\UserPreferences\Actions\UpdateSavedSearch;
use AIArmada\CommerceSupport\Features\UserPreferences\Api\NotificationCadence;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use App\Features\Discovery\Api\SearchFilterNormalizer;
use App\Features\SavedSearches\Queries\ResolveSavedSearchOwner;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class UpdateSavedSearchAction
{
    use AsAction;

    public function __construct(
        private SearchFilterNormalizer $filterNormalizer,
        private ResolveSavedSearchOwner $owners,
        private UpdateSavedSearch $writer,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(SavedSearch $savedSearch, array $attributes): SavedSearch
    {
        Validator::make($attributes, [
            'name' => 'sometimes|required|string|max:100',
            'query' => 'nullable|string|max:255',
            'filters' => 'nullable|array',
            'radius_km' => 'nullable|integer|min:1|max:1000',
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'notify' => ['sometimes', 'required', Rule::enum(NotificationCadence::class)],
        ])->validate();

        return $this->writer->execute(
            $this->owners->resolve($savedSearch->user_type, $savedSearch->user_id),
            (string) $savedSearch->getKey(),
            $this->normalizeAttributes($attributes),
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalizeAttributes(array $attributes): array
    {
        $normalized = [];

        if (array_key_exists('name', $attributes)) {
            $normalized['name'] = (string) $attributes['name'];
        }

        if (array_key_exists('query', $attributes)) {
            $normalized['query'] = $attributes['query'] !== null
                ? (string) $attributes['query']
                : null;
        }

        if (array_key_exists('filters', $attributes)) {
            $normalized['filters'] = $this->normalizeFilters($attributes['filters']);
        }

        if (array_key_exists('radius_km', $attributes)) {
            $normalized['radius_km'] = $attributes['radius_km'] !== null
                ? (int) $attributes['radius_km']
                : null;
        }

        if (array_key_exists('lat', $attributes)) {
            $normalized['lat'] = $attributes['lat'] !== null
                ? (float) $attributes['lat']
                : null;
        }

        if (array_key_exists('lng', $attributes)) {
            $normalized['lng'] = $attributes['lng'] !== null
                ? (float) $attributes['lng']
                : null;
        }

        if (array_key_exists('notify', $attributes) && $attributes['notify'] !== null) {
            $normalized['notify'] = (string) $attributes['notify'];
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeFilters(mixed $filters): ?array
    {
        return $this->filterNormalizer->normalizeForStorage($filters);
    }
}
