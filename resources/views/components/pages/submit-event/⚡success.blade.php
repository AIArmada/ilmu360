<?php

use Livewire\Component;

new class extends Component {};
?>

@section('title', __('Event Submitted') . ' - ' . config('app.name'))

@php
    $isAutoApproved = (bool) session('event_auto_approved', false);
    $isSession = filled(session('event_session_id'));
    $hasOccurrenceSubmission = filled(session('event_occurrence_id'));
    $isPublished = session('event_status') === 'approved'
        && ! session('event_occurrence_pending_review', false)
        && (! $hasOccurrenceSubmission || in_array(session('event_occurrence_status'), ['scheduled', 'published', 'live', 'delayed', 'postponed', 'rescheduled'], true));
    $hasPublicContainer = ! $isSession || (
        session('event_parent_visibility') !== 'private'
        && session('event_occurrence_visibility') !== 'private'
    );
    if (! $isSession && $hasOccurrenceSubmission) {
        $hasPublicContainer = session('event_parent_visibility') !== 'private'
            && session('event_occurrence_visibility') !== 'private';
    }
    $publicUrl = null;

    if ($isPublished && $hasPublicContainer && session('event_visibility') !== 'private' && filled(session('event_slug'))) {
        if ($isSession && filled(session('event_occurrence_slug')) && filled(session('event_session_slug'))) {
            $publicUrl = route('events.session', [session('event_slug'), session('event_occurrence_slug'), session('event_session_slug')]);
        } elseif ($hasOccurrenceSubmission && filled(session('event_occurrence_slug'))) {
            $publicUrl = route('events.occurrence', [session('event_slug'), session('event_occurrence_slug')]);
        } else {
            $publicUrl = route('events.show', session('event_slug'));
        }
    }
    $submitAnotherRoute = session('event_container_id')
        ? route('submit-event.create', ['event' => session('event_container_id')])
        : route('submit-event.create');
@endphp

