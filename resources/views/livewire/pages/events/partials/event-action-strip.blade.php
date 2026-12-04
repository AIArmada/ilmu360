{{-- Personal actions a reader takes after deciding to come: attend, save,
     check in, plus the admin shortcut. Kept out of the hero so the hero still
     carries exactly one filled button. Shared by the date page and the
     multi-date listing. Sharing lives in the hero and the closing band, so it
     is not repeated here.

     Expects: $event, $eventActionsDisabled, $checkInOffered, $canEditEvent. --}}
<div class="border-b border-[#e6dccb] bg-[#fffdf9]">
    <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-center gap-x-6 gap-y-2.5 px-5 py-3 sm:justify-between sm:px-8 lg:px-12">
        <div class="flex w-full min-w-0 items-center justify-center gap-1.5 sm:w-auto sm:flex-wrap sm:gap-2">
            {{-- "Akan Hadir" is a promise to turn up; offering it for a majlis
                 that has already finished would be a lie. --}}
            @if(! $eventActionsDisabled && $this->eventTimeStatus !== 'past')
                <button
                    type="button"
                    wire:click="toggleGoing"
                    data-signal-event="engagement.event_going_clicked" data-signal-category="engagement" data-signal-component="event_detail_actions" data-signal-control="going" data-signal-entity-type="event" data-signal-entity-id="{{ $event->id }}"
                    wire:loading.attr="disabled"
                    class="inline-flex flex-none items-center justify-center gap-1.5 whitespace-nowrap rounded-full border px-3 py-2 text-[12px] font-semibold backdrop-blur-md transition duration-300 ease-[cubic-bezier(0.22,1,0.36,1)] sm:gap-2 sm:px-4 sm:text-[13px] active:scale-[0.98] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#14342e] {{ $this->isGoing ? 'border-[#14342e] bg-[linear-gradient(180deg,#1d4a41,#14342e)] text-[#fdfaf2] shadow-[inset_0_1px_0_rgba(255,255,255,0.14),0_10px_22px_-16px_rgba(20,52,46,0.8)] hover:bg-[#1d4a41]' : 'border-[#2f5d43]/30 bg-[linear-gradient(180deg,rgba(255,255,255,0.95),rgba(230,241,233,0.92))] text-[#1c4636] shadow-[inset_0_1px_0_rgba(255,255,255,0.9),0_8px_18px_-14px_rgba(20,52,46,0.55)] hover:border-[#2f5d43]/55 hover:bg-[linear-gradient(180deg,rgba(255,255,255,1),rgba(220,236,225,0.95))]' }}" x-bind:class="{ [@js('border-[#14342e] bg-[linear-gradient(180deg,#1d4a41,#14342e)] text-[#fdfaf2] shadow-[inset_0_1px_0_rgba(255,255,255,0.14),0_10px_22px_-16px_rgba(20,52,46,0.8)] hover:bg-[#1d4a41]')]: $wire.isGoing, [@js('border-[#2f5d43]/30 bg-[linear-gradient(180deg,rgba(255,255,255,0.95),rgba(230,241,233,0.92))] text-[#1c4636] shadow-[inset_0_1px_0_rgba(255,255,255,0.9),0_8px_18px_-14px_rgba(20,52,46,0.55)] hover:border-[#2f5d43]/55 hover:bg-[linear-gradient(180deg,rgba(255,255,255,1),rgba(220,236,225,0.95))]')]: ! $wire.isGoing }"
                >
                    <span x-show="$wire.isGoing" @if(! $this->isGoing) style="display: none;" @endif><flux:icon.calendar-days class="size-4 max-[359px]:hidden" variant="solid" /></span><span x-show="! $wire.isGoing" @if($this->isGoing) style="display: none;" @endif><flux:icon.calendar-days class="size-4 max-[359px]:hidden" variant="outline" /></span>
                    <span x-text="$wire.isGoing ? @js(__('Hadir')) : @js(__('Akan Hadir'))">{{ $this->isGoing ? __('Hadir') : __('Akan Hadir') }}</span>
                        <span class="hidden rounded-full px-1.5 py-0.5 font-mono text-[11px] min-[400px]:inline-block {{ $this->isGoing ? 'bg-[#f7f3e8]/20 text-[#fdfaf2]' : 'bg-[#d8e6db] text-[#1c4636]' }}" x-bind:class="{ [@js('bg-[#f7f3e8]/20 text-[#fdfaf2]')]: $wire.isGoing, [@js('bg-[#d8e6db] text-[#1c4636]')]: ! $wire.isGoing }" x-show="$wire.goingCount > 0" @if($this->goingCount <= 0) style="display: none;" @endif x-text="$wire.goingCount">{{ $this->goingCount }}</span>
                </button>
            @endif

            <button
                type="button"
                wire:click="toggleSave"
                    data-signal-event="engagement.event_save_clicked" data-signal-category="engagement" data-signal-component="event_detail_actions" data-signal-control="save" data-signal-entity-type="event" data-signal-entity-id="{{ $event->id }}"
                wire:loading.attr="disabled"
                class="inline-flex flex-none items-center justify-center gap-1.5 whitespace-nowrap rounded-full border px-3 py-2 text-[12px] font-semibold backdrop-blur-md transition duration-300 ease-[cubic-bezier(0.22,1,0.36,1)] sm:gap-2 sm:px-4 sm:text-[13px] active:scale-[0.98] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#14342e] {{ $this->isSaved ? 'border-[#14342e] bg-[linear-gradient(180deg,#1d4a41,#14342e)] text-[#fdfaf2] shadow-[inset_0_1px_0_rgba(255,255,255,0.14),0_10px_22px_-16px_rgba(20,52,46,0.8)] hover:bg-[#1d4a41]' : 'border-[#c9962f]/35 bg-[linear-gradient(180deg,rgba(255,253,247,0.95),rgba(250,240,216,0.92))] text-[#7a5410] shadow-[inset_0_1px_0_rgba(255,255,255,0.95),0_8px_18px_-14px_rgba(138,95,19,0.45)] hover:border-[#c9962f]/60 hover:bg-[linear-gradient(180deg,rgba(255,255,252,1),rgba(247,235,205,0.95))]' }}" x-bind:class="{ [@js('border-[#14342e] bg-[linear-gradient(180deg,#1d4a41,#14342e)] text-[#fdfaf2] shadow-[inset_0_1px_0_rgba(255,255,255,0.14),0_10px_22px_-16px_rgba(20,52,46,0.8)] hover:bg-[#1d4a41]')]: $wire.isSaved, [@js('border-[#c9962f]/35 bg-[linear-gradient(180deg,rgba(255,253,247,0.95),rgba(250,240,216,0.92))] text-[#7a5410] shadow-[inset_0_1px_0_rgba(255,255,255,0.95),0_8px_18px_-14px_rgba(138,95,19,0.45)] hover:border-[#c9962f]/60 hover:bg-[linear-gradient(180deg,rgba(255,255,252,1),rgba(247,235,205,0.95))]')]: ! $wire.isSaved }"
            >
                <svg class="size-4 max-[359px]:hidden" viewBox="0 0 24 24" fill="{{ $this->isSaved ? 'currentColor' : 'none' }}" x-bind:fill="$wire.isSaved ? 'currentColor' : 'none'" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 5a2 2 0 012-2h10a2 2 0 012 2v16l-7-3.5L5 21V5z" /></svg>
                <span x-text="$wire.isSaved ? @js(__('Disimpan')) : @js(__('Simpan'))">{{ $this->isSaved ? __('Disimpan') : __('Simpan') }}</span>
            </button>

            @if($checkInOffered)
                @php
                    $checkInAvailable = (bool) ($this->checkInState['available'] ?? false);
                    $checkInBlocked = auth()->check() && ! $checkInAvailable && ! $this->isCheckedIn;
                @endphp
                <button
                    type="button"
                    wire:click="checkIn"
                    data-signal-event="engagement.event_check_in_clicked" data-signal-category="engagement" data-signal-component="event_detail_actions" data-signal-control="check_in" data-signal-entity-type="event" data-signal-entity-id="{{ $event->id }}"
                    wire:loading.attr="disabled"
                    @disabled($checkInBlocked)
                    @if($checkInBlocked && filled($this->checkInState['reason'] ?? null)) title="{{ $this->checkInState['reason'] }}" @endif
                    class="inline-flex flex-none items-center justify-center gap-1.5 whitespace-nowrap rounded-full border px-3 py-2 text-[12px] font-semibold backdrop-blur-md transition duration-300 ease-[cubic-bezier(0.22,1,0.36,1)] sm:gap-2 sm:px-4 sm:text-[13px] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#14342e] {{ $this->isCheckedIn ? 'border-[#2f5d43] bg-[linear-gradient(180deg,#2f5d43,#24513c)] text-[#f4faf6] shadow-[inset_0_1px_0_rgba(255,255,255,0.16),0_10px_22px_-16px_rgba(20,52,46,0.75)]' : ($checkInBlocked ? 'cursor-not-allowed border-[#eee7d8] bg-[#faf6ed] text-[#a49a8a]' : 'border-[#2c6e91]/25 bg-[linear-gradient(180deg,rgba(255,255,255,0.95),rgba(230,241,247,0.92))] text-[#21506a] shadow-[inset_0_1px_0_rgba(255,255,255,0.9),0_8px_18px_-14px_rgba(33,80,106,0.45)] hover:border-[#2c6e91]/45 hover:bg-[linear-gradient(180deg,rgba(255,255,255,1),rgba(222,236,244,0.95))] active:scale-[0.98]') }}"
                >
                    <svg class="size-4 max-[359px]:hidden" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                    {{ $this->isCheckedIn ? __('Sudah check-in') : __('Check-in') }}
                </button>
            @endif
        </div>

        @if($canEditEvent)
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ \App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource::getUrl('edit', ['record' => $event], panel: 'admin') }}" target="_blank" data-testid="event-admin-edit-button" class="inline-flex items-center gap-2 rounded-full border border-[#e6d3a3] bg-[#fdf7e7] px-4 py-2 text-[13px] font-semibold text-[#7a5410] transition duration-300 hover:border-[#c9962f] hover:bg-[#fbf0d6] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#c9962f]">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125M18 14v4.75A2.25 2.25 0 0 1 15.75 21H5.25A2.25 2.25 0 0 1 3 18.75V8.25A2.25 2.25 0 0 1 5.25 6H10" /></svg>
                    {{ __('Edit') }}
                </a>
            </div>
        @endif
    </div>
</div>
