<?php

namespace App\Features\Events\EntryPoints\Livewire\Pages;

use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressFormState;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Addressing\Features\Geography\Support\AddressAreaStateBridge;
use AIArmada\Addressing\Support\LocationLevelLabels;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Discovery\Api\SearchSignal;
use App\Features\Engagement\Api\EventEngagement;
use App\Features\Engagement\Api\EventEngagementToggles;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventCategoryCatalog;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Events\Support\EventListingFilterState;
use App\Features\Events\Support\PublicScheduleLeaf;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Persons\Api\PersonLookup;
use App\Features\References\Api\ReferenceLookup;
use App\Models\User;
use App\Platform\Language\MalaysiaLanguageCatalog;
use App\Platform\Location\LocationSlugResolver;
use App\Platform\Location\PublicGeolocationPermission;
use App\Shared\Auth\IntendedRedirect;
use App\Shared\Cache\SelectionCatalog;
use App\Shared\Location\VisitorCountryResolving;
use App\Shared\Signals\SignalRecorder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * @property-read Collection<int, AddressCountry> $countries
 * @property-read Collection<int, State> $states
 * @property-read array<string, string> $eventCategoryOptions
 */
#[Layout('layouts.public')]
#[Title('Upcoming Events')]
class Index extends Component
{
    use WithPagination;

    /**
     * Area roles with fixed filter selects. Form state always carries these
     * keys (null-filled) so nested bindings resolve; search criteria stay
     * sparse. The district/subdivision cascade slots resolve per country and
     * are merged in by {@see areaAssignmentRoles()}.
     */
    private const array FIXED_AREA_ASSIGNMENT_ROLES = [
        'administrative_division',
        'postal_locality',
    ];

    private const array BATCH_FILTER_FIELDS = [
        'date_shortcut', 'starts_after', 'starts_before', 'event_format', 'time_scope',
        'timing_mode', 'prayer_time', 'starts_time_from', 'starts_time_until',
        'language_codes', 'person_ids', 'event_category_ids', 'domain_tag_ids',
        'discipline_tag_ids', 'source_tag_ids', 'issue_tag_ids', 'reference_ids',
        'gender', 'age_group', 'children_allowed', 'is_muslim_only',
    ];

    #[Url]
    public ?string $search = null;

    #[Url]
    public ?bool $saved_only = null;

    #[Url]
    public ?bool $going_only = null;

    #[Url]
    public ?string $country_id = null;

    #[Url]
    public ?string $state_id = null;

    /** @var array<string, string> */
    #[Url]
    public array $area_assignments = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $language_codes = [];

    /**
     * @var list<string>|string|null
     */
    #[Url]
    public array|string|null $event_category_ids = [];

    #[Url]
    public ?string $gender = null;

    /**
     * @var list<string>
     */
    #[Url]
    public array $age_group = [];

    #[Url]
    public ?bool $children_allowed = null;

    #[Url]
    public ?bool $is_muslim_only = null;

    #[Url]
    public ?string $institution_id = null;

    /**
     * @var list<string>
     */
    #[Url]
    public array $person_ids = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $key_person_roles = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $moderator_ids = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $person_in_charge_ids = [];

    #[Url]
    public ?string $person_in_charge_search = null;

    /**
     * Free-text person name match across speakers and every key-person role.
     *
     * Still honoured when present in a saved search or a shared URL; the
     * sidebar now filters speakers through the `person_ids` multi-select.
     */
    #[Url]
    public ?string $person_name_search = null;

    /**
     * @var list<string>
     */
    #[Url]
    public array $imam_ids = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $khatib_ids = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $bilal_ids = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $discipline_tag_ids = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $domain_tag_ids = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $source_tag_ids = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $issue_tag_ids = [];

    /**
     * @var list<string>
     */
    #[Url]
    public array $reference_ids = [];

    #[Url]
    public ?string $starts_after = null;

    #[Url]
    public ?string $starts_before = null;

    /**
     * Single-select date shortcut (Semua | Hari ini | Esok | … | Tentukan tarikh).
     *
     * Form-only state (kept out of the URL on purpose): the canonical date range
     * travels as `starts_after`/`starts_before`, so saved searches and shared URLs
     * keep working. A named shortcut is resolved into `starts_after`/`starts_before`
     * by {@see normalizedUrlState()}; `custom` defers to the two date pickers.
     */
    public ?string $date_shortcut = null;

    #[Url]
    public ?string $time_scope = null;

    /**
     * @var list<string>|string|null
     */
    #[Url]
    public array|string|null $prayer_time = [];

    #[Url]
    public ?string $timing_mode = null;

    #[Url]
    public ?string $starts_time_from = null;

    #[Url]
    public ?string $starts_time_until = null;

    /**
     * @var list<string>|string|null
     */
    #[Url]
    public array|string|null $event_format = [];

    #[Url]
    public ?bool $has_event_url = null;

    #[Url]
    public ?bool $has_live_url = null;

    #[Url]
    public ?bool $has_end_time = null;

    #[Url]
    public ?string $lat = null;

    #[Url]
    public ?string $lng = null;

    #[Url]
    public int $radius_km = 15;

    #[Url]
    public string $sort = 'time';

