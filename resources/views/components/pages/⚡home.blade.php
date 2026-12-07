<?php

use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Prayer\Api\EventPrayerTime;

use App\Features\Engagement\Api\EventEngagement;
use App\Features\Engagement\Api\EventEngagementToggles;
use App\Features\Events\Support\PublicScheduleLeaf;
use App\Features\Events\Models\Event;
use App\Features\Persons\Models\Person;
use App\Models\User;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Events\Services\EventDetailPresenter;
use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressHierarchyFormatter;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new
    #[Title('ilmu360° - Cari Kuliah & Majlis Ilmu di Malaysia')]
    class extends Component
    {
        /** @return \Illuminate\Support\Collection<int, PublicScheduleLeaf> */
        #[Computed]
        public function featuredEvents(): \Illuminate\Support\Collection
        {
            return app(PublicScheduleDiscoveryService::class)->homepageSelection(auth()->id() !== null ? (string) auth()->id() : null);
        }

        public function toggleSave(string $eventId): void
        {
            $loginUrl = app(EventEngagementToggles::class)->toggleSave($eventId, route('home'));

            if ($loginUrl !== null) {
                $this->redirect($loginUrl, navigate: true);
            }
        }

        public function toggleGoing(string $eventId): void
        {
            $loginUrl = app(EventEngagementToggles::class)->toggleGoing($eventId, route('home'));

            if ($loginUrl !== null) {
                $this->redirect($loginUrl, navigate: true);
            }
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

            $eventIds = $this->featuredEvents
                ->map(fn (PublicScheduleLeaf $leaf): string => (string) $leaf->event->getKey())
                ->values()
                ->all();

            if ($eventIds === []) {
                return [];
            }

            return app(EventEngagement::class)
                ->savedEventIdsFor((string) $user->getKey(), array_values($eventIds));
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

            $eventIds = $this->featuredEvents
                ->map(fn (PublicScheduleLeaf $leaf): string => (string) $leaf->event->getKey())
                ->values()
                ->all();

            if ($eventIds === []) {
                return [];
            }

            return app(EventEngagement::class)
                ->goingEventIdsFor((string) $user->getKey(), array_values($eventIds));
        }

        /**
         * @return array{event: Event, location: string, address: string, embed_url: string, directions_url: string}|null
         */
        #[Computed]
        public function featuredMapLocation(): ?array
        {
            foreach ($this->featuredEvents as $leaf) {
                $event = $leaf->event;

                if ((string) $event->delivery_mode === \App\Features\Events\Api\Enums\EventFormat::Online->value) {
                    continue;
                }

                $presenter = new EventDetailPresenter($event);
                $location = $presenter->primaryLocationFor($event);
                $address = $location?->primaryAddress()
                    ?? $event->resolvedLocationAddress();
                $latitude = $location?->latitude ?? $address?->latitude;
                $longitude = $location?->longitude ?? $address?->longitude;
                $coordinates = filled($latitude) && filled($longitude)
                    ? (string) $latitude . ',' . (string) $longitude
                    : null;
                $googleMapsUrl = $location?->google_maps_url ?? $address?->google_maps_url;
                $addressDisplayLines = AddressHierarchyFormatter::displayLines($address);
                $mapQuery = implode(', ', array_filter([
                    $event->venue?->name ?? $event->institution?->name,
                    $presenter->locationLabel($location),
                    $address?->line1,
                    $address?->line2,
                    $addressDisplayLines['locality'] ?? null,
                    $addressDisplayLines['regional'] ?? null,
                    $address?->city,
                    $address?->state,
                ]));
                $normalizedMapQuery = null;

                if (filled($googleMapsUrl)) {
                    $queryString = parse_url((string) $googleMapsUrl, PHP_URL_QUERY);

                    if (is_string($queryString) && $queryString !== '') {
                        parse_str($queryString, $queryParameters);
                        $normalizedMapQuery = $queryParameters['query'] ?? $queryParameters['q'] ?? null;
                    }
                }

                if (! filled($normalizedMapQuery) && $coordinates !== null) {
                    $normalizedMapQuery = $coordinates;
                }

                if (! filled($normalizedMapQuery)) {
                    $normalizedMapQuery = $mapQuery;
                }

                if (! filled($normalizedMapQuery)) {
                    continue;
                }

                $addressLabel = AddressHierarchyFormatter::formatBlock($address);
                $directionsUrl = filled($googleMapsUrl)
                    ? (string) $googleMapsUrl
                    : ($coordinates !== null
                        ? 'https://www.google.com/maps/dir/?api=1&destination=' . urlencode($coordinates)
                        : 'https://www.google.com/maps/search/?api=1&query=' . urlencode($mapQuery));

                return [
                    'event' => $event,
                    'location' => $event->venue?->name
                        ?? $event->institution?->name
                        ?? $presenter->locationLabel($location)
                        ?? __('Lokasi majlis'),
                    'address' => $addressLabel !== '' ? $addressLabel : ($coordinates ?? __('Lokasi pada peta')),
                    'embed_url' => 'https://www.google.com/maps?q=' . urlencode((string) $normalizedMapQuery) . '&output=embed',
                    'directions_url' => $directionsUrl,
                ];
            }

            return null;
        }

        #[Computed]
        public function featuredPersons(): Collection
        {
            $versionKey = config('discovery.cache.versions.persons_featured', 'discovery:v:persons:featured');

            /** @var list<string> $ids */
            $ids = app(\App\Shared\Cache\DiscoveryCache::class)->remember(
                is_string($versionKey) && $versionKey !== '' ? $versionKey : 'discovery:v:persons:featured',
                'home:featured_person_ids',
                (int) config('discovery.cache.ttls.homepage_featured', 120),
                static fn (): array => Person::query()
                    ->active()
                    ->speakers()
                    ->featured()
                    ->ordered()
                    ->orderBy('persons.id')
                    ->take(5)
                    ->pluck('persons.id')
                    ->map(static fn (mixed $id): string => (string) $id)
                    ->values()
                    ->all(),
            );

            if ($ids === []) {
                return new Collection;
            }

            $positions = array_flip($ids);

            return new Collection(
                Person::query()
                    ->whereIn('persons.id', $ids)
                    ->with([
                        'media' => static fn ($query) => $query->where('collection_name', 'profile'),
                        'titleAssignments' => static fn ($query) => $query
                            ->where('status', \AIArmada\Persons\Enums\AssignmentStatus::Active)
                            ->with('title.category'),
                    ])
                    ->get()
                    ->sortBy(static fn (Person $person): int => $positions[(string) $person->getKey()] ?? PHP_INT_MAX)
                    ->values()
                    ->all(),
            );
        }

        #[Computed]
        public function eventDateLinks(): array
        {
            $today = UserDateTimeFormatter::userNow()->startOfDay();
            $nextWeekStart = $today->copy()->startOfWeek()->addWeek();
            $thisMonthStart = $today->copy()->startOfMonth();
            $nextMonthStart = $thisMonthStart->copy()->addMonth();

            if ($today->isSaturday()) {
                $weekendStart = $today;
                $weekendEnd = $today->copy()->next(Carbon::SUNDAY);
            } elseif ($today->isSunday()) {
                $weekendStart = $today;
                $weekendEnd = $today;
            } else {
                $weekendStart = $today->copy()->next(Carbon::SATURDAY);
                $weekendEnd = $weekendStart->copy()->next(Carbon::SUNDAY);
            }

            return [
                'today' => $this->dateRangeEventIndexQuery($today, $today),
                'malam_ini' => [
                    ...$this->dateRangeEventIndexQuery($today, $today),
                    'timing_mode' => TimingMode::PrayerRelative->value,
                    'prayer_time' => [EventPrayerTime::SelepasMaghrib->value, EventPrayerTime::SelepasIsyak->value],
                ],
                'tomorrow' => $this->dateRangeEventIndexQuery($today->copy()->addDay(), $today->copy()->addDay()),
                'this_week' => $this->dateRangeEventIndexQuery($today->copy()->startOfWeek(), $today->copy()->endOfWeek()),
                'weekend' => $this->dateRangeEventIndexQuery($weekendStart, $weekendEnd),
                'this_month' => $this->dateRangeEventIndexQuery($thisMonthStart, $today->copy()->endOfMonth()),
                'next_week' => $this->dateRangeEventIndexQuery($nextWeekStart, $nextWeekStart->copy()->endOfWeek()),
                'next_month' => $this->dateRangeEventIndexQuery($nextMonthStart, $nextMonthStart->copy()->endOfMonth()),
            ];
        }

        /**
         * @return array{starts_after: string, starts_before: string, time_scope: string}
         */
        private function dateRangeEventIndexQuery(CarbonInterface $startDate, CarbonInterface $endDate): array
        {
            return [
                'starts_after' => $startDate->toDateString(),
                'starts_before' => $endDate->toDateString(),
                'time_scope' => 'all',
            ];
        }
    };
