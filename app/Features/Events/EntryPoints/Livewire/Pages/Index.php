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
use App\Features\Engagement\Api\EventEngagement;
use App\Features\Engagement\Api\EventEngagementToggles;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventCategoryCatalog;
use App\Features\Events\Api\EventFormatPresenter;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Events\Support\EventListingFilterState;
use App\Features\Events\Support\PublicScheduleLeaf;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Api\ReferenceLookup;
use App\Models\User;
use App\Platform\Language\MalaysiaLanguageCatalog;
use App\Platform\Location\LocationSlugResolver;
use App\Platform\Location\PublicGeolocationPermission;
use App\Platform\Ui\Forms\AddressFields;
use App\Shared\Auth\IntendedRedirect;
use App\Shared\Cache\SelectionCatalog;
use App\Shared\Location\VisitorCountryResolving;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Schema;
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
#[Layout('layouts.app')]
#[Title('Upcoming Events')]
class Index extends Component implements HasForms
{
    use InteractsWithForms;
    use RestrictsFileUploadsToSchemaComponents;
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

    /**
     * Bumped on every full reset so the filter form subtree is replaced
     * instead of morphed. Filament selects keep their visible label in
     * Alpine state, which a morph does not refresh when server-side state
     * is cleared to empty.
     */
    public int $filterFormVersion = 0;

    /**
     * Whether the collapsible filter panel is open. Initialized once from
     * the active-filter state, then entangled with Alpine: panel visibility
     * must never be derived per-render, or every server update whose count
     * crosses zero re-initializes Alpine and snaps the panel shut (or pops
     * it open while typing the first search character).
     */
    public bool $filtersPanelOpen = false;

    /**
     * Whether the (heavy) filter form subtree has been mounted. The panel
     * opens instantly with the Lokasi bar; the Filament form below it is
     * rendered lazily to keep the first paint of listing pages cheap.
     */
    public bool $filterFormMounted = false;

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
        $this->filterFormMounted = $this->filtersPanelOpen;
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

    public function mountFilterForm(): void
    {
        $this->filterFormMounted = true;
    }

    public function openFiltersPanel(): void
    {
        $this->filtersPanelOpen = true;
        $this->filterFormMounted = true;
    }