    /**
     * @var array<string, mixed>
     */
    public array $filterData = [];

    public int $filterFormVersion = 0;

    public bool $filtersPanelOpen = false;

    /**
     * Landing preference for the filter panel. Links that already carry a
     * complete, ready-to-read result set (for example an institution's past
     * events) pass `filters_panel=closed` so results appear immediately;
     * active filters stay visible as chips and the panel can still be opened.
     */
    #[Url]
    public ?string $filters_panel = null;

    /**
     * @var array<string, Collection<int, string>>
     */
    private array $activeTaxonomyIdCache = [];

    /**
     * @var list<string>|null
     */
    private ?array $savedEventIdsForFilterCache = null;

    /**
     * @var list<string>|null
     */
    private ?array $goingEventIdsForFilterCache = null;

    /** @var LengthAwarePaginator<int, PublicScheduleLeaf>|null */
    private ?LengthAwarePaginator $scheduleItemsForRequest = null;

    public function mount(): void
    {
        if (! auth()->user() instanceof User) {
            $this->saved_only = null;
            $this->going_only = null;
        }

        $this->applyDefaultCountryScope();

        $normalized = $this->normalizedUrlState();

        $this->fillPublicPropertiesFromFilters($normalized);
        $this->filterData = $normalized;
        $this->filterData['area_assignments'] = $this->withAreaAssignmentDefaults($normalized['area_assignments']);
        $this->filtersPanelOpen = $this->filters_panel === 'open'
            || ($this->filters_panel !== 'closed' && $this->hasActiveFilters());
    }

    /**
     * Scope address filters to the visitor's country when the visitor has not
     * chosen one.
     *
     * The country carries no implicit meaning on its own — it only widens the
     * address cascade. The state, cascade-slot, division and locality fields
     * follow the resolved country's provider profile and are revealed by
     * their `visible()` guards. Countries without a provider simply leave
     * those levels empty.
     */
    private function applyDefaultCountryScope(): void
    {
        if (filled($this->country_id)) {
            return;
        }

        $this->country_id = app(VisitorCountryResolving::class)->resolve();
    }

    /**
     * The country the page falls back to when the visitor has not filtered.
     *
     * Used to keep the automatic scope out of the active-filter count so the
     * page does not look pre-filtered.
     */
    public function defaultCountryId(): ?string
    {
        return app(VisitorCountryResolving::class)->resolve();
    }

    /**
     * Count of active filters for the /majlis results page. Every narrowing
     * selection counts; the automatic visitor-country scope does not. The
     * homepage component overrides this to also exclude its defaults.
     */
    public function activeFilterCount(): int
    {
        $areaAssignments = $this->area_assignments;
        $defaultCountryId = $this->defaultCountryId();
        $hasCountryScope = filled($this->country_id) && $this->country_id !== $defaultCountryId;

        return collect([
            filled($this->search),
            $this->saved_only === true,
            $this->going_only === true,
            $hasCountryScope,
            filled($this->state_id),
            filled($areaAssignments['administrative_division'] ?? null),
            filled($areaAssignments['administrative_district'] ?? null),
            filled($areaAssignments['administrative_subdivision'] ?? null),
            filled($areaAssignments['postal_locality'] ?? null),
            filled($this->institution_id),
            count(array_filter($this->language_codes)) > 0,
            count(array_filter((array) $this->event_category_ids)) > 0,
            count(array_filter((array) $this->event_format)) > 0,
            filled($this->gender),
            count(array_filter($this->age_group)) > 0,
            $this->children_allowed !== null,
            $this->is_muslim_only !== null,
            count(array_filter($this->person_ids)) > 0,
            count(array_filter($this->key_person_roles)) > 0,
            count(array_filter($this->person_in_charge_ids)) > 0,
            filled($this->person_in_charge_search),
            filled($this->person_name_search),
            count(array_filter($this->moderator_ids)) > 0,
            count(array_filter($this->imam_ids)) > 0,
            count(array_filter($this->khatib_ids)) > 0,
            count(array_filter($this->bilal_ids)) > 0,
            count(array_filter($this->discipline_tag_ids)) > 0,
            count(array_filter($this->domain_tag_ids)) > 0,
            count(array_filter($this->source_tag_ids)) > 0,
            count(array_filter($this->issue_tag_ids)) > 0,
            count(array_filter($this->reference_ids)) > 0,
            filled($this->starts_after),
            filled($this->starts_before),
            filled($this->prayer_time),
            filled($this->timing_mode),
            filled($this->starts_time_from),
            filled($this->starts_time_until),
            $this->has_event_url !== null,
            $this->has_live_url !== null,
            $this->has_end_time !== null,
            ($this->time_scope ?? 'upcoming') !== 'upcoming',
            filled($this->lat),
        ])->filter()->count();
    }

    public function hasActiveFilters(): bool
    {
        return $this->activeFilterCount() > 0;
    }

    public function showsGeolocationControls(): bool
    {
        return app(PublicGeolocationPermission::class)->isGranted();
    }

