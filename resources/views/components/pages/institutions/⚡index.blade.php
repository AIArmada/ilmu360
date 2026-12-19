<?php

use AIArmada\Addressing\Support\LocationLevelLabels;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Engagement\Api\EngagementSubjectType;
use App\Features\Engagement\Api\SubjectFollowCommands;
use App\Features\Engagement\Api\SubjectFollows;
use App\Features\Engagement\Services\DirectoryFollowSubjectResolver;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Queries\InstitutionDirectoryQuery;
use App\Models\User;
use App\Platform\Location\LocationSlugResolver;
use App\Platform\Search\DirectoryContinuationPaginator;
use App\Platform\Search\DirectoryRotation;
use App\Platform\Ui\Forms\AddressFields;
use App\Shared\Auth\IntendedRedirect;
use App\Shared\Location\VisitorCountryResolving;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new
    #[Layout('layouts.public')]
    #[Title('Institutions - ilmu360°')]
    class extends Component
    {
        use WithPagination;

        #[Url]
        public ?string $search = null;

        #[Url(history: true)]
        public ?string $directory_seed = null;

        #[Url(history: true)]
        public ?string $directory_cursor = null;

        /**
         * Location filters as URL slugs (country=malaysia&state=johor). Queries
         * still filter by IDs via locationIds(); slugs resolve through cached
         * maps scoped exactly like the dropdowns that offer them.
         */
        #[Url]
        public ?string $country = null;

        #[Url]
        public ?string $state = null;

        #[Url]
        public ?string $city = null;

        #[Url]
        public ?string $locality = null;

        #[Url]
        public ?bool $followed_only = null;

        /**
         * Provider-defined area slugs keyed by their assignment roles.
         *
         * @var array<string, ?string>
         */
        #[Url]
        public array $areas = [];

        private bool $defaultCountrySlugResolved = false;

        private ?string $resolvedDefaultCountrySlug = null;

        /**
         * @var array{country_id: ?string, state_id: ?string, city_id: ?string, locality_id: ?string, area_ids: array<string, ?string>}|null
         */
        private ?array $memoizedLocationIds = null;

        public function mount(): void
        {
            $user = auth()->user();
            $this->directory_seed = DirectoryRotation::continuationSeed($this->directory_seed);

            if (! $user instanceof User) {
                $this->followed_only = null;
            }

            if ($this->country === null) {
                $this->country = $this->defaultCountrySlug();
            }

            $this->normalizeLocationSlugs();
            $this->autoSelectSingleLocationChildren();
        }

        #[Computed]
        public function countries(): array
        {
            return $this->locationSlugResolver()->countryMaps()['options'];
        }

        #[Computed]
        public function institutions(): LengthAwarePaginatorContract
        {
            return app(InstitutionDirectoryQuery::class)->paginate(
                search: $this->normalizedSearch(),
                locationIds: $this->locationIds(),
                followedOnly: $this->followed_only === true,
                followingInstitutionIds: $this->followedOnlyIds(),
                page: max(1, (int) $this->getPage()),
                paginationMeta: $this->paginationMeta(),
                directorySeed: $this->directory_seed,
                directoryCursor: $this->directory_cursor,
                actorId: auth()->user() instanceof User ? (string) auth()->id() : null,
            );
        }

        #[Computed]
        public function states(): array
        {
            $countryId = $this->locationIds()['country_id'];

            if ($countryId === null) {
                return [];
            }

            return $this->locationSlugResolver()->stateMaps($countryId)['options'];
        }

        #[Computed]
        public function districts(): array
        {
            $ids = $this->locationIds();

            return $this->locationSlugResolver()->districtMaps($ids['state_id'], $ids['country_id'])['options'];
        }

        #[Computed]
        public function cities(): array
        {
            // A city is never a valid first step in the cascade. The admin form
            // only exposes it after a state is selected, and Malaysia does not
            // expose it at all once its district/local-area profile applies.
            if (! filled($this->state)) {
                return [];
            }

            $ids = $this->locationIds();

            if ($this->localities() !== []) {
                return [];
            }

            // Follow the admin address form: once a country's profile exposes
            // district/local-area hierarchy, City is redundant and must not be
            // offered as a parallel filter. Malaysia uses the role-specific path;
            // other provider countries resolve through their own area slots.
            if (
                AddressFields::shouldShowDistrictField($ids['state_id'], $ids['country_id'])
                || AddressFields::shouldShowSubdistrictField($ids['state_id'], null, $ids['country_id'])
                || $this->districts() !== []
            ) {
                return [];
            }

            return $this->locationSlugResolver()->cityMaps($ids['state_id'], $ids['country_id'])['options'];
        }

        #[Computed]
        public function localities(): array
        {
            if (! filled($this->state)) {
                return [];
            }

            $ids = $this->locationIds();

            if (! $this->isLocalityFilterOpen($ids)) {
                return [];
            }

            return $this->locationSlugResolver()->localityMaps($ids['state_id'], $ids['country_id'], $ids['area_ids'])['options'];
        }

        /**
         * Merged subdivision + locality control, or null when addressing says
         * to render them separately. Values are prefixed with their kind so a
         * pick resolves into the role-keyed area map or locality filter.
         *
         * @return array{role: string, label: string, value: ?string, subdivisions: array<string, string>, localities: array<string, string>}|null
         */
        #[Computed]
        public function groupedSubdivisionLocality(): ?array
        {
            $ids = $this->locationIds();

            if (! $this->locationSlugResolver()->shouldGroupSubdivisionLocality($ids['country_id'], $ids['state_id'])) {
                return null;
            }

            $subdivision = null;

            foreach ($this->areaFilters() as $filter) {
                if ($filter['role'] === 'administrative_subdivision') {
                    $subdivision = $filter;
                }
            }

            $localities = $this->localities();

            if ($subdivision === null || $subdivision['options'] === [] || $localities === []) {
                return null;
            }

            $subdivisionSlug = $this->areas['administrative_subdivision'] ?? null;

            return [
                'role' => 'administrative_subdivision',
                'label' => $subdivision['label'].' / '.$this->localityLabel(),
                'value' => $subdivisionSlug !== null
                    ? 'area:'.$subdivisionSlug
                    : ($this->locality !== null ? 'locality:'.$this->locality : null),
                'subdivisions' => $subdivision['options'],
                'localities' => $localities,
            ];
        }

        /**
         * @return list<array{role: string, label: string, value: ?string, options: array<string, string>}>
         */
        #[Computed]
        public function areaFilters(): array
        {
            $ids = $this->locationIds();
            $countryId = $ids['country_id'];

            if ($countryId === null) {
                return [];
            }

            $filters = [];
            $hasVisibleFilter = false;

            foreach ($this->locationSlugResolver()->areaRolesForCountry($countryId) as $role) {
                if (! $this->isAreaFilterOpen($role)) {
                    break;
                }

                $options = $this->areaOptionsForRole($role);

                if ($options === []) {
                    if ($hasVisibleFilter) {
                        break;
                    }

                    // Some provider profiles describe a level that is already
                    // represented by the selected state relation. Skip that
                    // non-selectable level and start at the first populated one.
                    continue;
                }

                $filters[] = [
                    'role' => $role,
                    'label' => LocationLevelLabels::label($countryId, $role, __('Administrative area'), $ids['state_id'], $ids['area_ids']),
                    'value' => $this->areas[$role] ?? null,
                    'options' => $options,
                ];
                $hasVisibleFilter = true;

                if (! filled($this->areas[$role] ?? null)) {
                    break;
                }
            }

            return $filters;
        }

        #[Computed]
        public function subdistricts(): array
        {
            $ids = $this->locationIds();
            $countryId = $ids['country_id'];
            $role = $this->locationSlugResolver()->subdivisionRoleForCountry($countryId);

            if ($countryId === null || $role === null) {
                return [];
            }

            $parentId = $this->locationSlugResolver()->areaParentIdForRole(
                $countryId,
                $role,
                $ids['state_id'],
                $ids['area_ids'],
            );

            return $this->locationSlugResolver()->areaMapsForRole($countryId, $role, $parentId)['options'];
        }

        public function stateLabel(): string
        {
            return LocationLevelLabels::label($this->locationIds()['country_id'], 'state_id', __('State / Province'));
        }

        public function districtLabel(): string
        {
            $ids = $this->locationIds();
            $role = $this->locationSlugResolver()->districtRoleForCountry($ids['country_id']);

            return $role === null
                ? __('District')
                : LocationLevelLabels::label($ids['country_id'], $role, __('District'), $ids['state_id'], $ids['area_ids']);
        }

        public function subdistrictLabel(): string
        {
            $ids = $this->locationIds();
            $role = $this->locationSlugResolver()->subdivisionRoleForCountry($ids['country_id']);

            return $role === null
                ? __('Subdivision')
                : LocationLevelLabels::label($ids['country_id'], $role, __('Subdivision'), $ids['state_id'], $ids['area_ids']);
        }

        public function localityLabel(): string
        {
            $ids = $this->locationIds();

            return LocationLevelLabels::label($ids['country_id'], 'postal_locality', __('Locality / Precinct / Kampung'), $ids['state_id'], $ids['area_ids']);
        }

        public function isParentlessAreaProfileSelection(): bool
        {
            $ids = $this->locationIds();

            return AddressFields::shouldShowSubdistrictField($ids['state_id'], null, $ids['country_id'])
                && ! AddressFields::shouldShowDistrictField($ids['state_id'], $ids['country_id']);
        }

        public function isDistrictFilterDisabled(): bool
        {
            if ($this->districts() === []) {
                return true;
            }

            // Slot 1 hangs off the state dropdown when the country has a state
            // level, otherwise directly off the country (stateless profiles like
            // Singapore, where $state can never be filled).
            return $this->states() !== []
                ? ! filled($this->state)
                : ! filled($this->country);
        }

        private function autoSelectSingleLocationChildren(): void
        {
            if (! filled($this->state)) {
                return;
            }

            $grouped = $this->groupedSubdivisionLocality();

            if ($grouped !== null) {
                if (count($grouped['subdivisions']) + count($grouped['localities']) === 1 && $grouped['value'] === null) {
                    $single = count($grouped['subdivisions']) === 1
                        ? array_key_first($grouped['subdivisions'])
                        : array_key_first($grouped['localities']);

                    if (is_string($single)) {
                        if (count($grouped['subdivisions']) === 1) {
                            $this->areas[$grouped['role']] = $single;
                        } else {
                            $this->locality = $single;
                        }
                    }
                }

                return;
            }

            $localities = $this->localities();

            if (count($localities) === 1 && ! filled($this->locality)) {
                $singleLocality = array_key_first($localities);

                if (is_string($singleLocality)) {
                    $this->locality = $singleLocality;
                    $this->memoizedLocationIds = null;
                }

                return;
            }
        }

        /**
         * @return array<string, string>
         */
        private function areaOptionsForRole(string $role): array
        {
            $ids = $this->locationIds();
            $countryId = $ids['country_id'];

            if ($countryId === null) {
                return [];
            }

            $parentId = $this->locationSlugResolver()->areaParentIdForRole(
                $countryId,
                $role,
                $ids['state_id'],
                $ids['area_ids'],
            );

            return $this->locationSlugResolver()->areaMapsForRole($countryId, $role, $parentId)['options'];
        }

        private function isAreaFilterOpen(string $role): bool
        {
            $ids = $this->locationIds();
            $countryId = $ids['country_id'];
            $parentRole = $this->locationSlugResolver()->areaEffectiveParentRoleForCountry($countryId, $role, $ids['state_id']);

            return match ($parentRole) {
                'state' => filled($this->state),
                null => true,
                default => filled($this->areas[$parentRole] ?? null),
            };
        }

        /**
         * @param  array{country_id: ?string, state_id: ?string, area_ids: array<string, ?string>}  $ids
         */
        private function isLocalityFilterOpen(array $ids): bool
        {
            $parentRole = $this->locationSlugResolver()->areaEffectiveParentRoleForCountry(
                $ids['country_id'] ?? null,
                'postal_locality',
                $ids['state_id'] ?? null,
            );

            return match ($parentRole) {
                'state' => filled($this->state),
                null => true,
                default => filled($this->areas[$parentRole] ?? null),
            };
        }

        public function continueDirectory(): void
        {
            $paginator = $this->institutions;

            if (! $paginator instanceof DirectoryContinuationPaginator || $paginator->nextCursor === null) {
                return;
            }

            $this->directory_seed = $paginator->directorySeed;
            $this->directory_cursor = $paginator->nextCursor;
            $this->resetPage();
            unset($this->institutions, $this->followingCardIds);
        }

        public function restartDirectory(): void
        {
            $this->directory_cursor = null;
            $this->directory_seed = DirectoryRotation::continuationSeed(null);
            $this->resetPage();
            unset($this->institutions, $this->followingCardIds);
        }

        public function updatedSearch(): void
        {
            $this->restartDirectory();
        }

        public function updatedCountry(): void
        {
            $this->state = null;
            $this->city = null;
            $this->locality = null;
            $this->areas = [];
            $this->memoizedLocationIds = null;
            $this->restartDirectory();
        }

        public function updatedState(): void
        {
            $this->city = null;
            $this->locality = null;
            $this->areas = [];
            $this->memoizedLocationIds = null;
            $this->autoSelectSingleLocationChildren();
            $this->restartDirectory();
        }

        public function updatedAreas(mixed $value, ?string $key = null): void
        {
            if ($key !== null) {
                $this->resetAreaDescendants($key);
            }

            $this->memoizedLocationIds = null;
            $this->autoSelectSingleLocationChildren();
            $this->restartDirectory();
        }

        public function updatedCity(): void
        {
            $this->memoizedLocationIds = null;
            $this->restartDirectory();
        }

        public function updatedLocality(): void
        {
            $this->memoizedLocationIds = null;
            $this->restartDirectory();
        }

        public function selectGroupedSubdivisionLocality(?string $value): void
        {
            $role = $this->locationSlugResolver()->subdivisionRoleForCountry($this->locationIds()['country_id']);

            if ($role !== 'administrative_subdivision') {
                return;
            }

            $kind = null;
            $slug = null;

            if (is_string($value) && $value !== '' && str_contains($value, ':')) {
                [$kind, $slug] = explode(':', $value, 2);
            }

            if ($kind === 'locality' && is_string($slug) && $slug !== '') {
                $this->areas[$role] = null;
                $this->locality = $slug;
                $this->memoizedLocationIds = null;
                $this->restartDirectory();

                return;
            }

            if ($kind === 'area' && is_string($slug) && $slug !== '') {
                $this->areas[$role] = $slug;
                // Single-choice control: a subdivision pick always drops the
                // locality, even though addressing keeps them independent.
                $this->locality = null;
                $this->updatedAreas($slug, $role);

                return;
            }

            $this->areas[$role] = null;
            $this->locality = null;
            $this->memoizedLocationIds = null;
            $this->restartDirectory();
        }

        public function clearSearch(): void
        {
            $this->search = null;
            $this->restartDirectory();
        }

        public function toggleFollowedOnly(): void
        {
            $this->followed_only = $this->followed_only === true ? null : true;
            $this->restartDirectory();
        }

        #[On('institution-clear-filters')]
        public function clearFilters(): void
        {
            $this->search = null;
            $this->country = null;
            $this->state = null;
            $this->city = null;
            $this->locality = null;
            $this->areas = [];
            $this->followed_only = null;
            $this->memoizedLocationIds = null;
            $this->restartDirectory();
        }

        /**
         * @return array{country_id: ?string, state_id: ?string, city_id: ?string, locality_id: ?string, area_ids: array<string, ?string>}
         */
        private function locationIds(): array
        {
            if ($this->memoizedLocationIds !== null) {
                return $this->memoizedLocationIds;
            }

            return $this->memoizedLocationIds = $this->locationSlugResolver()->idsForSlugs([
                'country' => $this->country,
                'state' => $this->state,
                'city' => $this->city,
                'locality' => $this->locality,
                'areas' => $this->areas,
            ]);
        }

        private function normalizedSearch(): ?string
        {
            if (! is_string($this->search)) {
                return null;
            }

            $search = trim($this->search);

            return $search === '' ? null : $search;
        }

        /**
         * @return array{path: string, query: array<string, mixed>}
         */
        private function paginationMeta(): array
        {
            return [
                'path' => request()->url(),
                'query' => request()->except('page'),
            ];
        }

        public function toggleFollow(string $institutionId): void
        {
            $user = auth()->user();

            if (! $user instanceof User) {
                $this->redirect(IntendedRedirect::loginUrl(route('institutions.index', absolute: false)), navigate: true);

                return;
            }

            $subject = app(DirectoryFollowSubjectResolver::class)->resolve('institution', $institutionId);

            if (! $subject instanceof \App\Shared\Directory\FollowableSubject) {
                return;
            }

            if (OwnerContext::withOwner(null, fn (): bool => app(SubjectFollows::class)->followStateFor((string) $user->getKey(), EngagementSubjectType::Institution, $subject->id)->isFollowing)) {
                app(SubjectFollowCommands::class)->unfollow($subject->morphType, $subject->id, (string) $user->getKey());
            } else {
                app(SubjectFollowCommands::class)->follow(
                    $subject->morphType,
                    $subject->id,
                    (string) $user->getKey(),
                    ['institution_id' => $subject->id],
                );
            }

            if ($this->followed_only === true) {
                $this->restartDirectory();
            }

            unset($this->institutions, $this->followingCardIds);
        }

        /** @return list<string> */
        private function followedOnlyIds(): array
        {
            $user = auth()->user();

            return $this->followed_only === true && $user instanceof User
                ? OwnerContext::withOwner(null, fn (): array => app(SubjectFollows::class)->followedSubjectIds((string) $user->getKey(), EngagementSubjectType::Institution))
                : [];
        }

        /** @return array<string, bool> */
        #[Computed]
        public function followingCardIds(): array
        {
            $user = auth()->user();

            if (! $user instanceof User) {
                return [];
            }

            $ids = array_values(array_map(static fn ($record): string => (string) $record->getKey(), $this->institutions->items()));
            $states = OwnerContext::withOwner(null, fn (): array => app(SubjectFollows::class)->followStatesFor((string) $user->getKey(), EngagementSubjectType::Institution, $ids));
            $following = [];

            foreach ($states as $id => $state) {
                if ($state->isFollowing) {
                    $following[$id] = true;
                }
            }

            return $following;
        }

        /**
         * Null out slugs that resolve to nothing so the dropdown selections stay
         * consistent with the applied scope. Runs on the
         * initial request only; later updates always carry valid dropdown slugs.
         */
        private function normalizeLocationSlugs(): void
        {
            $this->country = LocationSlugResolver::cleanSlug($this->country);
            $this->state = LocationSlugResolver::cleanSlug($this->state);
            $this->city = LocationSlugResolver::cleanSlug($this->city);
            $this->locality = LocationSlugResolver::cleanSlug($this->locality);
            $this->areas = array_filter(
                array_map(
                    static fn (mixed $value): ?string => LocationSlugResolver::cleanSlug(is_string($value) ? $value : null),
                    $this->areas,
                ),
                static fn (?string $value): bool => $value !== null,
            );

            $ids = $this->locationIds();

            if ($this->country !== null && $ids['country_id'] === null) {
                $this->country = null;
            }

            if ($this->state !== null && $ids['state_id'] === null) {
                $this->state = null;
            }

            if ($this->city !== null && $ids['city_id'] === null) {
                $this->city = null;
            }

            if ($this->locality !== null && $ids['locality_id'] === null) {
                $this->locality = null;
            }

            foreach (array_keys($this->areas) as $role) {
                if (($ids['area_ids'][$role] ?? null) === null) {
                    unset($this->areas[$role]);
                }
            }

            $this->memoizedLocationIds = null;
        }

        private function resetAreaDescendants(string $role): void
        {
            $countryId = $this->locationIds()['country_id'];

            foreach ($this->locationSlugResolver()->areaSuccessorRolesForCountry($countryId, $role) as $successor) {
                unset($this->areas[$successor]);

                if ($successor === 'postal_locality') {
                    $this->locality = null;
                }
            }
        }

        private function locationSlugResolver(): LocationSlugResolver
        {
            return app(LocationSlugResolver::class);
        }

        private function defaultCountrySlug(): ?string
        {
            if ($this->defaultCountrySlugResolved) {
                return $this->resolvedDefaultCountrySlug;
            }

            $this->defaultCountrySlugResolved = true;

            // Shared with the /majlis directory: the edge geo header (Cloudflare
            // CF-IPCountry) is the cheapest GeoIP, no mmdb/api needed when behind CF.
            $countryId = app(VisitorCountryResolving::class)->resolve();

            if ($countryId === null) {
                return $this->resolvedDefaultCountrySlug = null;
            }

            return $this->resolvedDefaultCountrySlug = $this->locationSlugResolver()->countryMaps()['idToSlug'][$countryId] ?? null;
        }
    };