?>

@section('title', __('ilmu360° - Cari Kuliah & Majlis Ilmu di Malaysia'))
@section('meta_description', __('Platform terbesar untuk mencari kuliah, ceramah, tazkirah, dan majlis ilmu di seluruh Malaysia. Cari yang berdekatan dengan anda.'))
@section('og_url', route('home'))
@section('og_image', asset('images/home/hero-mosque-v4.png'))
@section('og_image_alt', __('ilmu360°'))
@section('og_image_width', '1891')
@section('og_image_height', '831')

@php
    $eventDateLinks = $this->eventDateLinks();
    $quickFilters = [
        ['key' => 'today', 'label' => __('Hari ini')],
        ['key' => 'tomorrow', 'label' => __('Esok')],
        ['key' => 'this_week', 'label' => __('Minggu ini')],
        ['key' => 'weekend', 'label' => __('Hujung minggu')],
        ['key' => 'next_week', 'label' => __('Minggu depan')],
        ['key' => 'this_month', 'label' => __('Bulan ini')],
        ['key' => 'next_month', 'label' => __('Bulan depan')],
        ['key' => 'malam_ini', 'label' => __('Malam Ini')],
    ];
@endphp

<div
    class="bg-[#f8f7f1] text-[#102c25]"
    x-data="{
        searchType: 'majlis',
        searchTargets: {
            majlis: @js(route('events.index')),
            institusi: @js(route('institutions.index')),
            penceramah: @js(route('persons.index')),
        },
        searchPlaceholders: {
            majlis: @js(__('Cari majlis...')),
            institusi: @js(__('Cari institusi...')),
            penceramah: @js(__('Cari penceramah...')),
        },
        locating: false,
        locationNotice: '',
        locate() {
            if (this.locating) return;
            if (!navigator.geolocation) {
                this.locationNotice = @js(__('Geolocation is not supported by your browser.'));
                return;
            }
            this.locating = true;
            this.locationNotice = '';
            navigator.geolocation.getCurrentPosition(position => {
                const target = new URL(this.searchTargets.majlis);
                target.searchParams.set('lat', String(position.coords.latitude));
                target.searchParams.set('lng', String(position.coords.longitude));
                target.searchParams.set('radius_km', '15');
                target.searchParams.set('sort', 'distance');
                target.searchParams.set('filters_panel', 'closed');
                document.cookie = @js(\App\Platform\Location\PublicGeolocationPermission::COOKIE_NAME) + '=1; path=/; max-age=31536000; SameSite=Lax';
                window.location.assign(target.href);
            }, () => {
                this.locating = false;
                this.locationNotice = @js(__('Unable to get your location. Please enable location services.'));
            }, {timeout: 10000});
        },
    }"
