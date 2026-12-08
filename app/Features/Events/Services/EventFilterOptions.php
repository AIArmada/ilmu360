<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Persons\Api\PersonLookup;
use App\Features\References\Api\ReferenceLookup;
use App\Platform\Location\LocationSlugResolver;
use App\Platform\Ui\Forms\AddressFields;

final class EventFilterOptions
{
    /**
     * @param  array<string, string>  $areas
     * @return array<string, string>
     */
    public function search(string $field, string $search, ?string $country, ?string $state, array $areas): array
    {
        $search = trim($search);

        if (mb_strlen($search) < 2 || mb_strlen($search) > 100) {
            return [];
        }

        return match ($field) {
            'institution_id' => app(InstitutionLookup::class)->locationOptions($country, $state, $areas, $search, 50),
            'person_ids' => app(PersonLookup::class)->directoryOptions($search, 50),
            'reference_ids' => app(ReferenceLookup::class)->searchOptions($search, 50),
            'domain_tag_ids' => $this->terms('domain', $search),
            'discipline_tag_ids' => $this->terms('discipline', $search),
            'source_tag_ids' => $this->terms('source', $search),
            'issue_tag_ids' => $this->terms('issue', $search),
            default => str_starts_with($field, 'area_assignments.') ? $this->areas(substr($field, 17), $search, $country, $state, $areas) : [],
        };
    }

    /**
     * @param  array<string, string>  $areas
     * @return array<string, string>
     */
    private function areas(string $role, string $search, ?string $country, ?string $state, array $areas): array
    {
        if ($country === null && $state === null) {
            return [];
        }

        $resolver = app(LocationSlugResolver::class);
        $first = $resolver->districtRoleForCountry($country);
        $second = $resolver->subdivisionRoleForCountry($country);

        if (! in_array($role, ['administrative_division', 'postal_locality', $first, $second], true)) {
            return [];
        }

        $parent = $role === $second ? ($areas[$first ?? ''] ?? $state) : $state;
        $normalized = mb_strtolower($search);

        return collect(AddressFields::areaOptionsForRole($country, $role, $parent))
            ->filter(static fn (string $label): bool => str_contains(mb_strtolower($label), $normalized))
            ->take(50)
            ->mapWithKeys(static fn (string $label, int|string $id): array => [(string) $id => $label])
            ->all();
    }

    /** @return array<string, string> */
    private function terms(string $code, string $search): array
    {
        return EventTerm::query()
            ->whereIn('event_taxonomy_id', EventTaxonomy::query()->where('code', $code)->where('is_active', true)->select('id'))
            ->where('is_active', true)
            ->whereLike('name', "%{$search}%")
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(50)
            ->pluck('name', 'id')
            ->mapWithKeys(static fn (string $label, mixed $id): array => [(string) $id => $label])
            ->all();
    }
}