    /** @return array<string, mixed> */
    public function batchFilterDraft(): array
    {
        $draft = array_intersect_key($this->filterData, array_flip(self::BATCH_FILTER_FIELDS));

        foreach (['children_allowed', 'is_muslim_only'] as $field) {
            $value = $draft[$field] ?? null;
            $draft[$field] = $value === null ? '' : ($value ? '1' : '0');
        }

        return $draft;
    }

    /** @param array<string, mixed> $draft */
    public function applyFilterDraft(array $draft): void
    {
        $fields = array_intersect_key($draft, array_flip(self::BATCH_FILTER_FIELDS));
        $rules = [];

        foreach (self::BATCH_FILTER_FIELDS as $field) {
            if (is_array(EventListingFilterState::defaults()[$field])) {
                $rules[$field] = ['sometimes', 'array', 'max:50'];
                $rules[$field.'.*'] = ['string', 'max:100'];
            } else {
                $rules[$field] = ['sometimes', 'nullable', 'string', 'max:100'];
            }
        }

        $fields = validator($fields, $rules)->validate();
        $this->filterData = array_replace($this->filterData, $fields);

        if (($this->filterData['date_shortcut'] ?? null) !== 'custom') {
            $this->filterData['starts_after'] = null;
            $this->filterData['starts_before'] = null;
        }

        if (($this->filterData['timing_mode'] ?? null) !== TimingMode::PrayerRelative->value) {
            $this->filterData['prayer_time'] = [];
        }

        if (($this->filterData['timing_mode'] ?? null) !== TimingMode::Absolute->value) {
            $this->filterData['starts_time_from'] = null;
            $this->filterData['starts_time_until'] = null;
        }

        if (array_intersect(EventListingFilterState::normalizeStringArray($this->filterData['age_group'] ?? []), [EventAgeGroup::Children->value, EventAgeGroup::AllAges->value]) !== []) {
            $this->filterData['children_allowed'] = true;
        }

        $this->updatedFilterData();
        $this->filterFormVersion++;
    }

    /** @param array<string, mixed>|null $normalized */
    private function recordFilterSignal(?array $normalized = null): void
    {
        $filters = $normalized ?? EventListingFilterState::fromControls($this->filterData);

        if (($filters['time_scope'] ?? null) === 'upcoming') {
            unset($filters['time_scope']);
        }

        if (($filters['country_id'] ?? null) === $this->defaultCountryId()) {
            unset($filters['country_id']);
        }

        if (blank($filters['lat'] ?? null) || blank($filters['lng'] ?? null)) {
            unset($filters['lat'], $filters['lng'], $filters['radius_km']);
        }

        $signal = SearchSignal::payload(
            query: is_string($filters['search'] ?? null) ? $filters['search'] : null,
            filters: $filters,
            surface: 'majlis.index',
            resultCount: null,
        );

        if ($signal === null) {
            return;
        }

        $signal['properties']['result_count'] = $this->scheduleItems()->total();
        $user = auth()->user();

        app(SignalRecorder::class)->record(
            eventName: $signal['event_name'],
            eventCategory: $signal['event_category'],
            actorId: $user instanceof User ? (string) $user->getKey() : null,
            properties: $signal['properties'],
            request: request(),
        );
    }

    public function updatedFilterData(mixed $value = null, ?string $key = null): void
    {
        [$slot0, $slot1] = $this->slotRoles();

        if ($key === 'country_id') {
            $this->filterData['state_id'] = null;
            $this->filterData['area_assignments'] = $this->withAreaAssignmentDefaults([]);
        } elseif ($key === 'state_id') {
            $this->filterData['area_assignments'] = $this->withAreaAssignmentDefaults([]);
        } elseif ($key === 'area_assignments.administrative_division') {
            // A slot colliding with the fixed division field defers to it
            // (see areaSlotSelects) and is never cleared here.
            if ($slot0 !== null && $slot0 !== 'administrative_division') {
                $this->filterData['area_assignments'][$slot0] = null;
            }

            if ($slot1 !== null && $slot1 !== 'administrative_division') {
                $this->filterData['area_assignments'][$slot1] = null;
            }
        } elseif ($slot0 !== null && $key === "area_assignments.{$slot0}") {
            if ($slot1 !== null) {
                $this->filterData['area_assignments'][$slot1] = null;
            }
        }

        if ($key === 'date_shortcut' && $value !== 'custom') {
            $this->filterData['starts_after'] = null;
            $this->filterData['starts_before'] = null;
        }

        if ($key === 'timing_mode') {
            if ($value !== TimingMode::PrayerRelative->value) {
                $this->filterData['prayer_time'] = [];
            }

            if ($value !== TimingMode::Absolute->value) {
                $this->filterData['starts_time_from'] = null;
                $this->filterData['starts_time_until'] = null;
            }
        }

        if ($key === 'age_group' && array_intersect(EventListingFilterState::normalizeStringArray($value), [EventAgeGroup::Children->value, EventAgeGroup::AllAges->value]) !== []) {
            $this->filterData['children_allowed'] = true;
        }

        $normalized = EventListingFilterState::fromControls($this->filterData);

        // A location change re-scopes the institution options. The selected
        // institution survives when it is still inside the new scope and is
        // reset only when it falls outside of it.
        if ($this->isLocationFilterKey($key) && ! $this->institutionWithinScope(
            $normalized['institution_id'] ?? null,
            $normalized['country_id'],
            $normalized['state_id'] ?? null,
            $normalized['area_assignments'],
        )) {
            $normalized['institution_id'] = null;
            $this->filterData['institution_id'] = null;
        }

        $this->fillPublicPropertiesFromFilters($normalized);
        $this->resetPage();
        $this->invalidateScheduleListing();
        $this->recordFilterSignal($normalized);
    }