?>

@section('title', __('Direktori Institusi Islam di Malaysia') . ' - ' . config('app.name'))
@section('meta_description', __('Terokai masjid, surau, pusat pengajian, dan institusi penganjur majlis ilmu di seluruh Malaysia. Cari mengikut nama dan lokasi.'))
@section('og_url', route('institutions.index'))
@section('og_image', asset('images/placeholders/institution.png'))
@section('og_image_alt', __('Direktori institusi Islam di Malaysia'))
@section('og_image_width', '1024')
@section('og_image_height', '1024')

@php
    $search = $this->search;
    $countries = $this->countries;
    $states = $this->states;
    $country = $this->country;
    $state = $this->state;
    $stateLabel = $this->stateLabel();
    $city = $this->city;
    $locality = $this->locality;

    $hasLocationDetails = $state !== null || ($country !== null && $states === []);

    if ($hasLocationDetails) {
        $cities = $this->cities;
        $localities = $this->localities;
        $areaFilters = $this->areaFilters;
        $groupedSubdivisionLocality = $this->groupedSubdivisionLocality;
        $subdivisionLabel = $this->subdistrictLabel();
        $localityLabel = $this->localityLabel();
    } else {
        $cities = [];
        $localities = [];
        $areaFilters = [];
        $groupedSubdivisionLocality = null;
        $subdivisionLabel = '';
        $localityLabel = '';
    }

    $submitInstitutionUrl = route('contributions.submit-institution');
