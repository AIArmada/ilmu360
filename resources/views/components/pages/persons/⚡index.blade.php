<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use AIArmada\Persons\Enums\Gender;
use App\Features\Engagement\Api\EngagementSubjectType;
use App\Features\Engagement\Api\SubjectFollowCommands;
use App\Features\Engagement\Api\SubjectFollows;
use App\Features\Engagement\Services\DirectoryFollowSubjectResolver;
use App\Features\Persons\Queries\PersonDirectoryQuery;
use App\Models\User;
use App\Platform\Search\DirectoryContinuationPaginator;
use App\Platform\Search\DirectoryRotation;
use App\Shared\Auth\IntendedRedirect;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.public')] #[Title('Persons - ilmu360°')] class extends Component
{
    use WithPagination;

    #[Url]
    public ?string $search = null;

    #[Url(history: true)]
    public ?string $directory_seed = null;

    #[Url(history: true)]
    public ?string $directory_cursor = null;

    #[Url]
    public ?string $sort = null;

    #[Url]
    public ?string $title_id = null;

    #[Url]
    public ?string $language_id = null;

    #[Url]
    public ?string $state_id = null;

    #[Url]
    public ?bool $upcoming_only = null;

    #[Url]
    public ?bool $followed_only = null;

    public function mount(): void
    {
        $user = auth()->user();
        $this->directory_seed = DirectoryRotation::continuationSeed($this->directory_seed);

        if (! $user instanceof User) {
            $this->followed_only = null;
        }
    }

    #[Computed]
    public function persons(): LengthAwarePaginatorContract
    {
        return app(PersonDirectoryQuery::class)->paginate(
            search: $this->normalizedSearch(),
            sort: $this->sort,
            titleId: $this->normalizedFilterId($this->title_id),
            languageId: $this->normalizedFilterId($this->language_id),
            stateId: $this->normalizedFilterId($this->state_id),
            upcomingOnly: $this->upcoming_only === true,
            followedOnly: $this->followed_only === true && auth()->user() instanceof User,
            followingPersonIds: $this->followedOnlyIds(),
            page: max(1, (int) $this->getPage()),
            paginationMeta: $this->paginationMeta(),
            directorySeed: $this->directory_seed,
            directoryCursor: $this->directory_cursor,
            actorId: auth()->user() instanceof User ? (string) auth()->id() : null,
            requestQuery: request()->query(),
            requestUrl: request()->url(),
        );
    }

    public function continueDirectory(): void
    {
        $paginator = $this->persons;

        if (! $paginator instanceof DirectoryContinuationPaginator || $paginator->nextCursor === null) {
            return;
        }

        $this->directory_seed = $paginator->directorySeed;
        $this->directory_cursor = $paginator->nextCursor;
        $this->resetPage();
        unset($this->persons, $this->followingCardIds);
    }

    public function restartDirectory(): void
    {
        $this->directory_cursor = null;
        $this->directory_seed = DirectoryRotation::continuationSeed(null);
        $this->resetPage();
        unset($this->persons, $this->followingCardIds);
    }

    public function updatedSearch(): void
    {
        $this->restartDirectory();
    }

    public function updatedSort(): void
    {
        $this->restartDirectory();
    }

    public function updatedTitleId(): void
    {
        $this->restartDirectory();
    }

    public function updatedLanguageId(): void
    {
        $this->restartDirectory();
    }

    public function updatedStateId(): void
    {
        $this->restartDirectory();
    }

    public function updatedFollowedOnly(): void
    {
        $this->restartDirectory();
    }

    public function toggleUpcomingOnly(): void
    {
        $this->upcoming_only = $this->upcoming_only === true ? null : true;
        $this->restartDirectory();
    }

    public function toggleFollowedOnly(): void
    {
        $this->followed_only = $this->followed_only === true ? null : true;
        $this->restartDirectory();
    }

    public function clearFilters(): void
    {
        $this->title_id = null;
        $this->language_id = null;
        $this->state_id = null;
        $this->upcoming_only = null;
        $this->followed_only = null;
        $this->restartDirectory();
    }

    public function clearSearch(): void
    {
        $this->search = null;
        $this->restartDirectory();
    }

    public function toggleFollow(string $personId): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            $this->redirect(IntendedRedirect::loginUrl(route('persons.index', $this->directoryQueryString(), absolute: false)), navigate: true);

            return;
        }

        $subject = app(DirectoryFollowSubjectResolver::class)->resolve('person', $personId);

        if (! $subject instanceof \App\Shared\Directory\FollowableSubject) {
            return;
        }

        if (OwnerContext::withOwner(null, fn (): bool => app(SubjectFollows::class)->followStateFor((string) $user->getKey(), EngagementSubjectType::Person, $subject->id)->isFollowing)) {
            app(SubjectFollowCommands::class)->unfollow($subject->morphType, $subject->id, (string) $user->getKey());
        } else {
            app(SubjectFollowCommands::class)->follow(
                $subject->morphType,
                $subject->id,
                (string) $user->getKey(),
                ['person_id' => $subject->id],
            );
        }

        if ($this->followed_only === true) {
            $this->restartDirectory();
        }

        unset($this->persons, $this->followingCardIds);
    }

    /** @return list<string> */
    private function followedOnlyIds(): array
    {
        $user = auth()->user();

        return $this->followed_only === true && $user instanceof User
            ? OwnerContext::withOwner(null, fn (): array => app(SubjectFollows::class)->followedSubjectIds((string) $user->getKey(), EngagementSubjectType::Person))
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

        $ids = array_values(array_map(static fn ($record): string => (string) $record->getKey(), $this->persons->items()));
        $states = OwnerContext::withOwner(null, fn (): array => app(SubjectFollows::class)->followStatesFor((string) $user->getKey(), EngagementSubjectType::Person, $ids));
        $following = [];

        foreach ($states as $id => $state) {
            if ($state->isFollowing) {
                $following[$id] = true;
            }
        }

        return $following;
    }

    private function normalizedFilterId(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return Str::isUuid($value) ? $value : null;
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
     * @return array<string, string>
     */
    private function directoryQueryString(): array
    {
        return collect([
            'search' => $this->normalizedSearch(),
            'sort' => $this->sort,
            'title_id' => $this->normalizedFilterId($this->title_id),
            'language_id' => $this->normalizedFilterId($this->language_id),
            'state_id' => $this->normalizedFilterId($this->state_id),
            'upcoming_only' => $this->upcoming_only === true ? '1' : null,
            'followed_only' => $this->followed_only === true ? '1' : null,
        ])
            ->filter(static fn (mixed $value): bool => filled($value))
            ->map(static fn (mixed $value): string => (string) $value)
            ->all();
    }

    /**
     * @return array{path: string, query: array<string, mixed>}
     */
    private function paginationMeta(): array
    {
        return [
            'path' => request()->url(),
            'query' => array_merge(request()->query(), $this->directoryQueryString()),
        ];
    }
};
?>

