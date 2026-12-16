@php
    $scope = ['country_id' => $this->country_id, 'state_id' => $this->state_id, 'area_assignments' => $this->area_assignments];
    $countryOptions = $this->countries->mapWithKeys(fn ($country) => [(string) $country->getKey() => (string) $country->name])->all();
    $stateOptions = $this->states->mapWithKeys(fn ($state) => [(string) $state->getKey() => (string) $state->name])->all();
    $institutionLabel = $this->institutionOptionLabel($this->institution_id);
    $draft = $this->batchFilterDraft();
    $draftKey = hash('sha256', json_encode($draft, JSON_THROW_ON_ERROR));
@endphp
<div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3" data-testid="native-event-filters" wire:key="event-filter-draft-{{ $draftKey }}" x-data="{ draft: @js($draft) }">
    @include('partials.event-filter-select', ['field' => 'date_shortcut', 'label' => __('Tarikh'), 'options' => ['all' => __('Semua'), 'today' => __('Hari ini'), 'tomorrow' => __('Esok'), 'this_week' => __('Minggu ini'), 'this_weekend' => __('Hujung minggu'), 'next_week' => __('Minggu depan'), 'this_month' => __('Bulan ini'), 'next_month' => __('Bulan depan'), 'custom' => __('Tentukan tarikh')]])
    <div class="contents" x-show="draft.date_shortcut === 'custom'" x-cloak>
        @foreach(['starts_after' => __('Dari'), 'starts_before' => __('Hingga')] as $field => $label)
            <label class="block text-xs font-bold text-slate-700">{{ $label }}
                <input type="date" id="event-filter-{{ $field }}" name="{{ $field }}" x-model="draft.{{ $field }}"
                    data-signal-change-event="filter.changed"
                    data-signal-category="filter"
                    data-signal-component="events_index_filters"
                    data-signal-control="{{ $field }}"
                    data-signal-props='@json(['surface' => 'events_index'])'
                    class="mt-1 block w-full rounded-xl border border-emerald-200 bg-white px-3 py-2 text-sm">
            </label>
        @endforeach
    </div>
    @include('partials.event-filter-select', ['field' => 'event_format', 'label' => __('Format'), 'options' => \App\Features\Events\Api\EventFormatPresenter::options(), 'multiple' => true])
    @include('partials.event-filter-select', ['field' => 'time_scope', 'label' => __('Time Scope'), 'options' => ['upcoming' => __('Upcoming'), 'past' => __('Past'), 'all' => __('All Time')]])
    @include('partials.event-filter-select', ['field' => 'timing_mode', 'label' => __('Timing Mode'), 'options' => ['absolute' => \App\Features\Events\Api\Enums\TimingMode::Absolute->label(), 'prayer_relative' => \App\Features\Events\Api\Enums\TimingMode::PrayerRelative->label()]])
    <div class="contents" x-show="draft.timing_mode === 'prayer_relative'" x-cloak>
        @include('partials.event-filter-select', ['field' => 'prayer_time', 'label' => __('Prayer Time'), 'options' => collect(\App\Features\Prayer\Api\EventPrayerTime::cases())->mapWithKeys(fn ($item) => [$item->value => $item->getLabel()])->all(), 'multiple' => true])
    </div>
    <div class="contents" x-show="draft.timing_mode === 'absolute'" x-cloak>
        @foreach(['starts_time_from' => __('Masa Dari'), 'starts_time_until' => __('Masa Hingga')] as $field => $label)
            <label class="block text-xs font-bold text-slate-700">{{ $label }}
                <input type="time" id="event-filter-{{ $field }}" name="{{ $field }}" x-model="draft.{{ $field }}"
                    data-signal-change-event="filter.changed"
                    data-signal-category="filter"
                    data-signal-component="events_index_filters"
                    data-signal-control="{{ $field }}"
                    data-signal-props='@json(['surface' => 'events_index'])'
                    class="mt-1 block w-full rounded-xl border border-emerald-200 bg-white px-3 py-2 text-sm">
            </label>
        @endforeach
    </div>
    <h3 class="sm:col-span-2 lg:col-span-3 font-bold text-emerald-950">{{ __('Lokasi majlis') }}</h3>
    @include('partials.event-filter-select', ['field' => 'country_id', 'label' => __('Country'), 'options' => $countryOptions, 'multiple' => false, 'placeholder' => __('Any Country')])
    @if($this->country_id !== null && $stateOptions !== [])
        @include('partials.event-filter-select', ['field' => 'state_id', 'label' => $this->stateLabel(), 'options' => $stateOptions, 'multiple' => false])
    @endif
    @if($this->country_id !== null || $this->state_id !== null)
        @foreach($this->areaControls() as $role => $label)
            @php
                $areaId = $this->area_assignments[$role] ?? null;
                $areaLabel = $this->areaOptionLabel($areaId);
            @endphp
            @include('partials.event-filter-lookup', ['field' => 'area_assignments.'.$role, 'label' => $label, 'placeholder' => __('Search'), 'scope' => $scope, 'selected' => $areaId && $areaLabel ? [$areaId => $areaLabel] : []])
        @endforeach
    @endif
    @include('partials.event-filter-lookup', ['field' => 'institution_id', 'label' => __('Institution'), 'placeholder' => __('Any Institution'), 'scope' => $scope, 'selected' => $this->institution_id && $institutionLabel ? [$this->institution_id => $institutionLabel] : []])
    @include('partials.event-filter-select', ['field' => 'language_codes', 'label' => __('Bahasa'), 'options' => $this->languageOptions(), 'multiple' => true, 'help' => __('Pilih satu atau lebih bahasa yang digunakan dalam majlis.')])
    @include('partials.event-filter-lookup', ['field' => 'person_ids', 'label' => __('Penceramah'), 'placeholder' => __('Cari atau pilih penceramah...'), 'help' => __('Pilih satu atau lebih penceramah.'), 'selected' => $this->personOptionLabels($this->person_ids), 'multiple' => true])
    @include('partials.event-filter-select', ['field' => 'event_category_ids', 'label' => __('Jenis majlis'), 'options' => $this->eventCategoryOptions, 'multiple' => true])
    <h3 class="sm:col-span-2 lg:col-span-3 font-bold text-emerald-950">{{ __('Topik & rujukan') }}</h3>
    @foreach(['domain_tag_ids' => ['domain', __('Topik / bidang')], 'discipline_tag_ids' => ['discipline', __('Topik lebih khusus')], 'source_tag_ids' => ['source', __('Sumber Rujukan Utama')], 'issue_tag_ids' => ['issue', __('Tema / Isu')]] as $field => [$code, $label])
        @include('partials.event-filter-lookup', ['field' => $field, 'label' => $label, 'placeholder' => __('Search'), 'selected' => $this->termOptionLabels($code, $this->{$field}), 'multiple' => true])
    @endforeach
    @include('partials.event-filter-lookup', ['field' => 'reference_ids', 'label' => __('Rujukan Kitab/Buku'), 'placeholder' => __('Cari atau pilih rujukan...'), 'selected' => $this->referenceOptionLabels($this->reference_ids), 'multiple' => true])
    @include('partials.event-filter-select', ['field' => 'gender', 'label' => __('Gender'), 'options' => collect(\App\Features\Events\Api\Enums\EventGenderRestriction::cases())->mapWithKeys(fn ($item) => [$item->value => $item->getLabel()])->all()])
    @include('partials.event-filter-select', ['field' => 'age_group', 'label' => __('Age Group'), 'options' => collect(\App\Features\Events\Api\Enums\EventAgeGroup::cases())->mapWithKeys(fn ($item) => [$item->value => $item->getLabel()])->all(), 'multiple' => true])
    @include('partials.event-filter-select', ['field' => 'children_allowed', 'label' => __('Children Allowed'), 'options' => ['1' => __('Yes'), '0' => __('No')]])
    @include('partials.event-filter-select', ['field' => 'is_muslim_only', 'label' => __('Muslim Only'), 'options' => ['1' => __('Yes'), '0' => __('No')]])
    <div class="sm:col-span-2 lg:col-span-3 flex justify-end">
        <button type="button" data-testid="apply-event-filters" x-on:click="$wire.applyFilterDraft(JSON.parse(JSON.stringify(draft)))"
            wire:loading.attr="disabled" wire:target="applyFilterDraft"
            class="rounded-xl bg-emerald-800 px-5 py-3 text-sm font-bold text-white hover:bg-emerald-900 disabled:opacity-60">
            {{ __('Apply filters') }}
        </button>
    </div>
</div>