@endphp

<div data-art-direction="living-majlis" class="living-majlis-field relative min-h-screen overflow-x-clip text-slate-800">
        <!-- Hero Section -->
        <div class="relative isolate overflow-hidden border-b border-emerald-900/[0.06]">
            <div data-material="hero-field" class="absolute inset-0 overflow-hidden bg-[#f7f3e8]">
                <picture class="absolute inset-0">
                    <source media="(max-width: 639px)" srcset="{{ asset('images/institutions/pusat-ilmu-hero-background-mobile-v1.webp') }}" type="image/webp">
                    <img
                        srcset="{{ asset('images/institutions/pusat-ilmu-hero-background-v1.webp') }}" src="{{ asset('images/institutions/pusat-ilmu-hero-background-v1.png') }}"
                        alt=""
                        aria-hidden="true"
                        class="absolute inset-0 h-full w-full object-cover object-center sm:object-[42%_center] lg:object-center"
                        width="1672"
                        height="941"
                        loading="eager"
                        decoding="async"
                        fetchpriority="high"
                    >
                </picture>
                <div class="absolute inset-0 bg-gradient-to-r from-[#fffdf8]/78 via-[#fffdf8]/24 to-transparent"></div>
                <div
                    class="absolute inset-0 sm:hidden"
                    style="background: linear-gradient(90deg, rgba(255,253,248,.97) 0%, rgba(255,253,248,.92) 50%, rgba(255,253,248,.65) 78%, rgba(255,253,248,.28) 94%, rgba(255,253,248,.12) 100%);"
                ></div>
            </div>

            <div class="relative mx-auto max-w-7xl px-5 pt-48 pb-14 sm:px-6 sm:pt-52 sm:pb-20 lg:px-8 lg:pt-52 lg:pb-16">
                 <h1 class="max-w-2xl font-heading text-4xl font-bold leading-[1.06] tracking-[-0.035em] text-emerald-950 text-balance sm:text-5xl lg:text-6xl">
                    {{ __('Centers of') }} <br class="hidden md:block" />
                    <span class="relative inline-block text-emerald-700">
                        {{ __('Knowledge & Community') }}
                        <svg class="absolute -bottom-2 left-0 h-3.5 w-full text-amber-500/80" viewBox="0 0 320 18" preserveAspectRatio="none" aria-hidden="true">
                            <path d="M4 13C79 5 218 4 316 10" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" />
                        </svg>
                    </span>
                </h1>
                <p class="mt-6 max-w-xl text-base leading-7 text-slate-800 text-balance sm:mt-7 sm:text-lg sm:text-slate-600">
                    {{ __('Connect with the mosques, suraus, and educational centers nurturing our community.') }}
                </p>
                
                 <!-- Search and filter controls -->
                 @island(name: 'institution-directory', always: true)
                 <div class="mt-9 max-w-3xl">
                    <x-ui.search-bar
                        input-id="institution-search"
                        model="search"
                        :value="$search"
                        :placeholder="__('Search institutions...')"
                        :label="__('Search institutions')"
                        :hint="__('Search by institution name or location.')"
                        aria-controls="institution-results"
                        width="max-w-xl"
                        :debounce="500"
                    />
                </div>
                @endisland
            </div>
        </div>

        <div class="relative z-10 mx-auto max-w-7xl px-5 py-5 sm:px-6 sm:py-6 lg:px-8">
            <div data-institution-filters class="mx-auto max-w-5xl text-left">
                        <div class="flex flex-wrap justify-center gap-4 *:w-full md:*:w-[calc(50%_-_0.5rem)] lg:*:w-[calc(20%_-_0.8rem)]">
                        @auth
                        <div class="flex w-full items-center justify-end pt-5 md:!w-auto">
                            <button
                                type="button"
                                wire:click="toggleFollowedOnly"
                                wire:loading.attr="disabled"
                                aria-pressed="{{ $this->followed_only === true ? 'true' : 'false' }}"
                                aria-label="{{ __('Followed institutions only') }}"
                                data-followed-filter
                                class="inline-flex h-11 w-auto items-center justify-center gap-2 rounded-xl border px-3 text-sm font-semibold shadow-sm transition-[border-color,background-color,color,box-shadow] disabled:cursor-wait disabled:opacity-60 {{ $this->followed_only === true ? 'border-emerald-700 bg-emerald-800 text-white' : 'border-slate-300 bg-white text-slate-700 hover:border-emerald-300 hover:text-emerald-800' }}"
                            >
                                <flux:icon.bookmark class="size-4 shrink-0" :variant="$this->followed_only === true ? 'solid' : 'outline'" />
                                {{ __('Followed') }}
                            </button>
                        </div>
                        @endauth

                        <div>
                            <label for="institution-country-filter" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">
                                {{ __('Country') }}
                            </label>
                            <flux:select
                                id="institution-country-filter"
                                wire:model.live="country"
                                size="sm"
                                class="w-full rounded-xl border-slate-300 bg-white text-sm text-slate-800 shadow-sm transition-[border-color,box-shadow,background-color] hover:border-emerald-300 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 disabled:cursor-not-allowed disabled:border-slate-200 disabled:bg-slate-100 disabled:text-slate-400"
                            >
                                <flux:select.option value="" :selected="$country === null">{{ __('All countries') }}</flux:select.option>
                                @foreach($countries as $slug => $name)
                                    <flux:select.option value="{{ $slug }}" :selected="(string) $slug === $country">{{ $name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>

                        @if($states !== [])
                        <div>
                            <label for="institution-state-filter" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">
                                {{ $stateLabel }}
                            </label>
                            <flux:select
                                id="institution-state-filter"
                                wire:model.live="state"
                                :disabled="! filled($country)"
                                size="sm"
                                class="w-full rounded-xl border-slate-300 bg-white text-sm text-slate-800 shadow-sm transition-[border-color,box-shadow,background-color] hover:border-emerald-300 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 disabled:cursor-not-allowed disabled:border-slate-200 disabled:bg-slate-100 disabled:text-slate-400"
                            >
                                <flux:select.option value="">{{ __('All :level', ['level' => $stateLabel]) }}</flux:select.option>
                                @foreach($states as $slug => $name)
                                    <flux:select.option value="{{ $slug }}">{{ $name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                        @endif

                        @if($cities !== [])
                        <div>
                            <label for="institution-city-filter" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">
                                {{ __('City') }}
                            </label>
                            <flux:select
                                id="institution-city-filter"
                                wire:model.live="city"
                                :disabled="! filled($state)"
                                size="sm"
                                class="w-full rounded-xl border-slate-300 bg-white text-sm text-slate-800 shadow-sm transition-[border-color,box-shadow,background-color] hover:border-emerald-300 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 disabled:cursor-not-allowed disabled:border-slate-200 disabled:bg-slate-100 disabled:text-slate-400"
                            >
                                <flux:select.option value="">{{ __('All cities') }}</flux:select.option>
                                @foreach($cities as $slug => $name)
                                    <flux:select.option value="{{ $slug }}">{{ $name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                        @endif

                        @foreach($areaFilters as $areaFilterIndex => $areaFilter)
                            @continue($groupedSubdivisionLocality !== null && $areaFilter['role'] === 'administrative_subdivision')
                            @php
                                $areaFilterId = match ($areaFilterIndex) {
                                    0 => 'institution-district-filter',
                                    1 => 'institution-subdistrict-filter',
                                    default => 'institution-area-'.$areaFilter['role'].'-filter',
                                };
                            @endphp
                            <div wire:key="institution-area-filter-{{ $areaFilter['role'] }}">
                                <label for="{{ $areaFilterId }}" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">
                                    {{ $areaFilter['label'] }}
                                </label>
                                <flux:select
                                    id="{{ $areaFilterId }}"
                                    wire:model.live="areas.{{ $areaFilter['role'] }}"
                                    size="sm"
                                    class="w-full rounded-xl border-slate-300 bg-white text-sm text-slate-800 shadow-sm transition-[border-color,box-shadow,background-color] hover:border-emerald-300 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 disabled:cursor-not-allowed disabled:border-slate-200 disabled:bg-slate-100 disabled:text-slate-400"
                                >
                                    <flux:select.option value="">{{ __('All :level', ['level' => $areaFilter['label']]) }}</flux:select.option>
                                    @foreach($areaFilter['options'] as $slug => $name)
                                        <flux:select.option value="{{ $slug }}">{{ $name }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            </div>
                        @endforeach

                        @if($groupedSubdivisionLocality !== null)
                        <div>
                            <label for="institution-subdivision-locality-filter" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">
                                {{ $groupedSubdivisionLocality['label'] }}
                            </label>
                            <flux:select
                                id="institution-subdivision-locality-filter"
                                wire:change="selectGroupedSubdivisionLocality($event.target.value)"
                                size="sm"
                                class="w-full rounded-xl border-slate-300 bg-white text-sm text-slate-800 shadow-sm transition-[border-color,box-shadow,background-color] hover:border-emerald-300 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 disabled:cursor-not-allowed disabled:border-slate-200 disabled:bg-slate-100 disabled:text-slate-400"
                            >
                                <flux:select.option value="" :selected="$groupedSubdivisionLocality['value'] === null">{{ __('All :level', ['level' => $groupedSubdivisionLocality['label']]) }}</flux:select.option>
                                <flux:select.group :label="$subdivisionLabel">
                                    @foreach($groupedSubdivisionLocality['subdivisions'] as $slug => $name)
                                        <flux:select.option value="area:{{ $slug }}" :selected="$groupedSubdivisionLocality['value'] === 'area:'.$slug">{{ $name }}</flux:select.option>
                                    @endforeach
                                </flux:select.group>
                                <flux:select.group :label="$localityLabel">
                                    @foreach($groupedSubdivisionLocality['localities'] as $slug => $name)
                                        <flux:select.option value="locality:{{ $slug }}" :selected="$groupedSubdivisionLocality['value'] === 'locality:'.$slug">{{ $name }}</flux:select.option>
                                    @endforeach
                                </flux:select.group>
                            </flux:select>
                        </div>
                        @elseif($localities !== [])
                        <div>
                            <label for="institution-locality-filter" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">
                                {{ $localityLabel }}
                            </label>
                            <flux:select
                                id="institution-locality-filter"
                                wire:model.live="locality"
                                :disabled="! filled($state)"
                                size="sm"
                                class="w-full rounded-xl border-slate-300 bg-white text-sm text-slate-800 shadow-sm transition-[border-color,box-shadow,background-color] hover:border-emerald-300 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 disabled:cursor-not-allowed disabled:border-slate-200 disabled:bg-slate-100 disabled:text-slate-400"
                            >
                                <flux:select.option value="">{{ __('All :level', ['level' => $localityLabel]) }}</flux:select.option>
                                @foreach($localities as $slug => $name)
                                    <flux:select.option value="{{ $slug }}">{{ $name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                        @endif
                        </div>

            </div>
        </div>

	        <div class="mx-auto max-w-7xl px-5 pt-10 pb-16 sm:px-6 lg:px-8 lg:pt-12 lg:pb-20">
            @island(name: 'institution-directory', always: true)
                @include('components.pages.institutions.partials.results')
            @endisland


                    <section class="mt-16 sm:mt-20">
                        <div data-material="opaque-cta" class="living-majlis-cta relative overflow-hidden rounded-[1.5rem] border border-emerald-800/15 px-6 py-10 text-white sm:px-8 md:px-10 md:py-11">
                            <div class="absolute inset-0 opacity-[0.08]" style="background-image: radial-gradient(circle at 1.5px 1.5px, rgba(255,255,255,.70) 1px, transparent 0); background-size: 22px 22px;"></div>
                            <div class="absolute -bottom-16 -left-16 h-48 w-48 rounded-full bg-emerald-700/[0.15] blur-3xl"></div>

                            <div class="relative flex flex-col gap-8 lg:flex-row lg:items-center lg:justify-between">
                                <div class="flex flex-col gap-5 sm:flex-row sm:items-center sm:gap-6">
                                    <span class="relative mx-auto grid h-20 w-20 shrink-0 place-items-center rounded-[1.35rem] bg-emerald-800/35 text-[#f5d98f] shadow-[0_18px_34px_-22px_rgba(0,0,0,0.9)] sm:mx-0">
                                        <span class="pointer-events-none absolute inset-3 rounded-full bg-gold-300/10 blur-xl"></span>
                                        <svg class="relative h-14 w-14 drop-shadow-[0_6px_8px_rgba(0,0,0,0.18)]" viewBox="0 0 64 64" fill="none" aria-hidden="true">
                                            <defs>
                                                <linearGradient id="institution-gold" x1="13" y1="10" x2="51" y2="55" gradientUnits="userSpaceOnUse">
                                                    <stop stop-color="#FFF0B1" />
                                                    <stop offset="1" stop-color="#E8BA55" />
                                                </linearGradient>
                                            </defs>
                                            <path d="M11 51h42M16 51V31h32v20M22 51V37h20v14" stroke="url(#institution-gold)" stroke-linecap="round" stroke-linejoin="round" stroke-width="3" />
                                            <path d="M18 31c2.6-7.4 7.5-11.1 14-11.1S43.4 23.6 46 31" fill="url(#institution-gold)" />
                                            <path d="M12 31V20h5v11m30 0V20h5v11M14.5 20h0M49.5 20h0M32 19V9" stroke="url(#institution-gold)" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" />
                                            <path d="M29 51V39h6v12" stroke="#063b27" stroke-linejoin="round" stroke-width="2" />
                                            <path d="M32 6v3m-2-1.5h4" stroke="#FFF0B1" stroke-linecap="round" stroke-width="2" />
                                        </svg>
                                    </span>

                                    <div class="max-w-2xl">
                                        <p class="text-[11px] font-black uppercase tracking-[0.22em] text-gold-300">
                                            {{ __('Community Contribution') }}
                                        </p>
                                        <h2 class="mt-2 max-w-xl font-heading text-2xl font-bold leading-snug tracking-tight text-balance sm:text-3xl">
                                            {{ __('Kenal institusi yang belum tersenarai?') }}
                                        </h2>
                                        <p class="mt-3 max-w-2xl text-sm leading-6 text-emerald-100/75 sm:text-base">
                                            {{ __('Bantu kami menambah masjid, surau, madrasah, dan pusat ilmu yang patut ditemui ramai.') }}
                                        </p>
                                    </div>
                                </div>

                                <a
                                    href="{{ $submitInstitutionUrl }}"
                                    wire:navigate
                                    class="living-majlis-cta-button group inline-flex min-h-14 w-full items-center justify-between gap-5 rounded-[1.25rem] px-5 py-3.5 text-left text-[#063b27] focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-gold-400/40 sm:w-auto sm:min-w-[18rem]"
                                >
                                    <span class="relative z-10 text-sm font-bold sm:text-base">{{ __('Cadangkan institusi') }}</span>
                                    <svg class="relative z-10 h-5 w-5 shrink-0" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M4.167 10h11.666m0 0-4.166-4.167M15.833 10l-4.166 4.167" />
                                    </svg>
                                </a>
                            </div>
                        </div>
                    </section>
	                </div>
		        </div>
		    </div>
