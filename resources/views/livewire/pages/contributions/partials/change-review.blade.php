@php
    $changeReview = $this->changeReview;
    $decision = $this->changeReviewDecision;
    $rules = is_array($changeReview['rules'] ?? null) ? $changeReview['rules'] : [];
    $diff = is_array($changeReview['diff'] ?? null) ? $changeReview['diff'] : [];
    $audience = is_array($changeReview['audience'] ?? null) ? $changeReview['audience'] : [];
@endphp

@if($changeReview)
    <section class="rounded-2xl border border-sky-200 bg-sky-50 px-4 py-5 shadow-sm sm:rounded-3xl sm:px-5">
        <p class="text-xs font-bold uppercase tracking-[0.22em] text-sky-700">{{ __('Change Review') }}</p>
        <h2 class="mt-2 font-heading text-2xl font-bold text-slate-900">{{ $changeReview['decision_label'] ?? '' }}</h2>

        @error('data')
            <div class="mt-3 rounded-xl border border-rose-200 bg-white px-3 py-2 text-sm text-rose-700">{{ $message }}</div>
        @enderror

        @if($rules !== [])
            <ul class="mt-3 space-y-2 text-sm leading-6 text-slate-700">
                @foreach($rules as $rule)
                    <li>
                        <span class="font-semibold">{{ $rule['reason'] ?? '' }}</span>
                        @if(! empty($rule['fields']))
                            <span class="text-slate-500"> ({{ implode(', ', $rule['fields']) }})</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if($diff !== [])
            <div class="mt-4 overflow-hidden rounded-xl border border-sky-100 bg-white">
                <table class="min-w-full divide-y divide-sky-100 text-sm">
                    <thead class="bg-sky-50 text-left text-xs uppercase tracking-wider text-slate-600">
                        <tr>
                            <th class="px-3 py-2">{{ __('Field') }}</th>
                            <th class="px-3 py-2">{{ __('Before') }}</th>
                            <th class="px-3 py-2">{{ __('After') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sky-50">
                        @foreach($diff as $field => $values)
                            <tr>
                                <td class="px-3 py-2 font-semibold text-slate-700">{{ $field }}</td>
                                <td class="px-3 py-2 text-slate-600">{{ is_scalar($values['before'] ?? null) ? ($values['before'] ?? '—') : json_encode($values['before'] ?? null) }}</td>
                                <td class="px-3 py-2 text-slate-900">{{ is_scalar($values['after'] ?? null) ? ($values['after'] ?? '—') : json_encode($values['after'] ?? null) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if($audience !== [])
            <div class="mt-4 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                <div class="rounded-xl bg-white px-3 py-2">
                    <div class="text-xs uppercase tracking-wider text-slate-500">{{ __('Saved') }}</div>
                    <div class="font-semibold text-slate-900">{{ $audience['saved_count'] ?? 0 }}</div>
                </div>
                <div class="rounded-xl bg-white px-3 py-2">
                    <div class="text-xs uppercase tracking-wider text-slate-500">{{ __('Going') }}</div>
                    <div class="font-semibold text-slate-900">{{ $audience['going_count'] ?? 0 }}</div>
                </div>
                <div class="rounded-xl bg-white px-3 py-2">
                    <div class="text-xs uppercase tracking-wider text-slate-500">{{ __('Registrations') }}</div>
                    <div class="font-semibold text-slate-900">{{ $audience['registration_count'] ?? 0 }}</div>
                </div>
                <div class="rounded-xl bg-white px-3 py-2">
                    <div class="text-xs uppercase tracking-wider text-slate-500">{{ __('Recipients') }}</div>
                    <div class="font-semibold text-slate-900">{{ $audience['total_recipient_count'] ?? 0 }}</div>
                </div>
            </div>
        @endif

        @if($decision === 'notify_in_place' || ($decision === 'clarification_required' && $this->changeResolution === 'same_event'))
            @if($decision === 'clarification_required')
                <fieldset class="mt-4 space-y-2">
                    <legend class="text-sm font-semibold text-slate-800">{{ __('Is this still the same event?') }}</legend>
                    <label class="flex items-center gap-2 text-sm text-slate-700">
                        <input type="radio" wire:model.live="changeResolution" value="same_event" class="rounded border-slate-300">
                        {{ __('Same event — save and notify attendees') }}
                    </label>
                    <label class="flex items-center gap-2 text-sm text-slate-700">
                        <input type="radio" wire:model.live="changeResolution" value="different_event" class="rounded border-slate-300">
                        {{ __('Different event — replacement required') }}
                    </label>
                </fieldset>
            @endif

            <div class="mt-4 space-y-3">
                <label class="block text-sm font-semibold text-slate-800">
                    {{ __('Public notice') }}
                    <textarea wire:model="changePublicMessage" rows="3" maxlength="2000" class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"></textarea>
                </label>
                <label class="block text-sm font-semibold text-slate-800">
                    {{ __('Internal note') }}
                    <textarea wire:model="changeInternalNote" rows="2" class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"></textarea>
                </label>
            </div>
        @endif

        <div class="mt-4 flex flex-wrap gap-2">
            @if(in_array($decision, ['notify_in_place', 'clarification_required'], true))
                @if($decision !== 'clarification_required' || $this->changeResolution === 'same_event')
                    <button type="button" wire:click="confirmChangeReview"
                        class="inline-flex items-center rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-emerald-700">
                        {{ __('Save & notify') }}
                    </button>
                @else
                    <span class="rounded-xl bg-amber-100 px-3 py-2 text-sm font-semibold text-amber-800">
                        {{ __('Create a replacement event to preserve the original.') }}
                    </span>
                @endif
            @endif
            @if($decision === 'replacement_required' || ($decision === 'clarification_required' && $this->changeResolution === 'different_event'))
                <button type="button" wire:click="createReplacementDraft"
                    class="inline-flex items-center rounded-xl bg-amber-600 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-amber-700">
                    {{ __('Create replacement draft') }}
                </button>
            @endif
            @if($decision === 'blocked')
                <span class="rounded-xl bg-rose-100 px-3 py-2 text-sm font-semibold text-rose-800">
                    {{ __('Saving in place is blocked. Correct the blocked fields or use the appropriate moderation workflow.') }}
                </span>
            @endif
            <button type="button" wire:click="dismissChangeReview"
                class="inline-flex items-center rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-50">
                {{ __('Cancel') }}
            </button>
        </div>
    </section>
@endif