    public function setLocation(float $lat, float $lng): void
    {
        $this->lat = (string) $lat;
        $this->lng = (string) $lng;
        $this->radius_km = 15;
        $this->sort = 'distance';

        $this->filterData['lat'] = $this->lat;
        $this->filterData['lng'] = $this->lng;
        $this->filterData['radius_km'] = $this->radius_km;
        $this->filterData['sort'] = $this->sort;

        $this->resetPage();
        $this->invalidateScheduleListing();
        $this->recordFilterSignal();
    }

    public function clearLocation(): void
    {
        $this->lat = null;
        $this->lng = null;

        $defaultSort = $this->sort === 'distance' ? 'time' : $this->sort;
        $this->sort = $defaultSort;

        $this->filterData['lat'] = null;
        $this->filterData['lng'] = null;
        $this->filterData['sort'] = $defaultSort;

        $this->resetPage();
        $this->invalidateScheduleListing();
        $this->recordFilterSignal();
    }

    #[On('events-clear-all-filters')]
    public function clearAllFilters(): void
    {
        $defaults = EventListingFilterState::defaults();

        $this->fillPublicPropertiesFromFilters($defaults);
        $this->filterData = $defaults;

        // Restore the visitor's country so "clear" returns to how the page
        // loaded rather than silently widening the search to every country.
        $this->applyDefaultCountryScope();

        $normalized = $this->normalizedUrlState();

        $this->fillPublicPropertiesFromFilters($normalized);
        $this->filterData = $normalized;
        $this->filterData['area_assignments'] = $this->withAreaAssignmentDefaults($normalized['area_assignments']);
        $this->filterFormVersion++;

        $this->resetPage();
        $this->invalidateScheduleListing();
    }

    public function clearSearch(): void
    {
        $this->search = null;
        $this->filterData['search'] = null;
        $this->resetPage();
        $this->invalidateScheduleListing();
    }

    public function toggleSavedOnly(): void
    {
        if (! auth()->user() instanceof User) {
            $this->redirect(IntendedRedirect::loginUrl(request()->fullUrl()), navigate: true);

            return;
        }

        $this->saved_only = $this->saved_only === true ? null : true;
        $this->filterData['saved_only'] = $this->saved_only;
        $this->resetPage();
        $this->invalidateScheduleListing();
    }

    public function toggleGoingOnly(): void
    {
        if (! auth()->user() instanceof User) {
            $this->redirect(IntendedRedirect::loginUrl(request()->fullUrl()), navigate: true);

            return;
        }

        $this->going_only = $this->going_only === true ? null : true;
        $this->filterData['going_only'] = $this->going_only;
        $this->resetPage();
        $this->invalidateScheduleListing();
    }

    public function setSort(string $sort): void
    {
        if (! in_array($sort, ['time', 'relevance', 'popular', 'distance'], true)) {
            return;
        }

        if ($sort === 'distance' && (! filled($this->lat) || ! filled($this->lng))) {
            return;
        }

        $this->sort = $sort;
        $this->filterData['sort'] = $sort;

        $this->resetPage();
        $this->invalidateScheduleListing();
    }

    protected function eventGoingReturnUrl(): string
    {
        $returnUrl = IntendedRedirect::sanitize(request()->headers->get('referer'));
        $directoryPath = route('events.index', absolute: false);

        return $returnUrl !== null && parse_url($returnUrl, PHP_URL_PATH) === $directoryPath
            ? $returnUrl
            : $directoryPath;
    }