    public function showsGeolocationControls(): bool
    {
        return app(PublicGeolocationPermission::class)->isGranted();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('filterData')
            ->columns([
                'default' => 1,
                'sm' => 2,
                'lg' => 3,
            ])
            ->schema([
                Section::make(__('Tarikh'))
                    ->extraAttributes(['class' => 'mi-advanced-filter-group'])
                    ->schema([
                        Select::make('date_shortcut')
                            ->label(__('Tarikh'))
                            ->options([
                                'all' => __('Semua'),
                                'today' => __('Hari ini'),
                                'tomorrow' => __('Esok'),
                                'this_week' => __('Minggu ini'),
                                'this_weekend' => __('Hujung minggu'),
                                'next_week' => __('Minggu depan'),
                                'this_month' => __('Bulan ini'),
                                'next_month' => __('Bulan depan'),
                                'custom' => __('Tentukan tarikh'),
                            ])
                            ->default('all')
                            ->selectablePlaceholder(false)
                            ->live()
                            ->afterStateUpdated(function (Set $set, $state): void {
                                // Any choice other than the custom range clears the
                                // hidden date pickers so "Semua" is a true no-constraint.
                                if ($state !== 'custom') {
                                    $set('starts_after', null);
                                    $set('starts_before', null);
                                }
                            })
                            ->extraAttributes(['data-signal-control' => 'date_shortcut']),

                        DatePicker::make('starts_after')
                            ->label(__('Dari'))
                            ->placeholder(__('Pilih tarikh mula'))
                            ->native(false)
                            ->extraAttributes(['data-signal-control' => 'starts_after'])
                            ->live()
                            ->visible(fn (Get $get): bool => ($get('date_shortcut') ?? 'all') === 'custom'),

                        DatePicker::make('starts_before')
                            ->label(__('Hingga'))
                            ->placeholder(__('Pilih tarikh akhir'))
                            ->native(false)
                            ->extraAttributes(['data-signal-control' => 'starts_before'])
                            ->live()
                            ->visible(fn (Get $get): bool => ($get('date_shortcut') ?? 'all') === 'custom'),
                    ]),

                Section::make(__('Format'))
                    ->extraAttributes(['class' => 'mi-advanced-filter-group'])
                    ->schema([
                        Select::make('event_format')
                            ->label(__('Format'))
                            ->placeholder(__('Semua format'))
                            ->searchable()
                            ->preload()
                            ->multiple()
                            ->options(EventFormatPresenter::options())
                            ->extraAttributes(['data-signal-control' => 'event_format'])
                            ->live(),
                    ]),

                Section::make(__('Masa'))
                    ->extraAttributes(['class' => 'mi-advanced-filter-group'])
                    ->schema([
                        Select::make('time_scope')
                            ->label(__('Time Scope'))
                            ->options([
                                'upcoming' => __('Upcoming'),
                                'past' => __('Past'),
                                'all' => __('All Time'),
                            ])
                            ->default('upcoming')
                            ->live(),

                        Select::make('timing_mode')
                            ->label(__('Timing Mode'))
                            ->placeholder(__('Any'))
                            ->options([
                                TimingMode::Absolute->value => TimingMode::Absolute->label(),
                                TimingMode::PrayerRelative->value => TimingMode::PrayerRelative->label(),
                            ])
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                if ($state !== TimingMode::PrayerRelative->value) {
                                    $set('prayer_time', []);
                                }

                                if ($state !== TimingMode::Absolute->value) {
                                    $set('starts_time_from', null);
                                    $set('starts_time_until', null);
                                }
                            })
                            ->live(),

                        Select::make('prayer_time')
                            ->label(__('Prayer Time'))
                            ->placeholder(__('Any'))
                            ->multiple()
                            ->visible(fn (Get $get): bool => $get('timing_mode') === TimingMode::PrayerRelative->value)
                            ->searchable()
                            ->options(collect(EventPrayerTime::cases())
                                ->mapWithKeys(fn (EventPrayerTime $prayerTime): array => [$prayerTime->value => $prayerTime->getLabel()])
                                ->all()
                            )
                            ->live(),

                        TimePicker::make('starts_time_from')
                            ->label(__('Masa Dari'))
                            ->helperText(__('Tapis berdasarkan masa mula majlis dari waktu ini.'))
                            ->placeholder(__('Any'))
                            ->seconds(false)
                            ->native(false)
                            ->visible(fn (Get $get): bool => $get('timing_mode') === TimingMode::Absolute->value)
                            ->live(),

                        TimePicker::make('starts_time_until')
                            ->label(__('Masa Hingga'))
                            ->helperText(__('Tapis berdasarkan masa mula majlis hingga waktu ini.'))
                            ->placeholder(__('Any'))
                            ->seconds(false)
                            ->native(false)
                            ->visible(fn (Get $get): bool => $get('timing_mode') === TimingMode::Absolute->value)
                            ->live(),
                    ]),

                Section::make(__('Lokasi majlis'))
                    ->extraAttributes(['class' => 'mi-advanced-filter-group'])
                    ->schema([
                        Select::make('country_id')
                            ->label(__('Country'))
                            ->placeholder(__('Any Country'))
                            ->searchable()
                            ->preload()
                            ->options(fn (): array => $this->countries
                                ->mapWithKeys(fn (AddressCountry $country): array => [(string) $country->getKey() => (string) $country->name])
                                ->all())
                            ->extraAttributes(['data-signal-control' => 'country_id'])
                            ->live(),

                        Select::make('state_id')
                            ->label($this->stateLabel())
                            ->placeholder(__('Pilih negeri'))
                            ->searchable()
                            ->preload()
                            ->disabled(fn (): bool => ! filled($this->country_id))
                            ->visible(fn (): bool => ! filled($this->country_id) || $this->states->isNotEmpty())
                            ->options(fn (): array => $this->states
                                ->mapWithKeys(fn (State $state): array => [(string) $state->getKey() => (string) $state->name])
                                ->all())
                            ->extraAttributes(['data-signal-control' => 'state_id'])
                            ->live(),

                        Select::make('area_assignments.administrative_division')
                            ->label(fn (): string => $this->divisionLabel())
                            ->placeholder(__('Any Division'))
                            ->searchable()
                            ->disabled(fn (): bool => ! filled($this->country_id) && ! filled($this->state_id))
                            ->visible(fn (): bool => AddressFields::areaOptionsForRole($this->country_id, 'administrative_division', $this->state_id) !== [])
                            ->getSearchResultsUsing(fn (Get $get, string $search): array => $this->searchAreaOptions(
                                role: 'administrative_division',
                                countryId: EventListingFilterState::normalizeNullableString($get('country_id')),
                                stateId: EventListingFilterState::normalizeNullableString($get('state_id')),
                                search: $search,
                            ))
                            ->getOptionLabelUsing(fn (?string $value): ?string => $this->areaOptionLabel($value))
                            ->extraAttributes(['data-signal-control' => 'area_assignments.administrative_division'])
                            ->live(),

                        Select::make('area_assignments.postal_locality')
                            ->label(fn (): string => $this->localityLabel())
                            ->placeholder(__('Any Locality'))
                            ->searchable()
                            ->disabled(fn (): bool => ! filled($this->country_id) && ! filled($this->state_id))
                            ->visible(fn (): bool => AddressFields::areaOptionsForRole($this->country_id, 'postal_locality', $this->state_id) !== [])
                            ->getSearchResultsUsing(fn (Get $get, string $search): array => $this->searchAreaOptions(
                                role: 'postal_locality',
                                countryId: EventListingFilterState::normalizeNullableString($get('country_id')),
                                stateId: EventListingFilterState::normalizeNullableString($get('state_id')),
                                search: $search,
                            ))
                            ->getOptionLabelUsing(fn (?string $value): ?string => $this->areaOptionLabel($value))
                            ->extraAttributes(['data-signal-control' => 'area_assignments.postal_locality'])
                            ->live(),

                        ...$this->areaSlotSelects(),

                        Select::make('institution_id')
                            ->label(__('Institution'))
                            ->placeholder(__('Any Institution'))
                            ->searchable()
                            ->getSearchResultsUsing(fn (Get $get, string $search): array => $this->searchInstitutionOptions(
                                countryId: EventListingFilterState::normalizeNullableString($get('country_id')),
                                stateId: EventListingFilterState::normalizeNullableString($get('state_id')),
                                areaAssignments: EventListingFilterState::normalizeAreaAssignments($get('area_assignments')),
                                search: $search,
                            ))
                            ->getOptionLabelUsing(fn (?string $value): ?string => $this->institutionOptionLabel($value))
                            ->helperText(__('Pilihan mengikut lokasi yang dipilih.'))
                            ->live(),
                    ]),

                Section::make(__('Bahasa'))
                    ->extraAttributes(['class' => 'mi-advanced-filter-group'])
                    ->schema([
                        Select::make('language_codes')
                            ->label(__('Bahasa'))
                            ->placeholder(__('Pilih bahasa...'))
                            ->helperText(__('Pilih satu atau lebih bahasa yang digunakan dalam majlis.'))
                            ->searchable()
                            ->preload()
                            ->multiple()
                            ->options(fn (): array => $this->languageOptions())
                            ->live(),
                    ]),

                Section::make(__('Penceramah'))
                    ->extraAttributes(['class' => 'mi-advanced-filter-group'])
                    ->schema([
                        Select::make('person_ids')
                            ->label(__('Penceramah'))
                            ->placeholder(__('Cari atau pilih penceramah...'))
                            ->helperText(__('Pilih satu atau lebih penceramah.'))
                            ->searchable()
                            ->multiple()
                            ->getSearchResultsUsing(fn (string $search): array => $this->searchPersonOptions($search))
                            ->getOptionLabelsUsing(fn (array $values): array => $this->personOptionLabels(array_values(array_filter($values, is_string(...)))))
                            ->extraAttributes(['data-signal-control' => 'person_ids'])
                            ->live(),
                    ]),

                Section::make(__('Topik & rujukan'))
                    ->extraAttributes(['class' => 'mi-advanced-filter-group'])
                    ->schema([
                        Select::make('event_category_ids')
                            ->label(__('Jenis majlis'))
                            ->placeholder(__('Semua jenis majlis'))
                            ->searchable()
                            ->preload()
                            ->multiple()
                            ->options(fn (): array => $this->eventCategoryOptions)
                            ->extraAttributes(['data-signal-control' => 'event_category_ids'])
                            ->live(),

                        Select::make('domain_tag_ids')
                            ->label(__('Topik / bidang'))
                            ->placeholder(__('Pilih topik…'))
                            ->searchable()
                            ->multiple()
                            ->getSearchResultsUsing(fn (string $search): array => $this->searchTermOptions('domain', $search))
                            ->getOptionLabelsUsing(fn (array $values): array => $this->termOptionLabels('domain', array_values(array_filter($values, is_string(...)))))
                            ->live(),

                        Select::make('discipline_tag_ids')
                            ->label(__('Topik lebih khusus'))
                            ->placeholder(__('Pilih topik khusus…'))
                            ->searchable()
                            ->multiple()
                            ->getSearchResultsUsing(fn (string $search): array => $this->searchTermOptions('discipline', $search))
                            ->getOptionLabelsUsing(fn (array $values): array => $this->termOptionLabels('discipline', array_values(array_filter($values, is_string(...)))))
                            ->live(),

                        Select::make('source_tag_ids')
                            ->label(__('Sumber Rujukan Utama'))
                            ->placeholder(__('Pilih sumber...'))
                            ->searchable()
                            ->multiple()
                            ->getSearchResultsUsing(fn (string $search): array => $this->searchTermOptions('source', $search))
                            ->getOptionLabelsUsing(fn (array $values): array => $this->termOptionLabels('source', array_values(array_filter($values, is_string(...)))))
                            ->live(),

                        Select::make('issue_tag_ids')
                            ->label(__('Tema / Isu'))
                            ->placeholder(__('Pilih atau taip untuk tambah tema...'))
                            ->searchable()
                            ->multiple()
                            ->getSearchResultsUsing(fn (string $search): array => $this->searchTermOptions('issue', $search))
                            ->getOptionLabelsUsing(fn (array $values): array => $this->termOptionLabels('issue', array_values(array_filter($values, is_string(...)))))
                            ->live(),

                        Select::make('reference_ids')
                            ->label(__('Rujukan Kitab/Buku'))
                            ->placeholder(__('Cari atau pilih rujukan...'))
                            ->searchable()
                            ->multiple()
                            ->getSearchResultsUsing(fn (string $search): array => $this->searchReferenceOptions($search))
                            ->getOptionLabelsUsing(fn (array $values): array => $this->referenceOptionLabels(array_values(array_filter($values, is_string(...)))))
                            ->live(),
                    ]),

                Section::make(__('Untuk siapa'))
                    ->extraAttributes(['class' => 'mi-advanced-filter-group'])
                    ->schema([
                        Select::make('gender')
                            ->label(__('Gender'))
                            ->placeholder(__('Any'))
                            ->options(collect(EventGenderRestriction::cases())
                                ->mapWithKeys(fn (EventGenderRestriction $gender): array => [$gender->value => $gender->getLabel()])
                                ->all()
                            )
                            ->live(),

                        Select::make('age_group')
                            ->label(__('Age Group'))
                            ->placeholder(__('Any Age Group'))
                            ->options(collect(EventAgeGroup::cases())
                                ->mapWithKeys(fn (EventAgeGroup $age): array => [$age->value => $age->getLabel()])
                                ->all()
                            )
                            ->multiple()
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                $ageGroups = EventListingFilterState::normalizeStringArray($state);

                                if (
                                    in_array(EventAgeGroup::Children->value, $ageGroups, true)
                                    || in_array(EventAgeGroup::AllAges->value, $ageGroups, true)
                                ) {
                                    $set('children_allowed', true);
                                }
                            }),

                        Select::make('children_allowed')
                            ->label(__('Children Allowed'))
                            ->placeholder(__('Any'))
                            ->options([
                                '1' => __('Yes'),
                                '0' => __('No'),
                            ])
                            ->live(),

                        Select::make('is_muslim_only')
                            ->label(__('Muslim Only'))
                            ->placeholder(__('Any'))
                            ->options([
                                '1' => __('Yes'),
                                '0' => __('No'),
                            ])
                            ->live(),
                    ]),
            ]);
    }

    public function updatedFilterData(mixed $value = null, ?string $key = null): void
    {
        $this->filterFormMounted = true;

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
        $this->filterFormMounted = true;

        $this->resetPage();
    }

    public function clearSearch(): void
    {
        $this->search = null;
        $this->filterData['search'] = null;
        $this->resetPage();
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
            if ($scheduleLeaf instanceof PublicScheduleLeaf) {
                $eventIds[] = $scheduleLeaf->eventId();
            }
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
     * @param  array<string, string>  $areaAssignments
     * @return array<string, string>
     */
    private function searchInstitutionOptions(
        ?string $countryId,
        ?string $stateId,
        array $areaAssignments,
        string $search = '',
    ): array {
        return app(InstitutionLookup::class)->locationOptions(
            countryId: $countryId,
            stateId: $stateId,
            areaAssignments: $areaAssignments,
            search: $search,
        );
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
     * Cascade-slot selects for the selected country. Slots whose role
     * collides with a fixed field (division) defer to that field.
     *
     * @return list<Select>
     */
    private function areaSlotSelects(): array
    {
        [$slot0, $slot1] = $this->slotRoles();

        $selects = [];

        if ($slot0 !== null && ! in_array($slot0, self::FIXED_AREA_ASSIGNMENT_ROLES, true)) {
            $selects[] = Select::make("area_assignments.{$slot0}")
                ->label(fn (): string => $this->districtLabel())
                ->placeholder(fn (): string => __('All :level', ['level' => $this->districtLabel()]))
                ->searchable()
                ->disabled(fn (): bool => ! filled($this->country_id) && ! filled($this->state_id))
                ->visible(fn (): bool => AddressFields::areaOptionsForRole($this->country_id, $slot0, $this->state_id) !== [])
                ->getSearchResultsUsing(fn (Get $get, string $search): array => $this->searchAreaOptions(
                    role: $slot0,
                    countryId: EventListingFilterState::normalizeNullableString($get('country_id')),
                    stateId: EventListingFilterState::normalizeNullableString($get('state_id')),
                    search: $search,
                ))
                ->getOptionLabelUsing(fn (?string $value): ?string => $this->areaOptionLabel($value))
                ->extraAttributes(['data-signal-control' => "area_assignments.{$slot0}"])
                ->live();
        }

        if ($slot1 !== null && ! in_array($slot1, self::FIXED_AREA_ASSIGNMENT_ROLES, true)) {
            $selects[] = Select::make("area_assignments.{$slot1}")
                ->label(fn (): string => $this->subdistrictLabel())
                ->placeholder(fn (): string => __('All :level', ['level' => $this->subdistrictLabel()]))
                ->searchable()
                ->disabled(fn (): bool => ! filled($this->country_id) && ! filled($this->state_id))
                ->visible(fn (): bool => $this->subdivisionSlotOptions() !== [])
                ->getSearchResultsUsing(fn (Get $get, string $search): array => $this->searchAreaOptions(
                    role: $slot1,
                    countryId: EventListingFilterState::normalizeNullableString($get('country_id')),
                    stateId: EventListingFilterState::normalizeNullableString($get('state_id')),
                    search: $search,
                    districtId: EventListingFilterState::normalizeAreaAssignments($get('area_assignments'))[$slot0 ?? ''] ?? null,
                ))
                ->getOptionLabelUsing(fn (?string $value): ?string => $this->areaOptionLabel($value))
                ->extraAttributes(['data-signal-control' => "area_assignments.{$slot1}"])
                ->live();
        }

        return $selects;
    }

    /**
     * @return array<int|string, string>
     */
    private function subdivisionSlotOptions(): array
    {
        [, $slot1] = $this->slotRoles();

        if ($slot1 === null) {
            return [];
        }

        return $this->searchAreaOptions(
            role: $slot1,
            countryId: EventListingFilterState::normalizeNullableString($this->country_id),
            stateId: EventListingFilterState::normalizeNullableString($this->state_id),
            districtId: EventListingFilterState::normalizeAreaAssignments($this->area_assignments)[$this->slotRoles()[0] ?? ''] ?? null,
        );
    }

    /**
     * @return array<string, string>
     */
    private function searchAreaOptions(
        string $role,
        ?string $countryId,
        ?string $stateId,
        string $search = '',
        ?string $districtId = null,
    ): array {
        if (! filled($stateId) && ! filled($countryId)) {
            return [];
        }

        $slot1 = app(LocationSlugResolver::class)->subdivisionRoleForCountry($countryId);

        // The second slot searches under the selected first-slot area,
        // falling back to the state (or the whole country) so deep areas
        // stay directly searchable without selecting every parent first.
        $parentId = $slot1 !== null && $role === $slot1 ? ($districtId ?? $stateId) : $stateId;

        $options = AddressFields::areaOptionsForRole($countryId, $role, $parentId);

        return $this->filterAreaOptions($options, $search);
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
     * @param  list<string>  $values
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
     * @param  array<int|string, string>  $options
     * @return array<string, string>
     */
    private function filterAreaOptions(array $options, string $search): array
    {
        $normalizedSearch = mb_strtolower(trim($search));

        return collect($options)
            ->when($normalizedSearch !== '', fn (Collection $matches): Collection => $matches
                ->filter(fn (string $label): bool => str_contains(mb_strtolower($label), $normalizedSearch)))
            ->take(50)
            ->mapWithKeys(fn (string $label, int|string $id): array => [(string) $id => $label])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function searchPersonOptions(string $search = ''): array
    {
        return app(PersonLookup::class)->directoryOptions($search);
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
     * @return array<string, string>
     */
    private function searchTermOptions(string $taxonomyCode, string $search): array
    {
        return $this->pluckOptions(
            EventTerm::query()
                ->whereIn('event_taxonomy_id', $this->activeTaxonomyIds($taxonomyCode))
                ->where('is_active', true)
                ->tap(fn (Builder $query): Builder => $this->applySearchConstraint($query, 'name', $search))
                ->orderBy('sort_order'),
            'name',
            50,
        );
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
     * @return array<string, string>
     */
    private function searchReferenceOptions(string $search): array
    {
        return app(ReferenceLookup::class)->searchOptions($search);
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

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function applySearchConstraint(Builder $query, string $column, string $search): Builder
    {
        $normalizedSearch = trim($search);

        if ($normalizedSearch === '') {
            return $query;
        }

        return $query->whereLike($column, "%{$normalizedSearch}%");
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
