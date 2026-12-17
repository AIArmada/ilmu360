@php
    $multiple = $multiple ?? false;
    $id = 'event-filter-'.str_replace('.', '-', $field);
    $scope = $scope ?? [];
    $selected = (object) $selected;
    $signature = hash('sha256', json_encode([$scope, $selected], JSON_THROW_ON_ERROR));
@endphp
<fieldset wire:key="{{ $id }}-{{ $signature }}" class="min-w-0"
    x-data="{
        selected: @js($selected),
        options: {},
        pending: null,
        timer: null,
        sequence: 0,
        loading: false,
        failed: false,
        search(value) {
            const generation = ++this.sequence;
            clearTimeout(this.timer);
            this.pending?.abort();
            this.options = {};
            this.failed = false;
            this.loading = false;
            const query = value.trim();
            if (query.length < 2) return;
            this.loading = true;
            this.timer = setTimeout(async () => {
                const params = new URLSearchParams({field: @js($field), q: query});
                const scope = @js($scope);
                for (const name of ['country_id', 'state_id']) {
                    if (scope[name]) params.set(name, scope[name]);
                }
                for (const [role, id] of Object.entries(scope.area_assignments || {})) {
                    if (id) params.set('area_assignments[' + role + ']', id);
                }
                this.pending = new AbortController();
                try {
                    const response = await fetch(@js(route('events.filter-options')) + '?' + params, {
                        headers: {'Accept': 'application/json'},
                        signal: this.pending.signal,
                        credentials: 'same-origin',
                        cache: 'no-store',
                    });
                    if (!response.ok) throw new Error('lookup');
                    const payload = await response.json();
                    if (generation === this.sequence) this.options = payload.data;
                } catch (error) {
                    if (generation === this.sequence && error.name !== 'AbortError') this.failed = true;
                } finally {
                    if (generation === this.sequence) this.loading = false;
                }
            }, 300);
        },
        choose(id, label) {
            const next = @js($multiple) ? {...this.selected} : {};
            if (Object.hasOwn(this.selected, id)) delete next[id];
            else next[id] = label;
            this.selected = next;
            const value = @js($multiple) ? Object.keys(next) : (Object.keys(next)[0] ?? null);
            @if($field === 'institution_id' || str_starts_with($field, 'area_assignments.'))
                this.$wire.set(@js('filterData.'.$field), value);
            @else
                this.draft[@js($field)] = value;
            @endif
            this.$refs.signalControl.dispatchEvent(new Event('change', { bubbles: true }));
        },
        destroy() {
            ++this.sequence;
            clearTimeout(this.timer);
            this.pending?.abort();
        }
    }">
    <legend class="mb-1 text-xs font-bold text-slate-700">{{ $label }}</legend>
    <input type="hidden" x-ref="signalControl" name="{{ $field }}" value=""
        data-signal-change-event="filter.changed"
        data-signal-category="filter"
        data-signal-component="events_index_filters"
        data-signal-control="{{ $field }}"
        data-signal-props='@json(['surface' => 'events_index'])'>
    <div class="mb-2 flex flex-wrap gap-1">
        <template x-for="[id, name] in Object.entries(selected)" :key="id">
            <button type="button" @click="choose(id, name)" :aria-label="name + ' — ' + @js(__('Remove'))"
                class="rounded-lg bg-emerald-100 px-2 py-1 text-xs text-emerald-900">
                <span x-text="name"></span> ×
            </button>
        </template>
    </div>
    <label for="{{ $id }}" class="sr-only">{{ $label }}</label>
    <input id="{{ $id }}" type="search" autocomplete="off" maxlength="100" placeholder="{{ $placeholder }}"
        @input="search($event.target.value)" aria-controls="{{ $id }}-options"
        class="w-full rounded-xl border border-emerald-200 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:ring-emerald-500">
    @if(isset($help))<p class="mt-1 text-xs text-slate-600">{{ $help }}</p>@endif
    <div role="status" aria-live="polite" class="text-xs text-slate-600">
        <span x-show="loading" x-cloak>{{ __('Loading...') }}</span>
        <span x-show="failed" x-cloak>{{ __('Unable to load options. Try again.') }}</span>
    </div>
    <ul id="{{ $id }}-options" class="max-h-48 overflow-y-auto">
        <template x-for="[id, name] in Object.entries(options)" :key="id">
            <li>
                <button type="button" @click="choose(id, name)" :aria-pressed="Object.hasOwn(selected, id)"
                    class="w-full rounded px-2 py-2 text-left text-sm text-slate-700 hover:bg-emerald-50 focus:bg-emerald-50">
                    <span x-text="name"></span>
                </button>
            </li>
        </template>
    </ul>
</fieldset>