    public function toggleGoing(string $eventId): void
    {
        $result = app(EventEngagementToggles::class)->toggleGoing($eventId, $this->eventGoingReturnUrl());

        if ($result !== null) {
            $this->redirect($result, navigate: true);

            return;
        }

        $this->invalidateEngagementListing();
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function goingEventIds(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        $eventIds = $this->visibleScheduleEventIds();

        if ($eventIds === []) {
            return [];
        }

        if ($this->goingEventIdsForFilterCache !== null) {
            return array_values(array_intersect($this->goingEventIdsForFilterCache, $eventIds));
        }

        return app(EventEngagement::class)->goingEventIdsFor((string) $user->getKey(), $eventIds);
    }

    public function toggleSave(string $eventId): void
    {
        $result = app(EventEngagementToggles::class)->toggleSave($eventId, $this->eventGoingReturnUrl());

        if ($result !== null) {
            $this->redirect($result, navigate: true);

            return;
        }

        $this->invalidateEngagementListing();
    }

    private function invalidateEngagementListing(): void
    {
        $this->savedEventIdsForFilterCache = null;
        $this->goingEventIdsForFilterCache = null;
        $this->invalidateScheduleListing();
    }

    public function updatedPaginators(): void
    {
        $this->invalidateScheduleListing();
    }

    private function invalidateScheduleListing(): void
    {
        $this->scheduleItemsForRequest = null;
        unset($this->scheduleItems, $this->savedEventIds, $this->goingEventIds);
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function savedEventIds(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        $eventIds = $this->visibleScheduleEventIds();

        if ($eventIds === []) {
            return [];
        }

        if ($this->savedEventIdsForFilterCache !== null) {
            return array_values(array_intersect($this->savedEventIdsForFilterCache, $eventIds));
        }

        return app(EventEngagement::class)->savedEventIdsFor((string) $user->getKey(), $eventIds);
    }

    /**
     * @return list<string>
     */
    private function visibleScheduleEventIds(): array
    {
        $eventIds = [];

        foreach ($this->scheduleItems()->items() as $scheduleLeaf) {
            $eventIds[] = $scheduleLeaf->eventId();
        }

        return $eventIds;
    }

    /**
     * @return Collection<int, AddressCountry>
     */
    #[Computed]
    public function countries(): Collection
    {
        $countries = array_map(static function (array $row): AddressCountry {
            $country = (new AddressCountry)->forceFill([
                'id' => $row['id'],
                'name' => $row['name'],
                'iso2' => $row['iso2'],
            ]);
            $country->exists = true;

            return $country;
        }, app(SelectionCatalog::class)->countryRows());

        return new \Illuminate\Database\Eloquent\Collection($countries);
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function eventCategoryOptions(): array
    {
        return app(EventCategoryCatalog::class)->options();
    }

    /**
     * @return Collection<int, State>
     */
    #[Computed]
    public function states(): Collection
    {
        if (! filled($this->country_id)) {
            return collect();
        }

        $options = app(LocationSlugResolver::class)->stateOptionsForCountry($this->country_id);

        if ($options === []) {
            return collect();
        }

        $countryId = $this->country_id;
        $states = [];

        foreach ($options as $stateId => $name) {
            $state = (new State)->forceFill([
                'id' => (string) $stateId,
                'country_id' => $countryId,
                'name' => $name,
            ]);
            $state->exists = true;

            $states[] = $state;
        }

        return new \Illuminate\Database\Eloquent\Collection($states);
    }

    /**
     * Area roles with filter selects: the fixed division/locality roles plus
     * the country's resolved cascade-slot roles.
     *
     * @return list<string>
     */
    private function areaAssignmentRoles(): array
    {
        return array_values(array_unique(array_merge(
            self::FIXED_AREA_ASSIGNMENT_ROLES,
            array_filter($this->slotRoles()),
        )));
    }

    /**
     * Cascade-slot roles for the selected country. The slots show the two
     * deepest area levels of the country's provider profile; a null slot
     * renders no field.
     *
     * @return array{?string, ?string}
     */
    private function slotRoles(): array
    {
        $countryId = EventListingFilterState::normalizeNullableString($this->country_id);
        $resolver = app(LocationSlugResolver::class);

        return [
            $resolver->districtRoleForCountry($countryId),
            $resolver->subdivisionRoleForCountry($countryId),
        ];
    }

    public function stateLabel(): string
    {
        return LocationLevelLabels::label(EventListingFilterState::normalizeNullableString($this->country_id), 'state_id', __('State / Province'));
    }

    public function districtLabel(): string
    {
        $countryId = EventListingFilterState::normalizeNullableString($this->country_id);
        $role = app(LocationSlugResolver::class)->districtRoleForCountry($countryId);

        return $role === null
            ? __('District')
            : LocationLevelLabels::label($countryId, $role, __('District'), EventListingFilterState::normalizeNullableString($this->state_id));
    }

    public function subdistrictLabel(): string
    {
        $countryId = EventListingFilterState::normalizeNullableString($this->country_id);
        $role = app(LocationSlugResolver::class)->subdivisionRoleForCountry($countryId);

        return $role === null
            ? __('Subdivision')
            : LocationLevelLabels::label($countryId, $role, __('Subdivision'), EventListingFilterState::normalizeNullableString($this->state_id), EventListingFilterState::normalizeAreaAssignments($this->area_assignments));
    }

    public function divisionLabel(): string
    {
        return LocationLevelLabels::label(
            EventListingFilterState::normalizeNullableString($this->country_id),
            'administrative_division',
            __('Division / Bahagian'),
            EventListingFilterState::normalizeNullableString($this->state_id),
            EventListingFilterState::normalizeAreaAssignments($this->area_assignments),
        );
    }

    public function localityLabel(): string
    {
        return LocationLevelLabels::label(
            EventListingFilterState::normalizeNullableString($this->country_id),
            'postal_locality',
            __('Locality'),
            EventListingFilterState::normalizeNullableString($this->state_id),
            EventListingFilterState::normalizeAreaAssignments($this->area_assignments),
        );
    }

    public function stateChipLabel(): string
    {
        $areaId = AddressAreaStateBridge::areaIdForState(EventListingFilterState::normalizeNullableString($this->state_id));

        if ($areaId !== null && app(SelectionCatalog::class)->rememberAddressValue(
            "area-type:{$areaId}",
            static function () use ($areaId): ?string {
                $type = AddressArea::query()->whereKey($areaId)->value('type');

                return is_string($type) ? $type : null;
            },
        ) === 'wilayah_persekutuan') {
            return __('WP');
        }

        return __('Negeri');
    }

    /**
     * @return array<string, string>
     */
    public function areaControls(): array
    {
        [$slot0, $slot1] = $this->slotRoles();
        $labels = [
            'administrative_division' => $this->divisionLabel(),
            'postal_locality' => $this->localityLabel(),
        ];

        if ($slot0 !== null && ! array_key_exists($slot0, $labels)) {
            $labels[$slot0] = $this->districtLabel();
        }

        if ($slot1 !== null && ! array_key_exists($slot1, $labels)) {
            $labels[$slot1] = $this->subdistrictLabel();
        }

        return $labels;
    }

    public function areaOptionLabel(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $id = AddressFormState::normalizeLocationId($value);

        if ($id === null) {
            return null;
        }

        return app(SelectionCatalog::class)->addressAreaNamesByIds([$id])[$id] ?? null;
    }

    /**
     * @param  list<mixed>  $values
     * @return array<string, string>
     */
    public function areaOptionLabels(array $values): array
    {
        $ids = array_values(array_filter(array_map(
            static fn (mixed $value): ?string => AddressFormState::normalizeLocationId(is_scalar($value) ? $value : null),
            $values,
        )));

        if ($ids === []) {
            return [];
        }

        return app(SelectionCatalog::class)->addressAreaNamesByIds($ids);
    }

    /**
     * @param  list<string>  $values
     * @return array<string, string>
     */
    public function personOptionLabels(array $values): array
    {
        $values = array_values(array_filter($values, static fn (string $value): bool => Str::isUuid($value)));

        if ($values === []) {
            return [];
        }

        return app(PersonLookup::class)->directoryLabels($values);
    }

    /**
     * @param  list<string>  $values
     * @return array<string, string>
     */
    public function termOptionLabels(string $taxonomyCode, array $values): array
    {
        if ($values === []) {
            return [];
        }

        return $this->pluckOptions(
            EventTerm::query()
                ->whereIn('event_taxonomy_id', $this->activeTaxonomyIds($taxonomyCode))
                ->where('is_active', true)
                ->whereIn('id', $values)
                ->orderBy('sort_order'),
            'name',
            count($values),
        );
    }

    /**
     * @return Collection<int, string>
     */
    private function activeTaxonomyIds(string $code): Collection
    {
        return $this->activeTaxonomyIdCache[$code] ??= EventTaxonomy::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->pluck('id');
    }

    /**
     * @param  list<string>  $values
     * @return array<string, string>
     */
    public function referenceOptionLabels(array $values): array
    {
        if ($values === []) {
            return [];
        }

        return app(ReferenceLookup::class)->optionLabels($values);
    }

    public function institutionOptionLabel(?string $value): ?string
    {
        $id = $value === null ? null : AddressFormState::normalizeLocationId($value);

        if ($id === null) {
            return null;
        }

        return app(InstitutionLookup::class)->visibleDisplayName($id);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array<string, string>
     */
    private function pluckOptions(Builder $query, string $labelColumn, int $limit): array
    {
        return $query
            ->limit($limit)
            ->pluck($labelColumn, 'id')
            ->mapWithKeys(fn (string $label, mixed $id): array => [(string) $id => $label])
            ->all();
    }

    private function isLocationFilterKey(?string $key): bool
    {
        if ($key === null) {
            return false;
        }

        return in_array($key, ['country_id', 'state_id'], true)
            || str_starts_with($key, 'area_assignments.');
    }

    /**
     * Whether the selected institution falls inside the selected location
     * scope, using the same constraints as the institution options.
     *
     * @param  array<string, string>  $areaAssignments
     */
    private function institutionWithinScope(
        mixed $institutionId,
        ?string $countryId,
        ?string $stateId,
        array $areaAssignments,
    ): bool {
        $institutionId = AddressFormState::normalizeLocationId($institutionId);

        if ($institutionId === null) {
            return true;
        }

        if ($countryId === null && $stateId === null && $areaAssignments === []) {
            return true;
        }

        return app(InstitutionLookup::class)->locationContains(
            institutionId: $institutionId,
            countryId: $countryId,
            stateId: $stateId,
            areaAssignments: $areaAssignments,
        );
    }

    /**
     * @return LengthAwarePaginator<int, PublicScheduleLeaf>
     */
    #[Computed]
    public function scheduleItems(): LengthAwarePaginator
    {
        if ($this->scheduleItemsForRequest instanceof LengthAwarePaginator) {
            return $this->scheduleItemsForRequest;
        }

        if ($this->savedOnlyHasNoMatches() || $this->goingOnlyHasNoMatches()) {
            return $this->scheduleItemsForRequest = $this->emptySchedulePaginator();
        }

        $filters = $this->normalizedUrlState();
        $searchFilters = $this->buildSearchFilters($filters);

        $discovery = app(PublicScheduleDiscoveryService::class);

        return $this->scheduleItemsForRequest = $discovery->search(
            query: $filters['search'],
            filters: $searchFilters,
            perPage: 12,
            sort: $filters['sort'],
            latitude: $filters['lat'] !== null ? (float) $filters['lat'] : null,
            longitude: $filters['lng'] !== null ? (float) $filters['lng'] : null,
            radiusKm: (int) $filters['radius_km'],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function buildSearchFilters(array $filters): array
    {
        $searchFilters = [
            'country_id' => $filters['country_id'],
            'state_id' => $filters['state_id'] ?? null,
            'area_assignments' => $filters['area_assignments'] ?? [],
            'language_codes' => $filters['language_codes'],
            'event_category_ids' => $filters['event_category_ids'],
            'gender' => $filters['gender'],
            'age_group' => $filters['age_group'],
            'children_allowed' => $filters['children_allowed'],
            'is_muslim_only' => $filters['is_muslim_only'],
            'institution_id' => $filters['institution_id'],
            'person_ids' => $filters['person_ids'],
            'key_person_roles' => $filters['key_person_roles'],
            'person_in_charge_ids' => $filters['person_in_charge_ids'],
            'person_in_charge_search' => $filters['person_in_charge_search'],
            'person_name_search' => $filters['person_name_search'],
            'moderator_ids' => $filters['moderator_ids'],
            'imam_ids' => $filters['imam_ids'],
            'khatib_ids' => $filters['khatib_ids'],
            'bilal_ids' => $filters['bilal_ids'],
            'discipline_tag_ids' => $filters['discipline_tag_ids'],
            'domain_tag_ids' => $filters['domain_tag_ids'],
            'source_tag_ids' => $filters['source_tag_ids'],
            'issue_tag_ids' => $filters['issue_tag_ids'],
            'reference_ids' => $filters['reference_ids'],
            'starts_after' => $filters['starts_after'],
            'starts_before' => $filters['starts_before'],
            'time_scope' => $filters['time_scope'] !== 'upcoming' ? $filters['time_scope'] : null,
            'prayer_time' => $filters['prayer_time'],
            'timing_mode' => $filters['timing_mode'],
            'starts_time_from' => $filters['starts_time_from'],
            'starts_time_until' => $filters['starts_time_until'],
            'event_format' => $filters['event_format'],
            'has_event_url' => $filters['has_event_url'],
            'has_live_url' => $filters['has_live_url'],
            'has_end_time' => $filters['has_end_time'],
        ];

        $searchFilters = array_filter($searchFilters, function (mixed $value): bool {
            if ($value === null || $value === '') {
                return false;
            }

            if (is_array($value)) {
                return $value !== [];
            }

            return true;
        });

        // The /majlis keyword search is event-focused: it matches event titles
        // only. Institution, person, and reference discovery live on their
        // dedicated pages (/institusi, /penceramah, /rujukan).
        $searchFilters['search_include_institutions'] = false;
        $searchFilters['search_include_persons'] = false;
        $searchFilters['search_include_references'] = false;

        if ($this->saved_only === true && auth()->user() instanceof User) {
            $searchFilters['saved_event_ids'] = $this->savedEventIdsForFilter();
        }

        if ($this->going_only === true && auth()->user() instanceof User) {
            $searchFilters['going_event_ids'] = $this->goingEventIdsForFilter();
        }

        return $searchFilters;
    }

    private function savedOnlyHasNoMatches(): bool
    {
        return $this->saved_only === true
            && auth()->user() instanceof User
            && $this->savedEventIdsForFilter() === [];
    }

    private function goingOnlyHasNoMatches(): bool
    {
        return $this->going_only === true
            && auth()->user() instanceof User
            && $this->goingEventIdsForFilter() === [];
    }

    /**
     * @return list<string>
     */
    private function savedEventIdsForFilter(): array
    {
        if ($this->savedEventIdsForFilterCache !== null) {
            return $this->savedEventIdsForFilterCache;
        }

        $user = auth()->user();

        if (! $user instanceof User) {
            return $this->savedEventIdsForFilterCache = [];
        }

        return $this->savedEventIdsForFilterCache = app(EventEngagement::class)
            ->savedEventIds((string) $user->getKey());
    }

    /**
     * @return list<string>
     */
    private function goingEventIdsForFilter(): array
    {
        if ($this->goingEventIdsForFilterCache !== null) {
            return $this->goingEventIdsForFilterCache;
        }

        $user = auth()->user();

        if (! $user instanceof User) {
            return $this->goingEventIdsForFilterCache = [];
        }

        return $this->goingEventIdsForFilterCache = app(EventEngagement::class)
            ->goingEventIds((string) $user->getKey());
    }

    /**
     * @return LengthAwarePaginator<int, PublicScheduleLeaf>
     */
    private function emptySchedulePaginator(): LengthAwarePaginator
    {
        return new Paginator(
            items: collect(),
            total: 0,
            perPage: 12,
            currentPage: max(1, (int) $this->getPage()),
            options: ['path' => request()->url(), 'query' => request()->query()],
        );
    }

    /**
     * @return array<string, string>
     */
    public function languageOptions(): array
    {
        $preferredOrder = MalaysiaLanguageCatalog::codes();
        $preferredLabels = MalaysiaLanguageCatalog::labels();
        $catalogOptions = app(SelectionCatalog::class)->languageOptions('code', $preferredLabels);
        $options = [];

        foreach ($preferredOrder as $code) {
            if (! array_key_exists($code, $catalogOptions)) {
                continue;
            }

            $options[$code] = $catalogOptions[$code].' ('.($code === 'ms' ? 'BM' : strtoupper($code)).')';
        }

        return $options;
    }

    public function render(): View
    {
        return view('livewire.pages.events.index');
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizedUrlState(): array
    {
        return EventListingFilterState::fromUrl([
            'search' => $this->search,
            'saved_only' => $this->saved_only,
            'going_only' => $this->going_only,
            'country_id' => $this->country_id,
            'state_id' => $this->state_id,
            'area_assignments' => $this->area_assignments,
            'language_codes' => $this->language_codes,
            'event_category_ids' => $this->event_category_ids,
            'gender' => $this->gender,
            'age_group' => $this->age_group,
            'children_allowed' => $this->children_allowed,
            'is_muslim_only' => $this->is_muslim_only,
            'institution_id' => $this->institution_id,
            'person_ids' => $this->person_ids,
            'key_person_roles' => $this->key_person_roles,
            'person_in_charge_ids' => $this->person_in_charge_ids,
            'person_in_charge_search' => $this->person_in_charge_search,
            'person_name_search' => $this->person_name_search,
            'moderator_ids' => $this->moderator_ids,
            'imam_ids' => $this->imam_ids,
            'khatib_ids' => $this->khatib_ids,
            'bilal_ids' => $this->bilal_ids,
            'discipline_tag_ids' => $this->discipline_tag_ids,
            'domain_tag_ids' => $this->domain_tag_ids,
            'source_tag_ids' => $this->source_tag_ids,
            'issue_tag_ids' => $this->issue_tag_ids,
            'reference_ids' => $this->reference_ids,
            'starts_after' => $this->starts_after,
            'starts_before' => $this->starts_before,
            'date_shortcut' => $this->date_shortcut,
            'time_scope' => $this->time_scope,
            'prayer_time' => $this->prayer_time,
            'timing_mode' => $this->timing_mode,
            'starts_time_from' => $this->starts_time_from,
            'starts_time_until' => $this->starts_time_until,
            'event_format' => $this->event_format,
            'has_event_url' => $this->has_event_url,
            'has_live_url' => $this->has_live_url,
            'has_end_time' => $this->has_end_time,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'radius_km' => $this->radius_km,
            'sort' => $this->sort,
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function fillPublicPropertiesFromFilters(array $filters): void
    {
        $this->search = $filters['search'];
        $this->saved_only = $filters['saved_only'] ?? null;
        $this->going_only = $filters['going_only'] ?? null;
        $this->country_id = $filters['country_id'];
        $this->state_id = $filters['state_id'] ?? null;
        $this->area_assignments = $filters['area_assignments'];
        $this->language_codes = $filters['language_codes'];
        $this->event_category_ids = $filters['event_category_ids'];
        $this->gender = $filters['gender'];
        $this->age_group = $filters['age_group'];
        $this->children_allowed = $filters['children_allowed'];
        $this->is_muslim_only = $filters['is_muslim_only'];
        $this->institution_id = $filters['institution_id'];
        $this->person_ids = $filters['person_ids'];
        $this->key_person_roles = $filters['key_person_roles'];
        $this->person_in_charge_ids = $filters['person_in_charge_ids'];
        $this->person_in_charge_search = $filters['person_in_charge_search'];
        $this->person_name_search = $filters['person_name_search'];
        $this->moderator_ids = $filters['moderator_ids'];
        $this->imam_ids = $filters['imam_ids'];
        $this->khatib_ids = $filters['khatib_ids'];
        $this->bilal_ids = $filters['bilal_ids'];
        $this->discipline_tag_ids = $filters['discipline_tag_ids'];
        $this->domain_tag_ids = $filters['domain_tag_ids'];
        $this->source_tag_ids = $filters['source_tag_ids'];
        $this->issue_tag_ids = $filters['issue_tag_ids'];
        $this->reference_ids = $filters['reference_ids'];
        $this->starts_after = $filters['starts_after'];
        $this->starts_before = $filters['starts_before'];
        $this->date_shortcut = $filters['date_shortcut'] ?? 'all';
        $this->time_scope = $filters['time_scope'];
        $this->prayer_time = $filters['prayer_time'];
        $this->timing_mode = $filters['timing_mode'];
        $this->starts_time_from = $filters['starts_time_from'];
        $this->starts_time_until = $filters['starts_time_until'];
        $this->event_format = $filters['event_format'];
        $this->has_event_url = $filters['has_event_url'];
        $this->has_live_url = $filters['has_live_url'];
        $this->has_end_time = $filters['has_end_time'];
        $this->lat = $filters['lat'];
        $this->lng = $filters['lng'];
        $this->radius_km = $filters['radius_km'];
        $this->sort = $filters['sort'];
    }

    /**
     * @param  array<string, ?string>  $assignments
     * @return array<string, ?string>
     */
    private function withAreaAssignmentDefaults(array $assignments): array
    {
        return $assignments + array_fill_keys($this->areaAssignmentRoles(), null);
    }
}