@section('title', __('Islamic speaker directory') . ' - ' . config('app.name'))
@section('meta_description', __('Find trusted speaker profiles, upcoming Islamic learning events, and talks across Malaysia.'))
@section('og_url', route('persons.index'))
@section('og_image', asset('images/placeholders/person.png'))
@section('og_image_alt', __('Islamic speaker directory'))
@section('og_image_width', '1024')
@section('og_image_height', '1024')

<div data-art-direction="living-majlis" class="living-majlis-field relative min-h-screen overflow-x-clip text-slate-800">
    <!-- Hero Section -->
    <div class="relative isolate overflow-hidden border-b border-emerald-900/[0.06]">
        <!-- Reference-matched architectural background with a clear text field on the left. -->
        <div data-material="hero-field" class="absolute inset-0 overflow-hidden bg-[#f7f3e8]">
            <picture class="absolute inset-0">
                <source media="(max-width: 639px)" srcset="{{ asset('images/speakers/penceramah-hero-background-mobile-v1.webp') }}" type="image/webp">
                <img
                    srcset="{{ asset('images/speakers/penceramah-hero-background-v3.webp') }}" src="{{ asset('images/speakers/penceramah-hero-background-v3.png') }}"
                    alt=""
                    aria-hidden="true"
                    class="absolute inset-0 h-full w-full object-cover object-center sm:object-[42%_center] lg:object-center"
                    width="1672"
                    height="941"
                    loading="eager"
                    fetchpriority="high"
                    decoding="async"
                >
            </picture>
            <div class="absolute inset-0 bg-gradient-to-r from-[#fffdf8]/78 via-[#fffdf8]/24 to-transparent"></div>
            <div
                class="absolute inset-0 sm:hidden"
                style="background: linear-gradient(90deg, rgba(255,253,248,.97) 0%, rgba(255,253,248,.92) 50%, rgba(255,253,248,.65) 78%, rgba(255,253,248,.28) 94%, rgba(255,253,248,.12) 100%);"
            ></div>
        </div>

        <div class="relative mx-auto max-w-7xl px-5 pt-48 pb-14 sm:px-6 sm:pt-52 sm:pb-20 lg:px-8 lg:pt-52 lg:pb-16">
            <div class="relative z-10 max-w-2xl">
                    <h1 class="mt-6 max-w-3xl font-heading text-4xl font-bold leading-[1.06] tracking-[-0.035em] text-emerald-950 sm:text-5xl lg:text-6xl">
                        {{ __('Meet speakers') }}<span class="hidden sm:inline"> {{ __('who are') }}</span>
                        <span class="relative inline-block text-emerald-700">
                            {{ __('trusted and knowledgeable') }}
                            <svg class="absolute -bottom-2 left-0 h-3.5 w-full text-amber-500/80" viewBox="0 0 320 18" preserveAspectRatio="none" aria-hidden="true">
                                <path d="M4 13C79 5 218 4 316 10" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" />
                            </svg>
                        </span>
                    </h1>

                    <p class="mt-6 max-w-xl text-base leading-7 text-slate-800 sm:mt-7 sm:text-lg sm:text-slate-600">
                        {{ __('Find ustaz, ustazah, and preachers across Malaysia. Learn about their work, see upcoming majlis, and continue your learning journey.') }}
                    </p>

                    <!-- Search box -->
                    @island(name: 'person-results', always: true)
                    <div class="mt-9 max-w-xl">
                        <x-ui.search-bar
                            input-id="person-search"
                            model="search"
                            :value="$search"
                            :placeholder="__('Search speaker name…')"
                            :label="__('Search speakers')"
                            :clear-label="__('Clear speaker search')"
                            :debounce="150"
                            aria-controls="person-results"
                        />
                    </div>
                    @endisland

                </div>

        </div>

    </div>

    <!-- Main Content -->
    <div class="mx-auto max-w-7xl px-5 pt-10 pb-16 sm:px-6 lg:px-8 lg:pt-12 lg:pb-20">
        @island(name: 'person-results', always: true)
            @php
                $persons = $this->persons;
                $search = $this->search;
                $personLoadingTarget = 'search,sort,title_id,language_id,state_id,upcoming_only,followed_only,toggleUpcomingOnly,toggleFollowedOnly,clearSearch,clearFilters,gotoPage,setPage,nextPage,previousPage,continueDirectory,restartDirectory';
                $submitPersonUrl = route('contributions.submit-person');
                $personTotal = $persons->total();
                $activeFilterCount = collect([$this->title_id, $this->language_id, $this->state_id])
                    ->filter(static fn (mixed $value): bool => filled($value))
                    ->count() + ($this->upcoming_only === true ? 1 : 0) + ($this->followed_only === true ? 1 : 0);
            @endphp

            <div
                id="person-results"
                class="min-h-[32rem]"
                role="region"
                aria-label="{{ __('Speaker list') }}"
                data-search-query="{{ is_string($search) ? trim($search) : '' }}"
                data-search-total="{{ $personTotal }}"
            >
                {{-- Searching indicator lives outside the dimmed content
                    region so the status itself is never dimmed. --}}
                <div
                    wire:loading.delay.short
                    wire:target="search"
                    role="status"
                    aria-live="polite"
                >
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
                    wire:target="{{ $personLoadingTarget }}"
                >
            <!-- Empty State -->
            @if($persons->isEmpty())
                <div class="flex min-h-[26rem] items-center justify-center">
                    <div class="flex max-w-md flex-col items-center text-center">
                        <div class="grid h-22 w-22 place-items-center rounded-[1.5rem] bg-white text-emerald-300 shadow-lg shadow-emerald-900/[0.06] ring-1 ring-emerald-100">
                            <svg class="h-9 w-9" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-4.35-4.35m1.35-5.4a6.75 6.75 0 1 1-13.5 0 6.75 6.75 0 0 1 13.5 0Z" />
                            </svg>
                        </div>

                        <h2 class="mt-6 font-heading text-2xl font-bold text-emerald-950">
                            @if(filled($search) && mb_strlen(trim((string) $search)) < 3)
                                {{ __('Continue typing to search') }}
                            @else
                                {{ __('No speakers found') }}
                            @endif
                        </h2>
                        <p class="mt-3 max-w-sm text-sm leading-6 text-slate-500">
                            @if(filled($search) && mb_strlen(trim((string) $search)) < 3)
                                {{ __('Type at least 3 characters to search.') }}
                            @elseif(filled($search))
                                {{ __('No profile matches ":search". Try a different spelling or the full name.', ['search' => $search]) }}
                            @elseif($this->followed_only === true)
                                {{ __('You are not following any speakers yet. Follow a speaker to see them here.') }}
                            @elseif($activeFilterCount > 0)
                                {{ __('No speakers match these filters. Try changing or clearing them.') }}
                            @else
                                {{ __('The speaker directory is empty right now. Please check back later.') }}
                            @endif
                        </p>

                        <div class="mt-8 flex flex-col items-center gap-3 sm:flex-row">
                            @if(filled($search))
                                <button
                                    type="button"
                                    wire:click="clearSearch"
                                    wire:loading.attr="disabled"
                                    class="inline-flex h-11 items-center justify-center gap-2.5 rounded-xl bg-emerald-800 px-5 text-sm font-bold text-white shadow-[0_14px_28px_-18px_rgba(6,78,59,0.70)] transition-all duration-200 hover:-translate-y-0.5 hover:bg-emerald-700 hover:shadow-[0_20px_36px_-18px_rgba(6,78,59,0.75)] focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-emerald-600/15 disabled:cursor-wait disabled:opacity-60"
                                >
                                    {{ __('View all speakers') }}
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-5-5 5 5-5 5" />
                                    </svg>
                                </button>
                            @endif

                            @if($activeFilterCount > 0)
                                <button
                                    type="button"
                                    wire:click="clearFilters"
                                    wire:loading.attr="disabled"
                                    class="inline-flex h-11 items-center justify-center gap-2.5 rounded-xl border border-emerald-200 bg-white px-5 text-sm font-bold text-emerald-700 transition-all duration-200 hover:-translate-y-0.5 hover:border-emerald-300 hover:bg-emerald-50 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-emerald-600/10 disabled:cursor-wait disabled:opacity-60"
                                >
                                    {{ __('Clear filters') }}
                                </button>
                            @endif

                            @if($activeFilterCount === 0)
                                <a
                                    href="{{ $submitPersonUrl }}"
                                    wire:navigate
                                    class="inline-flex h-11 items-center justify-center gap-2.5 rounded-xl border-2 border-emerald-200 bg-white px-5 text-sm font-bold text-emerald-700 shadow-sm transition-all duration-200 hover:-translate-y-0.5 hover:border-emerald-300 hover:bg-emerald-50 hover:shadow-md"
                                >
                                    {{ __('Suggest a speaker') }}
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14m-7-7h14" />
                                    </svg>
                                </a>
                            @endif
                        </div>
                    </div>
                </div>
            @else
                <!-- Results Header -->
                <div class="mb-8 flex flex-col items-stretch gap-5 border-b border-slate-200/70 pb-6 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h2 class="font-heading text-2xl font-bold tracking-tight text-emerald-950 sm:text-3xl">
                            @if(filled($search))
                                {{ __('Search results for ":search"', ['search' => $search]) }}
                            @else
                                {{ __('Speaker directory') }}
                            @endif
                        </h2>
                        <p id="person-results-summary" data-material="results-summary" class="mt-2 text-sm font-semibold text-slate-600" aria-live="polite">
                            {{ trans_choice(':count speaker found|:count speakers found', $personTotal, ['count' => number_format($personTotal)]) }}
                            @if($activeFilterCount > 0)
                                <span class="font-normal text-slate-400">·</span>
                                <span class="font-normal text-slate-500">{{ trans_choice(':count active filter|:count active filters', $activeFilterCount, ['count' => $activeFilterCount]) }}</span>
                            @endif
                        </p>
                    </div>

                    @unless(filled($search))
                        <div class="flex w-full flex-wrap items-end justify-between gap-3 sm:w-auto sm:flex-nowrap sm:justify-end">
                            @auth
                                <button
                                    type="button"
                                    wire:click="toggleFollowedOnly"
                                    wire:loading.attr="disabled"
                                    aria-pressed="{{ $this->followed_only === true ? 'true' : 'false' }}"
                                    aria-label="{{ __('Followed speakers only') }}"
                                    data-followed-filter
                                    class="order-1 inline-flex h-9 w-auto items-center justify-center gap-2 rounded-xl border px-3.5 text-xs font-semibold transition-all duration-150 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-emerald-600/10 disabled:cursor-wait disabled:opacity-60 sm:order-1 sm:w-auto {{ $this->followed_only === true ? 'border-emerald-700 bg-emerald-800 text-white shadow-sm' : 'border-slate-200/80 bg-white/75 text-slate-600 hover:border-emerald-200 hover:text-emerald-800' }}"
                                >
                                    <flux:icon.bookmark class="size-4 shrink-0" :variant="$this->followed_only === true ? 'solid' : 'outline'" />
                                    {{ __('Followed') }}
                                </button>
                            @endauth

                            <button
                                type="button"
                                wire:click="toggleUpcomingOnly"
                                wire:loading.attr="disabled"
                                aria-pressed="{{ $this->upcoming_only === true ? 'true' : 'false' }}"
                                aria-label="{{ __('Upcoming events only') }}"
                                class="order-3 inline-flex h-9 w-full items-center justify-center gap-2 rounded-xl border px-3.5 text-xs font-semibold transition-all duration-150 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-emerald-600/10 disabled:cursor-wait disabled:opacity-60 sm:order-2 sm:w-auto {{ $this->upcoming_only === true ? 'border-emerald-700 bg-emerald-800 text-white shadow-sm' : 'border-slate-200/80 bg-white/75 text-slate-600 hover:border-emerald-200 hover:text-emerald-800' }}"
                            >
                                <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 3.75v2.5m9-2.5v2.5M4.5 9.25h15m-13.5-5.5h11a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2h-11a2 2 0 0 1-2-2v-13a2 2 0 0 1 2-2Z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 13h.01m3.74 0H12m3.74 0h.01m-7.5 3.25h.01m3.74 0H12m3.74 0h.01" />
                                </svg>
                                {{ __('Upcoming events only') }}
                            </button>

                            <div class="order-2 ml-auto flex shrink-0 flex-col gap-1.5 sm:order-3 sm:ml-0" role="group" aria-label="{{ __('Sort directory') }}">
                                <span class="px-1 text-[11px] font-bold uppercase tracking-[0.16em] text-slate-400">{{ __('Sort') }}</span>
                                <div data-material="translucent-control" class="living-majlis-veil flex items-center gap-1 rounded-xl p-0.5">
                                    <button
                                        type="button"
                                        wire:click="$set('sort', null)"
                                        aria-pressed="{{ $sort === null ? 'true' : 'false' }}"
                                        class="rounded-lg px-3 py-1.5 text-xs font-semibold transition-all duration-150 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-emerald-600/10 {{ $sort === null ? 'bg-emerald-800 text-white' : 'text-slate-500 hover:text-slate-800' }}"
                                    >
                                        {{ __('Random') }}
                                    </button>
                                    <button
                                        type="button"
                                        wire:click="$set('sort', 'name')"
                                        aria-pressed="{{ $sort === 'name' ? 'true' : 'false' }}"
                                        class="rounded-lg px-3 py-1.5 text-xs font-semibold transition-all duration-150 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-emerald-600/10 {{ $sort === 'name' ? 'bg-emerald-800 text-white' : 'text-slate-500 hover:text-slate-800' }}"
                                    >
                                        {{ __('Name A–Z') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    @endunless
                </div>

                <!-- Person Grid -->
                <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    @foreach($persons as $person)
                        @php
                            $isFollowing = isset($this->followingCardIds[(string) $person->getKey()]);
                        @endphp
                        <article
                            wire:key="person-directory-{{ $person->id }}"
                            data-material="opaque-card"
                            class="living-majlis-card group relative flex h-full flex-col overflow-hidden rounded-[1.5rem] border border-emerald-200 transition-[border-color,background-color,box-shadow,transform] duration-300 hover:-translate-y-1.5 hover:border-amber-200 hover:bg-amber-100 hover:shadow-[0_22px_50px_-28px_rgba(217,165,20,0.40)]"
                        >
                            <a
                                href="{{ route('persons.show', $person) }}"
                                wire:navigate
                                class="flex min-h-[10rem] w-full flex-1 gap-0 after:absolute after:inset-0 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-emerald-600/15 focus-visible:ring-offset-2 sm:block sm:min-h-0"
                            >
                                <!-- Image area -->
                                <div class="relative w-28 shrink-0 overflow-hidden bg-gradient-to-br from-[#faf5e8] via-[#eff5f1] to-[#dce9e2] sm:w-full sm:aspect-[3/4]">
                                    <!-- Directory texture keeps the placeholder art grounded. -->
                                <div class="absolute inset-0 opacity-[0.15]" style="background-image: radial-gradient(circle at 1.5px 1.5px, rgba(7,91,72,.14) 1px, transparent 0); background-size: 16px 16px;"></div>
                                @php
                                    $gender = Gender::tryFrom((string) $person->getRawOriginal('gender'));
                                    $placeholderImage = $gender !== null ? $person->default_portrait_url : null;
                                    $initials = str($person->name)->explode(' ')
                                        ->reject(fn (string $word): bool => in_array(strtolower($word), ['bin', 'binti', 'ibni', 'ibn', 'binte', 'abd', 'abdul', 'abu'], true))
                                        ->take(2)
                                        ->map(fn (string $word): string => str($word)->substr(0, 1)->upper())
                                        ->implode('');
                                    $personState = $person->primaryAddress()?->state;
                                @endphp

                                @if($person->hasMedia('profile'))
                                    <img
                                        src="{{ $person->public_main_url }}"
                                        alt=""
                                        aria-hidden="true"
                                        class="relative h-full w-full object-cover object-top"
                                        width="300"
                                        height="400"
                                        loading="lazy"
                                    >
                                @else
                                    @if($placeholderImage !== null)
                                        <img
                                            src="{{ $placeholderImage }}"
                                            alt=""
                                            aria-hidden="true"
                                            data-placeholder="speaker-image"
                                            data-placeholder-variant="{{ $gender->value }}"
                                            class="relative h-full w-full object-cover object-top"
                                            width="300"
                                            height="400"
                                            loading="lazy"
                                        >
                                    @else
                                        <div
                                            data-placeholder="speaker-image"
                                            data-placeholder-variant="neutral"
                                            class="relative flex h-full w-full items-center justify-center"
                                            aria-hidden="true"
                                        >
                                            <span class="font-heading text-[clamp(1.5rem,4vw,2.75rem)] font-bold tracking-tight text-emerald-800/30">{{ $initials }}</span>
                                        </div>
                                    @endif
                                @endif

                                <!-- Gradient fade at bottom -->
                                <div class="absolute inset-x-0 bottom-0 hidden h-28 bg-gradient-to-t from-emerald-950/80 via-emerald-950/30 to-transparent sm:block"></div>

                            </div>

                            <!-- Content area -->
                            <div class="flex min-w-0 flex-1 flex-col p-4 pb-0 sm:p-5 sm:pb-0">
                                <h3 class="font-heading text-lg font-bold leading-tight tracking-[-0.02em] text-emerald-950 transition-colors duration-200 group-hover:text-emerald-700">
                                    {{ $person->formatted_name }}
                                    @if((string) $person->status === 'verified')
                                        <x-ui.verified-badge class="text-emerald-600" data-testid="verified-badge" />
                                    @endif
                                </h3>

                                @if(filled($personState))
                                    <p class="mt-2 flex items-center gap-1.5 truncate text-xs font-medium text-slate-500">
                                        <flux:icon.map-pin class="size-3.5 shrink-0 text-gold-600" />
                                        {{ $personState }}
                                    </p>
                                @endif

                            </div>
                        </a>
                            @if($person->next_event_starts_at instanceof CarbonImmutable && filled($person->next_event_slug) && filled($person->next_event_title))
                                <a
                                    data-next-event
                                    href="{{ route('events.show', ['event' => $person->next_event_slug]) }}"
                                    wire:navigate
                                    class="group/next relative z-10 mx-4 mt-0 block min-w-0 border-t border-slate-100 pb-4 pt-4 transition-colors duration-200 group-hover:border-amber-200 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-emerald-600/15 sm:mx-5 sm:mt-4"
                                >
                                    <span class="min-w-0">
                                        <span class="block text-[10px] font-bold uppercase tracking-[0.12em] text-slate-400">{{ __('Next event') }}</span>
                                        <span class="mt-1 block truncate text-[11px] font-semibold text-slate-700 transition-colors group-hover/next:font-bold group-hover/next:text-emerald-800 sm:text-xs">
                                            {{ UserDateTimeFormatter::translatedFormat($person->next_event_starts_at, 'j M') }}
                                            <span class="text-slate-300" aria-hidden="true">·</span>
                                            {{ $person->next_event_title }}
                                        </span>
                                    </span>
                                </a>
                            @endif
                            <div class="flex items-center justify-between gap-3 border-t border-slate-100 px-4 pb-4 pt-4 sm:px-5 sm:pb-5 group-hover:border-amber-200">
                                <span
                                    aria-label="{{ trans_choice(':count upcoming majlis|:count upcoming majlis', $person->events_count, ['count' => number_format($person->events_count)]) }}"
                                    class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-200"
                                >
                                    <flux:icon.calendar class="size-3.5 text-emerald-500" />
                                    {{ $person->events_count }} {{ __('Upcoming Events') }}
                                </span>
                                <x-directory-follow-button :subject-id="(string) $person->getKey()" :is-following="$isFollowing" follow-icon="speaker" />
                            </div>
                        </article>
                    @endforeach
                </div>

                <!-- Pagination -->
                @if($persons->hasPages())
                    <div id="person-pagination" class="mt-8 px-1 sm:mt-10">
                        {{ $persons->links('vendor.livewire.directory-pagination', data: ['scrollTo' => '#person-results']) }}
                    </div>
                @endif
            @endif

            <!-- Community Contribution CTA -->
            <section class="relative mt-16 sm:mt-20">
                <div data-material="opaque-cta" class="living-majlis-cta relative overflow-hidden rounded-[1.5rem] border border-emerald-800/15 px-6 py-10 text-white sm:px-8 md:px-10 md:py-11">
                    <!-- One quiet field texture keeps the dark CTA grounded. -->
                    <div class="absolute inset-0 opacity-[0.08]" style="background-image: radial-gradient(circle at 1.5px 1.5px, rgba(255,255,255,.70) 1px, transparent 0); background-size: 22px 22px;"></div>
                    <div class="absolute -bottom-16 -left-16 h-48 w-48 rounded-full bg-emerald-700/[0.15] blur-3xl"></div>

                    <div class="relative flex flex-col gap-8 lg:flex-row lg:items-center lg:justify-between">
                        <div class="flex flex-col gap-5 sm:flex-row sm:items-center sm:gap-6">
                            <span class="relative mx-auto grid h-20 w-20 shrink-0 place-items-center rounded-[1.35rem] bg-emerald-800/35 text-[#f5d98f] shadow-[0_18px_34px_-22px_rgba(0,0,0,0.9)] sm:mx-0">
                                <span class="pointer-events-none absolute inset-3 rounded-full bg-gold-300/10 blur-xl"></span>
                                <svg class="relative h-14 w-14 drop-shadow-[0_6px_8px_rgba(0,0,0,0.18)]" viewBox="0 0 64 64" fill="none" aria-hidden="true">
                                    <defs>
                                        <linearGradient id="speaker-group-gold" x1="15" y1="13" x2="49" y2="54" gradientUnits="userSpaceOnUse">
                                            <stop stop-color="#FFF0B1" />
                                            <stop offset="1" stop-color="#E8BA55" />
                                        </linearGradient>
                                    </defs>
                                    <circle cx="32" cy="17.5" r="6" fill="url(#speaker-group-gold)" />
                                    <path d="M18.5 46.5c.25-8.45 4.75-13.15 13.5-13.15s13.25 4.7 13.5 13.15c.03 1.02-.79 1.85-1.81 1.85H20.31a1.81 1.81 0 0 1-1.81-1.85Z" fill="url(#speaker-group-gold)" />
                                    <circle cx="13.5" cy="26" r="4.6" fill="#F7D98F" fill-opacity=".78" />
                                    <path d="M2.75 49.5c.24-6.52 3.77-10.2 10.55-10.2 3.99 0 6.92 1.53 8.77 4.58-.84 1.58-1.37 3.42-1.57 5.53H4.55a1.8 1.8 0 0 1-1.8-1.91Z" fill="#F7D98F" fill-opacity=".78" />
                                    <circle cx="50.5" cy="26" r="4.6" fill="#F7D98F" fill-opacity=".78" />
                                    <path d="M61.25 49.5c-.24-6.52-3.77-10.2-10.55-10.2-3.99 0-6.92 1.53-8.77 4.58.84 1.58 1.37 3.42 1.57 5.53h15.95a1.8 1.8 0 0 0 1.8-1.91Z" fill="#F7D98F" fill-opacity=".78" />
                                    <path d="M23.5 53h17" stroke="#FFF0B1" stroke-linecap="round" stroke-width="2" />
                                </svg>
                            </span>

                            <div class="max-w-2xl">
                                <p class="text-[11px] font-black uppercase tracking-[0.22em] text-gold-300">
                                    {{ __('Speaker suggestion') }}
                                </p>
                                <h2 class="mt-2 max-w-xl font-heading text-2xl font-bold leading-snug tracking-tight text-balance sm:text-3xl">
                                    {{ __('Know a speaker who is missing?') }}
                                </h2>
                                <p class="mt-3 max-w-2xl text-sm leading-6 text-emerald-100/75 sm:text-base">
                                    {{ __('Help the community find more teachers and preachers.') }}
                                </p>
                            </div>
                        </div>

                        <a
                            href="{{ $submitPersonUrl }}"
                            wire:navigate
                            class="living-majlis-cta-button group inline-flex min-h-14 w-full items-center justify-between gap-5 rounded-[1.25rem] px-5 py-3.5 text-left text-[#063b27] focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-gold-400/40 sm:w-auto sm:min-w-[18rem]"
                        >
                            <span class="relative z-10 text-sm font-bold sm:text-base">{{ __('Suggest a speaker') }}</span>
                            <svg class="relative z-10 h-5 w-5 shrink-0" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4.167 10h11.666m0 0-4.166-4.167M15.833 10l-4.166 4.167" />
                            </svg>
                        </a>
                    </div>
                </div>
            </section>
                </div>
            </div>
        @endisland

    </div>

</div>