<div class="bg-slate-50 min-h-screen py-20 pb-32">
    <div class="container mx-auto px-6 lg:px-12">
        <div class="max-w-2xl mx-auto text-center">
            <div
                class="inline-flex items-center justify-center w-24 h-24 rounded-full bg-emerald-100 text-emerald-600 mb-8">
                <svg class="w-12 h-12" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                </svg>
            </div>

            <h1 class="font-heading text-4xl font-bold text-slate-900 mb-4">
                {{ $isSession ? __('Session Added') : ($isPublished ? __('Event Published!') : __('Event Submitted!')) }}
            </h1>

            @if(session('event_title'))
                <p class="text-xl text-slate-600 mb-4">
                    <strong>"{{ session('event_title') }}"</strong>
                </p>
            @endif

            <p class="text-slate-500 text-lg mb-8 max-w-md mx-auto">
                {{ $isSession
                    ? __('This session has been added to :title.', ['title' => session('event_container_title')])
                    : ($isAutoApproved
                    ? __('Majlis institusi anda telah diterbitkan terus dan kini sedia untuk diuruskan dari papan pemuka institusi.')
                    : __('Terima kasih atas perkongsian anda! Pasukan kami akan menyemak butirannya dalam masa 24-48 jam.')) }}
            </p>

            @if(session('event_container_title'))
                <div class="bg-emerald-50/70 rounded-2xl p-5 shadow-sm border border-emerald-100 text-center mb-8 max-w-lg mx-auto">
                    <h3 class="font-heading text-lg font-bold text-emerald-900 mb-2">{{ __('Session Added') }}</h3>
                    <p class="text-sm text-emerald-800/80">
                        {{ __('This session has been added to :title.', ['title' => session('event_container_title')]) }}
                    </p>
                </div>
            @endif

            @if($publicUrl)
                <div
                    class="bg-indigo-50/50 rounded-2xl p-6 shadow-sm border border-indigo-100 text-center mb-8 max-w-lg mx-auto">
                    <h3 class="font-heading text-lg font-bold text-indigo-900 mb-2">{{ __('Pautan Majlis Anda') }}</h3>
                    <p class="text-sm text-indigo-700/80 mb-4">
                        @if(session('event_visibility') === 'public')
                            {{ __('Majlis anda boleh diakses sekarang dan terbuka kepada umum.') }}
                        @elseif(session('event_visibility') === 'unlisted')
                            {{ __('Majlis anda sedia untuk dikongsi kepada mereka yang mempunyai pautan ini.') }}
                        @else
                            {{ __('Majlis ini adalah peribadi dan hanya boleh diakses oleh anda.') }}
                        @endif
                    </p>
                    <a href="{{ $publicUrl }}"
                        class="inline-flex items-center gap-2 text-indigo-600 font-semibold hover:text-indigo-700 hover:underline group truncate w-full justify-center">
                        <span class="truncate">{{ $publicUrl }}</span>
                        <svg class="size-4 shrink-0 group-hover:translate-x-0.5 transition-transform" fill="none"
                            viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5L21 12m0 0l-7.5 7.5M21 12H3" />
                        </svg>
                    </a>
                </div>
            @endif

            <div class="bg-white rounded-3xl p-8 shadow-sm border border-slate-100 text-left mb-8">
                <h2 class="font-heading text-lg font-bold text-slate-900 mb-4">{{ __("Apa yang berlaku seterusnya?") }}
                </h2>
                <ul class="space-y-3">
                    <li class="flex items-start gap-3">
                        <span
                            class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-emerald-100 text-emerald-600 font-bold text-sm flex-shrink-0 mt-0.5">1</span>
                        <span class="text-slate-600">
                            @if($isSession && ! $publicUrl)
                                {{ __('This session has been added to :title.', ['title' => session('event_container_title')]) }}
                            @elseif(! $isPublished)
                                {{ __('Pasukan moderator kami akan menyemak butiran majlis dalam masa 24-48 jam untuk tujuan pengesahan.') }}
                            @elseif($publicUrl && session('event_visibility') === 'public')
                                {{ __('Majlis anda kini disiarkan dan boleh dicari secara terus oleh orang awam.') }}
                            @elseif($publicUrl && session('event_visibility') === 'unlisted')
                                {{ __('Majlis anda tidak disenaraikan dalam carian awam, tetapi boleh diakses segera oleh sesiapa yang mempunyai pautan.') }}
                            @else
                                {{ __('Majlis ini disimpan sebagai naskhah peribadi dan belum diterbitkan kepada umum.') }}
                            @endif
                        </span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span
                            class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-emerald-100 text-emerald-600 font-bold text-sm flex-shrink-0 mt-0.5">2</span>
                        <span
                            class="text-slate-600">{{ ($isPublished || $isSession)
                                ? __('Anda boleh mengemas kini butiran majlis ini pada bila-bila masa dari papan pemuka institusi anda.')
                                : __('Pasukan moderator kami akan menyemak butiran majlis dalam masa 24-48 jam untuk tujuan pengesahan.') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span
                            class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-emerald-100 text-emerald-600 font-bold text-sm flex-shrink-0 mt-0.5">3</span>
                        <span
                            class="text-slate-600">{{ $publicUrl
                                ? __('Gunakan pautan majlis di bawah untuk kongsi terus kepada ahli kariah atau peserta.')
                                : __('Sekiranya terdapat keperluan, kami akan menghubungi anda melalui maklumat yang telah diberikan.') }}</span>
                    </li>
                </ul>
            </div>

            <div class="flex flex-col sm:flex-row gap-4 justify-center">
                <a href="{{ $submitAnotherRoute }}" wire:navigate
                    class="inline-flex h-12 items-center justify-center rounded-xl bg-emerald-600 px-6 font-semibold text-white shadow-lg shadow-emerald-600/30 hover:bg-emerald-700 transition-colors">
                    {{ session('event_container_id') ? __('Add Another Session') : __('Submit Another Event') }}
                </a>
                @if(session('event_container_id'))
                    @php
                        $urusUrl = app(\App\Platform\Admin\UrusUrl::class);
                        $successEventTenant = $urusUrl->forEventId((string) session('event_container_id'), auth()->user());
                        $successEventUrl = $successEventTenant !== null
                            ? $urusUrl->resourceUrl(
                                $successEventTenant,
                                \App\Features\Events\EntryPoints\Filament\Resources\Events\EventResource::class,
                                'view',
                                ['record' => session('event_container_id')],
                            )
                            : null;
                    @endphp
                    @if($successEventUrl !== null)
                        <a href="{{ $successEventUrl }}"
                            class="inline-flex h-12 items-center justify-center rounded-xl bg-white border border-emerald-200 px-6 font-semibold text-emerald-700 hover:bg-emerald-50 transition-colors">
                            {{ __('Back to Event') }}
                        </a>
                    @endif
                @endif
                @if(session('submission_institution_id'))
                    @php
                        $urusUrl = app(\App\Platform\Admin\UrusUrl::class);
                        $successInstitutionTenant = $urusUrl->forSubjectId(
                            \App\Features\Membership\Api\MemberSubjectType::Institution,
                            (string) session('submission_institution_id'),
                            auth()->user(),
                        );
                        $successInstitutionUrl = $successInstitutionTenant !== null
                            ? $urusUrl->resourceUrl(
                                $successInstitutionTenant,
                                \App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\InstitutionResource::class,
                                'view',
                                ['record' => session('submission_institution_id')],
                            )
                            : null;
                    @endphp
                    @if($successInstitutionUrl !== null)
                        <a href="{{ $successInstitutionUrl }}"
                            class="inline-flex h-12 items-center justify-center rounded-xl bg-white border border-emerald-200 px-6 font-semibold text-emerald-700 hover:bg-emerald-50 transition-colors">
                            {{ __('Back to Institution') }}
                        </a>
                    @endif
                @endif
                <a href="{{ route('events.index') }}" wire:navigate
                    class="inline-flex h-12 items-center justify-center rounded-xl bg-white border border-slate-200 px-6 font-semibold text-slate-700 hover:bg-slate-50 transition-colors">
                    {{ __('Browse Events') }}
                </a>
            </div>
        </div>
    </div>
</div>
