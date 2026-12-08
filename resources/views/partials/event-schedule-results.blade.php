@php
        $events = $this->scheduleItems;
        $search = $this->search;
        $savedEventIds = $this->savedEventIds;
        $goingEventIds = $this->goingEventIds;
        $savedOnly = $this->saved_only === true;
        $goingOnly = $this->going_only === true;
        $eventLoadingTarget = 'filterData,setLocation,clearLocation,clearAllFilters,toggleSavedOnly,toggleGoingOnly,setSort,gotoPage,setPage';
    @endphp

<div id="event-results" class="mt-5 min-h-[42rem]" data-search-query="{{ is_string($search) ? trim($search) : '' }}">
    <div wire:loading.delay.short wire:target="{{ $eventLoadingTarget }}" data-testid="events-loading-skeleton" class="w-full" role="status" aria-live="polite">
        <div class="mb-4 flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm font-semibold text-emerald-800">
            <svg class="size-4 animate-spin motion-reduce:animate-none" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
            </svg>
            <span>{{ __('Searching…') }}</span>
        </div>
    </div>

    <div
        class="transition-opacity"
        wire:loading.class="opacity-60"
        wire:loading.attr="aria-busy"
        wire:target="{{ $eventLoadingTarget }}"
    >
        @if($events->isEmpty())
            <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-6 py-16 text-center">
                <div class="mx-auto flex size-20 items-center justify-center rounded-full bg-slate-50">
                    <svg class="size-9 text-slate-300" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3.75 8.25h16.5M5.25 5.25h13.5A1.5 1.5 0 0 1 20.25 6.75v12A1.5 1.5 0 0 1 18.75 20.25H5.25A1.5 1.5 0 0 1 3.75 18.75v-12A1.5 1.5 0 0 1 5.25 5.25Z" />
                    </svg>
                </div>
                <h3 class="mt-5 font-heading text-2xl font-bold text-slate-900">{{ $goingOnly ? __('No attending majlis found') : ($savedOnly ? __('No saved majlis found') : __('No events found')) }}</h3>
                <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-slate-600">{{ $goingOnly ? __('Mark a majlis as Hadir to see it here.') : ($savedOnly ? __('Save a majlis to see it here.') : __('Try adjusting your search terms or filters to find what you\'re looking for.')) }}</p>
                <button type="button" x-on:click="$dispatch('events-clear-all-filters')"
                    data-signal-event="filter.cleared"
                    data-signal-category="filter"
                    data-signal-component="events_index_empty_state"
                    data-signal-control="view_all_events"
                    class="mt-6 rounded-xl bg-emerald-800 px-5 py-3 text-sm font-bold text-white transition hover:bg-emerald-900">
                    {{ __('View all events') }}
                </button>
            </div>
        @else
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                @foreach($events as $scheduleLeaf)
                    @php
                        $event = $scheduleLeaf->event;
                        $primaryOccurrence = $scheduleLeaf->occurrence;
                        $scheduleTitle = $scheduleLeaf->title();
                        $eventChangeBadgeLabel = $event->public_change_badge_label;
                        $eventFormat = $event->delivery_mode instanceof \AIArmada\Events\Data\EventFormat
                            ? $event->delivery_mode
                            : \AIArmada\Events\Data\EventFormat::tryFrom((string) $event->delivery_mode);
                        $formatValue = $eventFormat?->value ?? \AIArmada\Events\Data\EventFormat::InPerson->value;
                        $formatLabel = \App\Features\Events\Api\EventFormatPresenter::label($eventFormat) ?? __('Physical');
                        $scheduleLocation = $primaryOccurrence->locations->first()
                            ?? $scheduleLeaf->sessions->first()?->locations->first()
                            ?? $event->primaryLocation;
                        $primaryLocationName = app(\App\Features\Events\Support\VenueAddressResolver::class)->nameForVenueId($scheduleLocation?->venue_id)
                            ?? $scheduleLocation?->venue?->name
                            ?? $scheduleLocation?->label
                            ?? $event->resolvedLocationName();
                        $locationSpaceName = app(\App\Features\Places\Api\SpaceLocation::class)->name(
                            (string) ($scheduleLocation?->space_name_snapshot ?? ''),
                            $scheduleLocation?->venueSpace?->name,
                        );
                        $addressModel = app(\App\Features\Events\Support\VenueAddressResolver::class)->forVenueId($scheduleLocation?->venue_id);
                        $addressModel ??= $event->resolvedLocationAddress();
                        if (is_string($locationSpaceName) && trim($locationSpaceName) !== '') {
                            $primaryLocationName = collect([$primaryLocationName, $locationSpaceName])
                                ->filter(fn (mixed $value): bool => is_string($value) && trim($value) !== '')
                                ->implode(' · ');
                        }
                        $locationPrimaryText = is_string($primaryLocationName) && $primaryLocationName !== '' ? $primaryLocationName : null;
                        $locationSecondaryText = \AIArmada\Addressing\Features\AddressLifecycle\Support\AddressHierarchyFormatter::formatShort($addressModel) ?: null;

                        if ($locationPrimaryText === null && $locationSecondaryText === null) {
                            $locationPrimaryText = $formatValue === \AIArmada\Events\Data\EventFormat::Online->value ? __('Online') : __('Location pending');
                        }

                        $cardStart = $scheduleLeaf->startsAt();
                        $cardTimingText = $scheduleLeaf->timingText();
                        $scheduleStatus = $primaryOccurrence->status;
                        $statusBadgeLabel = $eventChangeBadgeLabel;
                        $statusBadgeClass = $event->status instanceof \App\Features\Events\States\EventStatus\Pending
                            ? 'border-amber-100 bg-amber-50 text-amber-700'
                            : (in_array((string) $scheduleStatus, ['postponed', 'rescheduled'], true) || $event->status instanceof \App\Features\Events\States\EventStatus\Cancelled
                                ? 'border-rose-100 bg-rose-50 text-rose-700'
                                : ($eventChangeBadgeLabel ? 'border-sky-100 bg-sky-50 text-sky-700' : 'border-emerald-100 bg-emerald-50 text-emerald-700'));
                        $eventUrl = $scheduleLeaf->url();
                        $signalEntityType = $scheduleLeaf->entityType();
                        $signalEntityId = $scheduleLeaf->id();
                        $isSaved = in_array((string) $event->getKey(), $savedEventIds, true);
                        $isGoing = in_array((string) $event->getKey(), $goingEventIds, true);
                    @endphp

                    <x-events.card
                        :event="$event"
                        :url="$eventUrl"
                        :title="$scheduleTitle"
                        :starts-at="$cardStart"
                        :timing-text="$cardTimingText"
                        :is-saved="$isSaved"
                        :is-going="$isGoing"
                        :status-label="$statusBadgeLabel"
                        :status-class="$statusBadgeClass"
                        :format-label="$formatLabel"
                        :location-primary="$locationPrimaryText"
                        :location-secondary="$locationSecondaryText"
                        :occurrence="$primaryOccurrence"
                        :sessions="$scheduleLeaf->sessions"
                        :distance-km="isset($event->distance_km) ? $event->distance_km : null"
                        signal-component="events_index_results"
                        :signal-entity-type="$signalEntityType"
                        :signal-entity-id="$signalEntityId"
                        testid-prefix="events-index-card"
                        :wire-key="'schedule-'.$signalEntityType.'-'.$signalEntityId"
                    />
                @endforeach
            </div>

            <div class="mt-6">
                {{ $events->withQueryString()->links('vendor.livewire.directory-pagination', data: ['scrollTo' => '#event-results']) }}
            </div>
        @endif
    </div>
</div>

