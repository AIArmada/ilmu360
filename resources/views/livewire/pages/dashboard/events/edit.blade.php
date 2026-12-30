@php
    $pendingUpdateRequest = $this->pendingUpdateRequest;
    $canDirectEdit = $this->canDirectEdit;
    $returnUrl = $this->subjectPresentation['redirect_url'];
@endphp

@section('title', __('Edit Event') . ' - ' . config('app.name'))

<div class="bg-white pb-0">
    <div class="mx-auto flex w-full max-w-5xl flex-col gap-3 px-4 py-4 sm:px-6 sm:py-6 lg:px-8 lg:py-8">
        <header class="space-y-4 sm:space-y-5">
            <a
                href="{{ $returnUrl }}"
                class="inline-flex items-center gap-1.5 text-sm font-semibold text-emerald-800 transition hover:text-emerald-950"
            >
                ← {{ __('Back') }}
            </a>

            <div>
                <p class="text-xs font-bold uppercase tracking-[0.18em] text-emerald-700">{{ __('Event') }}</p>
                <h1 class="mt-2 font-heading text-3xl font-bold tracking-tight text-slate-900 sm:text-4xl">
                    {{ __('Edit Event') }}
                </h1>
                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-500">
                    {{ $canDirectEdit
                        ? __('Update the event details below and save your changes.')
                        : __('Update the event details below and submit them for review.') }}
                </p>
            </div>

            @if($pendingUpdateRequest)
                <section class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-4 shadow-sm sm:rounded-3xl sm:px-5 sm:py-5">
                    <p class="text-xs font-bold uppercase tracking-[0.22em] text-amber-700">{{ __('Pending Request') }}</p>
                    <p class="mt-2 text-sm leading-6 text-amber-900">
                        {{ __('A contribution request for this event is already pending. Please wait for it to be reviewed before submitting another change.') }}
                    </p>
                </section>
            @endif
        </header>

        @if(! $pendingUpdateRequest)
            @include('livewire.pages.contributions.partials.change-review')

            <form wire:submit="submit" class="space-y-4">
                {{ $this->form }}

                @error('data')
                    <div class="rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ $message }}</div>
                @enderror

                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <button
                        type="submit"
                        class="inline-flex w-full items-center justify-center rounded-xl bg-emerald-600 px-5 py-3.5 text-sm font-semibold text-white transition hover:bg-emerald-700 sm:w-auto"
                    >
                        {{ $canDirectEdit ? __('Save Changes') : __('Submit Update Request') }}
                    </button>
                </div>
            </form>
        @endif

        <x-filament-actions::modals />
    </div>
</div>