>
    {{-- Hero --}}
    <section class="relative isolate min-h-[43rem] overflow-hidden bg-[#09251c] sm:min-h-[48rem] lg:min-h-[43rem]">
        <picture class="absolute inset-0">
            <source media="(max-width: 639px)" srcset="{{ asset('images/home/hero-mosque-mobile-v1.webp') }}" type="image/webp">
            <img srcset="{{ asset('images/home/hero-mosque-v4.webp') }}" src="{{ asset('images/home/hero-mosque-v4.png') }}" alt="" class="absolute inset-0 h-full w-full object-cover object-center sm:object-[74%_center]" fetchpriority="high">
        </picture>
        <div class="absolute inset-0 bg-[linear-gradient(90deg,rgba(4,20,15,0.96)_0%,rgba(4,20,15,0.86)_26%,rgba(4,20,15,0.62)_44%,rgba(4,20,15,0.3)_58%,rgba(4,20,15,0.06)_74%,rgba(4,20,15,0.18)_100%)]"></div>
        <div class="absolute inset-0 bg-[linear-gradient(0deg,rgba(3,24,17,0.45),transparent_45%,rgba(3,24,17,0.08))]"></div>
        <div class="absolute inset-0 bg-[linear-gradient(180deg,rgba(3,24,17,0.55)_0%,rgba(3,24,17,0.22)_16%,transparent_32%)]"></div>

        <div class="relative z-10 mx-auto flex min-h-[43rem] max-w-[120rem] items-end px-5 pb-12 pt-28 sm:min-h-[48rem] sm:px-8 sm:pb-16 lg:min-h-[43rem] lg:px-14 lg:pb-14 xl:px-16">
            <div class="w-full max-w-[48rem]">
                <h1 class="max-w-[48rem] font-serif text-[clamp(1.5rem,7vw,4rem)] font-semibold leading-[0.96] tracking-[-0.055em] text-white">
                    {{ __('Dekat dengan') }} <span class="text-[#e7bb57]">{{ __('Ilmu,') }}</span><br>
                    {{ __('Hidup Lebih Bermakna.') }}
                </h1>
                <p class="mt-5 max-w-xl text-sm leading-6 text-white/85 sm:text-base sm:leading-7">{{ __('Cari kuliah, tazkirah, kelas, dan majlis ilmu di seluruh Malaysia. Temui tempat, topik dan penceramah yang memberi makna.') }}</p>

                <fieldset class="mt-7 max-w-3xl">
                    <legend class="mb-2 text-[0.65rem] font-bold uppercase tracking-[0.18em] text-white/75">{{ __('Cari dalam') }}</legend>
                    <div class="flex flex-wrap gap-2">
                        @foreach([
                            'majlis' => __('Majlis'),
                            'institusi' => __('Institusi'),
                            'penceramah' => __('Penceramah'),
                        ] as $value => $label)
                            <label class="cursor-pointer">
                                <input
                                    type="radio"
                                    name="search_category"
                                    value="{{ $value }}"
                                    x-model="searchType"
                                    @checked($value === 'majlis')
                                    data-signal-change-event="search.category_selected"
                                    data-signal-category="search"
                                    data-signal-component="home_hero"
                                    data-signal-control="search_category"
                                    class="peer sr-only"
                                >
                                <span
                                    :class="searchType === @js($value) ? 'border-[#f5d98a] bg-[#f5d98a] text-[#17342a] shadow-lg shadow-black/15' : 'border-white/30 bg-black/20 text-white/90 hover:border-white/60 hover:bg-black/35'"
                                    class="inline-flex min-h-10 items-center rounded-full border px-4 text-xs font-bold backdrop-blur-sm transition sm:text-sm"
                                >{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <form action="{{ route('events.index') }}" x-bind:action="searchTargets[searchType]" method="GET" class="mt-4 max-w-3xl rounded-2xl border border-white/40 bg-white p-1.5 shadow-2xl shadow-black/30 sm:flex sm:items-center" data-signal-submit-event="search.submitted" data-signal-category="search" data-signal-component="home_hero" data-signal-control="hero_search">
                    <label class="flex min-h-12 flex-1 items-center gap-3 rounded-xl px-3 text-sm text-[#667b7a] sm:px-4">
                        <svg class="h-5 w-5 shrink-0 text-[#174f46]" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><circle cx="11" cy="11" r="6.75" stroke-width="1.8"/><path stroke-linecap="round" stroke-width="1.8" d="m16 16 4.5 4.5"/></svg>
                        <input type="search" name="search" maxlength="255" placeholder="{{ __('Cari majlis...') }}" x-bind:placeholder="searchPlaceholders[searchType]" aria-label="{{ __('Carian') }}" class="min-w-0 flex-1 border-0 bg-transparent text-sm text-[#153c35] outline-none placeholder:text-[#8c9a97] focus:ring-0">
                    </label>
                    <button type="submit" class="mt-1 inline-flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#087f59] px-7 text-sm font-bold text-white transition hover:bg-[#056747] sm:mt-0 sm:w-auto">{{ __('Cari') }}<span aria-hidden="true">→</span></button>
                </form>

                <div
                    class="mt-5 flex max-w-4xl flex-wrap gap-2 transition duration-200 ease-out motion-reduce:transition-none"
                    :class="searchType === 'majlis' ? 'translate-y-0 opacity-100' : 'pointer-events-none -translate-y-2 opacity-0'"
                    :aria-hidden="searchType === 'majlis' ? null : 'true'"
                >
                    @foreach($quickFilters as $filter)
                        <a
                            href="{{ route('events.index', [...$eventDateLinks[$filter['key']], 'filters_panel' => 'closed']) }}"
                            wire:navigate
                            :tabindex="searchType === 'majlis' ? 0 : -1"
                            data-signal-event="filter.quick_selected"
                            data-signal-category="filter"
                            data-signal-component="home_hero"
                            data-signal-control="{{ $filter['key'] }}"
                            class="inline-flex items-center rounded-full border border-white/25 bg-black/20 px-3.5 py-2 text-xs font-semibold text-white/90 backdrop-blur-sm transition hover:border-[#e7bb57] hover:bg-[#e7bb57] hover:text-[#183128] focus-visible:ring-2 focus-visible:ring-[#e7bb57]"
                        >
                            {{ $filter['label'] }}
                        </a>
                    @endforeach
                </div>
            </div>
        </div>
    </section>

    {{-- Geography filter --}}
    <div
        class="grid bg-[#f8f7f1] transition-[grid-template-rows,opacity,visibility] duration-300 ease-out motion-reduce:transition-none"
        :class="searchType === 'majlis' ? 'visible grid-rows-[1fr] opacity-100' : 'invisible grid-rows-[0fr] opacity-0'"
        :aria-hidden="searchType === 'majlis' ? null : 'true'"
    >
        <div class="overflow-hidden">
            <section class="relative z-20 mx-auto max-w-[120rem] px-5 pt-8 sm:px-8 sm:pt-10 lg:px-14 xl:px-16">
                <div class="flex flex-wrap items-center justify-end gap-3">
                    <button type="button" x-on:click="locate()" x-bind:disabled="locating"
                        data-testid="near-me-button" data-signal-event="search.nearby_requested"
                        data-signal-category="search" data-signal-component="home_filters" data-signal-control="near_me"
                        class="inline-flex min-h-11 items-center gap-2 rounded-xl border border-emerald-200 bg-white px-4 text-sm font-bold text-emerald-800 focus-visible:ring-2 focus-visible:ring-emerald-700 disabled:opacity-60">
                        <flux:icon.map-pin class="size-4" />
                        <span x-text="locating ? @js(__('Locating...')) : @js(__('Dekat saya'))">{{ __('Dekat saya') }}</span>
                    </button>
                    @auth
                        <a href="{{ route('events.index', ['going_only' => 1, 'filters_panel' => 'closed']) }}" wire:navigate data-going-filter
                            class="inline-flex min-h-11 items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 text-sm font-bold text-slate-700 focus-visible:ring-2 focus-visible:ring-emerald-700">
                            <flux:icon.calendar-days class="size-4" /> {{ __('Akan Hadir') }}
                        </a>
                        <a href="{{ route('events.index', ['saved_only' => 1, 'filters_panel' => 'closed']) }}" wire:navigate data-saved-filter
                            class="inline-flex min-h-11 items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 text-sm font-bold text-slate-700 focus-visible:ring-2 focus-visible:ring-amber-700">
                            <flux:icon.bookmark class="size-4" /> {{ __('Saved') }}
                        </a>
                    @endauth
                    <a href="{{ route('events.index', ['filters_panel' => 'open']) }}" wire:navigate
                        class="inline-flex min-h-11 items-center gap-2 rounded-xl bg-emerald-800 px-4 text-sm font-bold text-white focus-visible:ring-2 focus-visible:ring-emerald-700">
                        {{ __('Carian Majlis') }}
                    </a>
                </div>
                <p role="status" x-show="locationNotice" x-text="locationNotice" class="mt-3 text-sm text-amber-800"></p>
            </section>
        </div>
    </div>

    {{-- Featured events --}}
    <section class="bg-[#f8f7f1] pt-2 pb-12 sm:pb-16 lg:pb-20">
        <div class="mx-auto grid max-w-[120rem] gap-8 px-5 sm:px-8 lg:grid-cols-1 lg:px-14 xl:px-16">
            <div>
                <div class="flex items-end justify-between gap-4"><div><h2 class="font-heading text-[1.4rem] font-bold tracking-tight text-[#112c26] sm:text-4xl">{{ __('Pilihan Majlis Minggu Ini') }}</h2></div><a href="{{ route('events.index') }}" wire:navigate class="hidden items-center gap-2 text-xs font-bold text-[#087f59] sm:inline-flex">{{ __('Lihat semua majlis') }} <span aria-hidden="true">→</span></a></div>
                @if($this->featuredEvents->isNotEmpty())
                    <div class="mt-7 flex flex-wrap justify-center gap-4 *:w-full sm:*:w-[calc(50%_-_0.5rem)] xl:*:w-[calc(33.333%_-_0.6667rem)]">
                        @foreach($this->featuredEvents as $scheduleLeaf)
                            @php
                                $event = $scheduleLeaf->event;
                                $occurrence = $scheduleLeaf->occurrence;
                                $scheduleLocation = $occurrence->locations->first() ?? $scheduleLeaf->sessions->first()?->locations->first() ?? $event->primaryLocation;
                                $venueAddressResolver = app(\App\Features\Events\Support\VenueAddressResolver::class);
                                $venueId = $scheduleLocation?->venue_id
                                    ?? $event->default_venue_id
                                    ?? $event->primaryLocationVenueId();
                                $locationName = $venueAddressResolver->nameForVenueId($venueId)
                                    ?? $scheduleLocation?->venue?->name
                                    ?? $scheduleLocation?->label
                                    ?? $event->resolvedLocationName();
                                $spaceName = app(\App\Features\Places\Api\SpaceLocation::class)->name(
                                    (string) ($scheduleLocation?->space_name_snapshot ?? ''),
                                    $scheduleLocation?->venueSpace?->name,
                                );
                                if (filled($spaceName)) {
                                    $locationName = collect([$locationName, $spaceName])->filter()->implode(' · ');
                                }
                                $address = $venueAddressResolver->forVenueId($venueId);
                                $address ??= $event->resolvedLocationAddress();
                                $locationSecondary = AddressHierarchyFormatter::formatShort($address) ?: null;
                                $startsAt = $scheduleLeaf->startsAt();
                                $endsAt = $scheduleLeaf->endsAt();
                                $timing = $scheduleLeaf->timingText();
                                if (! $scheduleLeaf->isPrayerRelative() && $startsAt && $endsAt && $endsAt->gt($startsAt)
                                    && $endsAt->copy()->timezone(UserDateTimeFormatter::resolveTimezone())->isSameDay($startsAt->copy()->timezone(UserDateTimeFormatter::resolveTimezone()))) {
                                    $timing .= ' — '.UserDateTimeFormatter::format($endsAt, 'g:i A');
                                }
                                $isSaved = in_array((string) $event->getKey(), $this->savedEventIds, true);
                                $isGoing = in_array((string) $event->getKey(), $this->goingEventIds, true);
                            @endphp
                            <x-events.card
                                :event="$event"
                                :url="$scheduleLeaf->url()"
                                :title="$scheduleLeaf->title()"
                                :starts-at="$startsAt"
                                :timing-text="$timing"
                                :location-primary="$locationName"
                                :location-secondary="$locationSecondary"
                                :occurrence="$occurrence"
                                :sessions="$scheduleLeaf->sessions"
                                :is-saved="$isSaved"
                                :is-going="$isGoing"
                                signal-component="home_featured_events"
                                :signal-entity-type="$scheduleLeaf->entityType()"
                                :signal-entity-id="$scheduleLeaf->id()"
                                testid-prefix="homepage-featured-card"
                                :wire-key="'home-featured-'.$scheduleLeaf->entityType().'-'.$scheduleLeaf->id()"
                            />
                        @endforeach
                    </div>
                @else
                    <div class="mt-7 rounded-2xl border border-dashed border-[#cad9cf] bg-white/70 p-10 text-center text-sm text-[#5b716d]">{{ __('Majlis akan datang akan dipaparkan di sini.') }}</div>
                @endif
            </div>
            {{-- Homepage Google Maps panel temporarily hidden.
            <aside class="relative isolate min-h-[22rem] overflow-hidden rounded-[1.75rem] border border-[#dce8dc] bg-[#deefe3] shadow-[0_20px_45px_-28px_rgba(20,69,52,0.5)]">
                @if($featuredMapLocation)
                    <iframe
                        src="{{ $featuredMapLocation['embed_url'] }}"
                        class="absolute inset-0 h-full w-full border-0"
                        loading="lazy"
                        referrerpolicy="no-referrer-when-downgrade"
                        allowfullscreen
                        title="{{ __('Google Maps location for :event', ['event' => $featuredMapLocation['event']->title]) }}"
                    ></iframe>
                    <div class="pointer-events-none absolute inset-0 bg-gradient-to-t from-[#09251c]/35 via-transparent to-white/10"></div>
                @else
                    <div class="absolute inset-0 bg-[radial-gradient(circle_at_55%_45%,rgba(255,255,255,0.8),transparent_38%)]"></div>
                @endif

                <div class="relative z-10 flex h-full min-h-[22rem] flex-col justify-between p-5 sm:p-6">
                    <div class="w-fit rounded-2xl border border-white/80 bg-white/95 px-4 py-3 shadow-lg shadow-[#759a81]/20 backdrop-blur-sm">
                        <p class="flex items-center gap-2 text-[0.65rem] font-bold uppercase tracking-[0.2em] text-[#087f59]"><span class="h-2 w-2 rounded-full bg-[#087f59]"></span>{{ __('Lokasi Majlis') }}</p>
                        <h2 class="mt-1 font-serif text-2xl font-semibold italic leading-none text-[#12342a]">{{ __('Majlis Berdekatan') }}</h2>
                    </div>

                    @if($featuredMapLocation)
                        <div class="rounded-2xl border border-white/80 bg-white/95 p-3 shadow-lg shadow-[#759a81]/20 backdrop-blur-sm">
                            <div class="flex items-center gap-3">
                                @if($featuredMapLocation['event']->card_image_url)
                                    <img src="{{ $featuredMapLocation['event']->card_image_url }}" alt="" loading="lazy" decoding="async" class="h-14 w-14 shrink-0 rounded-xl object-cover">
                                @endif
                                <div class="min-w-0 flex-1">
                                    <p class="line-clamp-2 text-xs font-bold text-[#19392f]">{{ $featuredMapLocation['event']->title }}</p>
                                    <p class="mt-1 truncate text-[0.68rem] font-semibold text-[#687d76]">{{ $featuredMapLocation['location'] }}</p>
                                    <p class="truncate text-[0.65rem] text-[#687d76]">{{ $featuredMapLocation['address'] }}</p>
                                </div>
                            </div>
                            <a
                                href="{{ $featuredMapLocation['directions_url'] }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                data-signal-event="navigation.external_link_clicked"
                                data-signal-category="navigation"
                                data-signal-component="home_nearby_map"
                                data-signal-control="google_maps"
                                data-signal-entity-type="event"
                                data-signal-entity-id="{{ $featuredMapLocation['event']->id }}"
                                class="mt-3 inline-flex items-center gap-2 text-[0.7rem] font-bold text-[#087f59] hover:text-[#056747]"
                            >{{ __('Buka di Google Maps') }} <span aria-hidden="true">↗</span></a>
                        </div>
                    @else
                        <div class="rounded-2xl border border-white/80 bg-white/95 p-4 shadow-lg shadow-[#759a81]/20 backdrop-blur-sm">
                            <p class="text-sm font-semibold text-[#19392f]">{{ __('Peta akan dipaparkan apabila lokasi fizikal majlis tersedia.') }}</p>
                            <a href="{{ route('events.index') }}" wire:navigate data-signal-event="navigation.internal_link_clicked" data-signal-category="navigation" data-signal-component="home_nearby_map" data-signal-control="browse_events" class="mt-3 inline-flex items-center gap-2 text-[0.7rem] font-bold text-[#087f59] hover:text-[#056747]">{{ __('Lihat semua majlis') }} <span aria-hidden="true">→</span></a>
                        </div>
                    @endif
                </div>
            </aside>
            --}}
        </div>
    </section>

    {{-- Speakers --}}
    <section class="relative isolate overflow-hidden bg-[#0b3027] text-white">
        <picture class="absolute inset-0">
            <source media="(max-width: 639px)" srcset="{{ asset('images/home/speaker-feature-mobile-v1.webp') }}" type="image/webp">
            <source srcset="{{ asset('images/home/speaker-feature-v1.webp') }}" type="image/webp">
            <img src="{{ asset('images/home/speaker-feature-v1.png') }}" alt="" aria-hidden="true" loading="lazy" decoding="async" class="absolute inset-0 h-full w-full object-cover object-[center_58%]">
        </picture>
        <div class="absolute inset-0 bg-[linear-gradient(90deg,rgba(4,24,19,0.28)_0%,rgba(4,24,19,0.12)_30%,transparent_58%,rgba(255,247,228,0.12)_100%)]"></div>
        <div class="absolute inset-0 bg-[linear-gradient(0deg,rgba(4,25,19,0.2),transparent_46%)]"></div>

        <div class="relative mx-auto grid max-w-[120rem] gap-6 px-5 py-8 sm:px-8 sm:py-9 lg:grid-cols-[17rem_minmax(0,1fr)_8rem] lg:items-center lg:gap-4 lg:px-14 lg:py-8 xl:px-16">
            <div>
                <h2 class="max-w-[14rem] font-serif text-[2rem] font-semibold leading-[0.94] tracking-[-0.025em] sm:text-[2.25rem]">
                    {{ __('Tokoh Ilmu,') }}<br>{{ __('Lebih Dekat') }}
                </h2>
                <p class="mt-3 max-w-[15rem] text-xs leading-[1.5] text-white/90">
                    {{ __('Dapatkan notifikasi majlis terbaru daripada penceramah pilihan anda.') }}
                </p>
                <a href="{{ route('persons.index') }}" wire:navigate class="mt-4 inline-flex items-center gap-2 rounded-full bg-[#f1cd72] px-4 py-2.5 text-[0.68rem] font-bold text-[#16372d] shadow-lg shadow-black/20 transition hover:bg-[#ffe19a] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">
                    {{ __('Terokai Penceramah') }} <span aria-hidden="true">→</span>
                </a>
            </div>

            <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-5 sm:gap-3">
                @forelse($this->featuredPersons as $person)
                    @php($personFormattedName = $person->formatted_name)
                    <a href="{{ route('persons.show', $person) }}" wire:navigate wire:key="home-speaker-{{ $person->id }}" class="group relative aspect-[0.82] min-h-[10rem] overflow-hidden rounded-xl border border-white/35 bg-[#153d31]/55 shadow-lg shadow-black/15 sm:aspect-[0.58] sm:min-h-[10rem]">
                        <img src="{{ $person->public_main_url }}" alt="{{ $personFormattedName }}" loading="lazy" decoding="async" class="absolute inset-0 h-full w-full object-cover object-top opacity-95 transition duration-500 group-hover:scale-[1.03]">
                        <div class="absolute inset-0 bg-gradient-to-t from-[#05251d]/95 via-[#05251d]/10 to-transparent"></div>
                        <span class="absolute inset-x-2.5 bottom-2.5 line-clamp-2 text-[0.66rem] font-bold leading-tight text-white sm:text-xs">{{ $personFormattedName }}</span>
                    </a>
                @empty
                    <div class="col-span-full rounded-xl border border-white/25 bg-[#153d31]/60 p-8 text-sm text-white/85">{{ __('Penceramah pilihan akan dipaparkan di sini.') }}</div>
                @endforelse
            </div>

            <p class="hidden max-w-[8rem] font-serif text-base italic leading-[1.2] text-[#4d5d4e] lg:block">“{{ __('Ilmu dikongsi, kebaikan dirasai.') }}”</p>
        </div>

        <div class="relative z-10 mx-auto max-w-[120rem] px-5 pb-6 sm:px-8 lg:px-14 xl:px-16">
            <livewire:home.stats />
        </div>
    </section>

    {{-- Community CTA --}}
    <section class="relative isolate min-h-[40rem] overflow-hidden bg-[#071b27] text-white sm:min-h-[36rem] lg:min-h-[32rem]">
        <picture class="absolute inset-0">
            <source media="(max-width: 639px)" srcset="{{ asset('images/home/community-lake-cta-mobile-v3.webp') }}" type="image/webp">
            <img
                src="{{ asset('images/home/community-lake-cta-v3.webp') }}"
                alt=""
                loading="lazy"
                decoding="async"
                class="absolute inset-0 h-full w-full object-cover object-bottom sm:object-[73%_bottom] md:object-bottom"
            >
        </picture>
        <div class="home-cta-horizontal-shade absolute inset-0"></div>
        <div class="home-cta-footer-fade absolute inset-x-0 bottom-0 h-24 sm:h-28"></div>

        <div class="relative z-10 mx-auto grid min-h-[40rem] max-w-[120rem] gap-12 px-5 pt-12 pb-24 sm:min-h-[36rem] sm:px-8 sm:pt-12 md:grid-cols-[minmax(0,1.15fr)_minmax(19rem,0.85fr)] md:items-stretch lg:min-h-[32rem] lg:px-14 lg:pt-10 lg:pb-32 xl:px-16">
            <div class="flex max-w-2xl flex-col justify-end md:justify-center">
                <h2 class="font-serif text-[clamp(2rem,9.2vw,2.7rem)] font-normal italic leading-[0.98] tracking-[-0.025em] text-[#f4dfa0] sm:text-5xl">
                    {{ __('Ilmu Menghubungkan Kita') }}
                </h2>
                <p class="mt-3 max-w-xl text-sm leading-6 text-white/90 sm:text-base">
                    {{ __('Sertai komuniti ilmu360° dan jangan terlepas majlis ilmu berhampiran anda.') }}
                </p>
                <div class="mt-5 flex flex-wrap gap-3">
                    @guest
                        <a href="{{ route('register') }}" wire:navigate class="inline-flex min-h-11 items-center gap-3 rounded-full bg-[#f1cb64] px-5 py-3 text-xs font-bold text-[#15372d] shadow-lg shadow-black/20 transition hover:bg-[#ffe39b] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#f4dfa0]">
                            {{ __('Daftar Sekarang') }}
                            <span aria-hidden="true">→</span>
                        </a>
                    @endguest
                    <a href="{{ route('about') }}" wire:navigate class="inline-flex min-h-11 items-center gap-3 rounded-full border border-white/80 bg-black/10 px-5 py-3 text-xs font-bold text-white shadow-lg shadow-black/10 backdrop-blur-sm transition hover:bg-white/15 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#f4dfa0]">
                        {{ __('Ketahui Lebih Lanjut') }}
                        <span aria-hidden="true">→</span>
                    </a>
                </div>
            </div>

            <div class="flex flex-col justify-between gap-8 md:pb-1">
                <p class="hidden max-w-[12rem] self-end text-right font-serif text-[1.35rem] font-semibold italic leading-[1.1] text-white drop-shadow-[0_2px_7px_rgba(2,13,24,0.95)] md:block">
                    {{ __('Ilmu diamalkan, ummah diperkasakan.') }}
                </p>

                <div class="grid grid-cols-2 gap-x-3 gap-y-7 text-center sm:grid-cols-4 sm:gap-x-5 lg:gap-x-6">
                    @foreach([
                        ['icon' => 'mosque', 'label' => __('Lebih Dekat dengan Masjid')],
                        ['icon' => 'book', 'label' => __('Lebih Dekat dengan Ulama')],
                        ['icon' => 'community', 'label' => __('Lebih Dekat dengan Komuniti')],
                        ['icon' => 'heart', 'label' => __('Lebih Dekat dengan Allah')],
                    ] as $benefit)
                        <div class="flex min-w-0 flex-col items-center gap-2 text-[0.68rem] leading-4 text-white/90">
                            <span class="flex h-11 w-11 items-center justify-center rounded-full border border-white/25 bg-white/10 text-white shadow-lg shadow-black/15 backdrop-blur-sm">
                                @if($benefit['icon'] === 'mosque')
                                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M3 20.5h18M5.5 20.5v-8.2h13v8.2M7.5 12.3V8.8L12 5.2l4.5 3.6v3.5M10 20.5v-5h4v5M12 5.2V3.4M3 12.3h18" />
                                    </svg>
                                @elseif($benefit['icon'] === 'book')
                                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M12 6.2c-2.1-1.6-5.2-1.9-8-.6v13.2c2.8-1.3 5.9-1 8 .6m0-13.2c2.1-1.6 5.2-1.9 8-.6v13.2c-2.8-1.3-5.9-1-8 .6m0-13.2v13.2" />
                                    </svg>
                                @elseif($benefit['icon'] === 'community')
                                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                        <circle cx="9" cy="8" r="3" stroke-width="1.6" />
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M3.5 20v-1.5a5.5 5.5 0 0 1 11 0V20M16 5.6a3.2 3.2 0 0 1 0 6.2M17.3 15a4.8 4.8 0 0 1 3.2 4.5V20" />
                                    </svg>
                                @else
                                    <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M20.8 8.8c0 5.2-8.8 10.6-8.8 10.6S3.2 14 3.2 8.8A4.5 4.5 0 0 1 12 6.9a4.5 4.5 0 0 1 8.8 1.9Z" />
                                    </svg>
                                @endif
                            </span>
                            <span class="drop-shadow-[0_1px_2px_rgba(2,13,24,0.55)]">{{ $benefit['label'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </section>
</div>
