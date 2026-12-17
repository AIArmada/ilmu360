@php
    $multiple = $multiple ?? false;
    $id = 'event-filter-'.str_replace('.', '-', $field);
@endphp
<div>
    <label for="{{ $id }}" class="mb-1 block text-xs font-bold text-slate-700">{{ $label }}</label>
    <select id="{{ $id }}" name="{{ $field }}" @if(in_array($field, ['country_id', 'state_id'], true)) wire:model.live="filterData.{{ $field }}" @else x-model="draft.{{ $field }}" @endif
        data-signal-change-event="filter.changed"
        data-signal-category="filter"
        data-signal-component="events_index_filters"
        data-signal-control="{{ $field }}"
        data-signal-props='@json(['surface' => 'events_index'])'
        @if($multiple) multiple size="4" @endif
        class="w-full rounded-xl border border-emerald-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-emerald-500 focus:ring-emerald-500">
        @unless($multiple)
            <option value="">{{ $placeholder ?? __('Any') }}</option>
        @endunless
        @foreach($options as $value => $optionLabel)
            <option value="{{ $value }}">{{ $optionLabel }}</option>
        @endforeach
    </select>
    @if(isset($help))<p class="mt-1 text-xs text-slate-600">{{ $help }}</p>@endif
</div>
