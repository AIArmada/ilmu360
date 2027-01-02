<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"
    dir="{{ in_array(app()->getLocale(), config('app.rtl_locales', []), true) ? 'rtl' : 'ltr' }}" class="scroll-smooth">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @php
        $decodeMeta = static fn (string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $defaultMetaDescription = __('Platform terbesar untuk mencari kuliah, ceramah, tazkirah, dan majlis ilmu di seluruh Malaysia. Cari yang berdekatan dengan anda.');
        $pageTitle = $decodeMeta(trim($__env->yieldContent('title', config('app.name'))));
        $pageDescription = $decodeMeta(trim($__env->yieldContent('meta_description', $defaultMetaDescription)));
        $defaultOgImage = asset('images/default-mosque-hero.png');
        $pageUrl = $decodeMeta(trim($__env->yieldContent('og_url', url()->current())));
        $pageOgImage = $decodeMeta(trim($__env->yieldContent('og_image', $defaultOgImage)));
        $pageOgImageAlt = $decodeMeta(trim($__env->yieldContent('og_image_alt', $pageTitle !== '' ? $pageTitle : config('app.name'))));
        $pageOgImageWidth = trim($__env->yieldContent('og_image_width', '1024'));
        $pageOgImageHeight = trim($__env->yieldContent('og_image_height', '1024'));
    @endphp
    <title>{{ $pageTitle }}</title>
    <meta name="description" content="{{ $pageDescription }}">
    <meta name="robots" content="@yield('meta_robots', 'index, follow')">
    <meta property="og:title" content="{{ $pageTitle }}">
    <meta property="og:description" content="{{ $pageDescription }}">
    <meta property="og:site_name" content="{{ config('app.name') }}">
    <meta property="og:type" content="@yield('meta_og_type', 'website')">
    <meta property="og:url" content="{{ $pageUrl }}">
    <meta property="og:image" content="{{ $pageOgImage }}">
    <meta property="og:image:secure_url" content="{{ $pageOgImage }}">
    <meta property="og:image:width" content="{{ $pageOgImageWidth }}">
    <meta property="og:image:height" content="{{ $pageOgImageHeight }}">
    <meta property="og:image:alt" content="{{ $pageOgImageAlt }}">
    <meta name="twitter:card" content="@yield('twitter_card', 'summary_large_image')">
    <meta name="twitter:title" content="{{ $pageTitle }}">
    <meta name="twitter:description" content="{{ $pageDescription }}">
    <meta name="twitter:image" content="{{ $pageOgImage }}">
    <meta name="twitter:image:alt" content="{{ $pageOgImageAlt }}">

    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('images/favicon-32x32.png') }}">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('images/favicon-16x16.png') }}">
    <link rel="icon" type="image/x-icon" href="{{ asset('images/favicon.ico') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}">

    @include('partials.font-links')

    @vite(($workspaceAssets ?? true) ? ['resources/css/workspace.css', 'resources/js/app.js', 'resources/js/workspace.js'] : ['resources/css/app.css', 'resources/js/app.js'])
    <script>
        window.addEventListener('load', () => document.body.classList.add('is-loaded'));

        (() => {
            const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;

            if (!timezone) {
                return;
            }

            document.cookie = `user_timezone=${encodeURIComponent(timezone)}; path=/; max-age=31536000; SameSite=Lax`;
        })();

        window.ilmu360 = window.ilmu360 || {};
        window.ilmu360.geolocationPermission = ({
            initiallyGranted = false,
            cookieName = 'public_geolocation_permission',
        } = {}) => ({
            geolocationPermitted: Boolean(initiallyGranted),
            geolocationPermissionCookieName: cookieName,
            init() {
                this.syncGeolocationPermission();
            },
            persistGeolocationPermission(granted) {
                document.cookie = `${this.geolocationPermissionCookieName}=${granted ? '1' : '0'}; path=/; max-age=31536000; SameSite=Lax`;
            },
            setGeolocationPermission(granted) {
                this.geolocationPermitted = Boolean(granted);
                this.persistGeolocationPermission(this.geolocationPermitted);
            },
            async syncGeolocationPermission() {
                if (!('geolocation' in navigator)) {
                    this.setGeolocationPermission(false);

                    return;
                }

                if (!navigator.permissions || typeof navigator.permissions.query !== 'function') {
                    return;
                }

                try {
                    const permissionStatus = await navigator.permissions.query({ name: 'geolocation' });
                    const applyPermission = () => this.setGeolocationPermission(permissionStatus.state === 'granted');

                    applyPermission();

                    if (typeof permissionStatus.addEventListener === 'function') {
                        permissionStatus.addEventListener('change', applyPermission);

                        return;
                    }

                    permissionStatus.onchange = applyPermission;
                } catch (error) {
                    this.setGeolocationPermission(false);
                }
            },
        });
    </script>
    @livewireStyles
    @if($workspaceAssets ?? true)
        @filamentStyles(['app'])
    @endif
    @signalsTracker(['properties' => ['surface' => 'public']])
    @stack('head')
</head>

<body
    class="saved-searches-field min-h-screen text-text-main font-sans antialiased selection:bg-emerald-500/30 selection:text-emerald-900">
    <div class="relative min-h-screen overflow-clip">
        <div class="pointer-events-none absolute inset-0 z-0">
            <div class="absolute inset-0 opacity-[0.03]"
                style="background-image: url('{{ asset('images/pattern-bg.jpg') }}'); background-size: 400px;">
            </div>
        </div>

        <div class="relative z-10 flex flex-col min-h-screen">
            @php
                $supportedLocales = config('app.supported_locales', []);
                $publicMenuLocaleKeys = config('app.public_menu_locales', ['ms', 'en', 'jv']);
                $publicMenuLocales = collect($supportedLocales)
                    ->only($publicMenuLocaleKeys)
                    ->all();
                $currentLocale = app()->getLocale();
                $authenticatedUser = auth()->user();
                $memberships = $authenticatedUser instanceof \App\Shared\Auth\AccountActor
                    ? app(\App\Features\Membership\Api\MembershipDirectory::class)
                    : null;
                $membershipAccountId = $authenticatedUser instanceof \App\Shared\Auth\AccountActor
                    ? $authenticatedUser->actorId()
                    : null;
                $membershipAccess = $memberships !== null
                    ? $memberships->hasAnyMembershipForTypes($membershipAccountId, [
                        \App\Features\Membership\Api\MemberSubjectType::Institution,
                        \App\Features\Membership\Api\MemberSubjectType::Person,
                        \App\Features\Membership\Api\MemberSubjectType::Organization,
                    ])
                    : [];
                $hasInstitutionDashboardAccess = $membershipAccess[\App\Features\Membership\Api\MemberSubjectType::Institution->value] ?? false;
                $hasPersonDashboardAccess = $membershipAccess[\App\Features\Membership\Api\MemberSubjectType::Person->value] ?? false;
                $hasOrganizationDashboardAccess = $membershipAccess[\App\Features\Membership\Api\MemberSubjectType::Organization->value] ?? false;
                $hasManagedWorkspaceAccess = $hasInstitutionDashboardAccess || $hasPersonDashboardAccess || $hasOrganizationDashboardAccess;
                $urusUrl = app(\App\Platform\Admin\UrusUrl::class);
                $urusInstitutionTenant = $urusUrl->firstForUser($authenticatedUser, \App\Features\Membership\Api\MemberSubjectType::Institution);
                $urusOrganizationTenant = $urusUrl->firstForUser($authenticatedUser, \App\Features\Membership\Api\MemberSubjectType::Organization);
                $urusDefaultTenant = $urusUrl->firstForUser($authenticatedUser);
                $urusPanelUrl = $urusUrl->rootOr($urusDefaultTenant);
                $urusInstitutionsUrl = $hasInstitutionDashboardAccess && $urusInstitutionTenant !== null
                    ? $urusUrl->resourceUrl(
                        $urusInstitutionTenant,
                        \App\Features\Institutions\EntryPoints\Filament\Urus\Resources\Institutions\InstitutionResource::class,
                        'index',
                    ) ?? $urusPanelUrl
                    : $urusPanelUrl;
                $urusOrganizationsUrl = $hasOrganizationDashboardAccess && $urusOrganizationTenant !== null
                    ? $urusUrl->resourceUrl(
                        $urusOrganizationTenant,
                        \App\Features\Organizations\EntryPoints\Filament\Urus\Resources\Organizations\OrganizationResource::class,
                        'index',
                    ) ?? $urusPanelUrl
                    : $urusPanelUrl;
                $authenticatedUserAvatarUrl = $authenticatedUser !== null
                    ? app(\App\Features\Identity\Api\SocialAccounts::class)->avatarUrl((string) $authenticatedUser->getKey())
                    : null;
                $dashboardMenuLabel = __('My Dashboard');
                $homeMenuHeading = __('Home');
                $workspaceMenuHeading = __('Workspaces');
                $accountMenuHeading = __('Account');
                $contributionsMenuLabel = __('Sumbangan');
                $settingsMenuLabel = __('Settings');
                $institutionDashboardMenuLabel = __('Manage Institution');
                $organizationDashboardMenuLabel = __('Organizations');
                $eventsNavActive = request()->routeIs('events.*');
                $institutionsNavActive = request()->routeIs('institutions.*');
                $personsNavActive = request()->routeIs('persons.*');
                $useHomeHeader = request()->routeIs('home');
                $useDashboardHeader = request()->routeIs('dashboard');
                $useHeroOverlayHeader = request()->routeIs('events.index', 'events.show', 'events.occurrence', 'events.session', 'persons.index', 'persons.show', 'institutions.index', 'institutions.show', 'references.index', 'references.show', 'submit-event.create', 'about', 'privacy', 'terms', 'contact', 'app-feedback.*', 'account-settings');
                $showHeaderOrnaments = ! $useHomeHeader;
                $useOverlayHeader = $useHomeHeader || $useHeroOverlayHeader;
                $currentLocaleLabel = str_starts_with($currentLocale, 'ms')
                    ? 'BM'
                    : ($publicMenuLocales[$currentLocale] ?? $supportedLocales[$currentLocale] ?? strtoupper($currentLocale));
                $headerClass = $useOverlayHeader
                    ? 'absolute inset-x-0 top-0 z-50 w-full transition-all'
                    : 'sticky top-0 z-50 w-full '.($useDashboardHeader ? 'bg-[#f7f3ea]' : 'bg-transparent').' transition-all';
                $headerMenuBackgroundClass = $useDashboardHeader ? 'bg-[#f7f3ea]' : 'bg-[#fffdf8]/90';
                $mobileMenuBackgroundClass = $useDashboardHeader ? 'bg-[#f7f3ea]' : 'bg-[#fffdf8]/95';
                $navClass = $useHomeHeader
                    ? 'relative mx-auto flex h-20 w-full max-w-[120rem] items-center gap-3 px-5 sm:px-8 lg:gap-5 lg:px-14 xl:px-16'
                    : 'relative mx-auto mt-4 flex h-20 w-[calc(100%_-_1rem)] max-w-[120rem] items-center gap-3 rounded-[2rem] border border-[#eadfca]/90 '.$headerMenuBackgroundClass.' px-5 shadow-[0_24px_55px_-30px_rgba(63,71,47,0.48)] backdrop-blur-xl sm:mt-6 sm:w-[calc(100%_-_3rem)] sm:px-8 lg:mt-8 lg:w-[94%] lg:gap-4 lg:px-8 xl:gap-6 xl:px-24';
                $logoClass = $useHomeHeader
                    ? 'h-12 w-auto drop-shadow-[0_2px_10px_rgba(0,0,0,0.35)]'
                    : 'h-12 w-auto';
                $desktopMenuClass = $useHomeHeader
                    ? 'hidden flex-1 items-center justify-center gap-6 text-sm font-medium text-white lg:flex lg:gap-10'
                    : 'hidden flex-1 items-center justify-center gap-7 text-sm font-medium lg:flex lg:gap-10';
                $eventsNavClass = $useHomeHeader
                    ? 'relative flex h-12 items-center px-2 text-sm font-medium text-white/90 transition-colors after:absolute after:bottom-1 after:left-1/2 after:h-1 after:-translate-x-1/2 after:rounded-full after:bg-[#e3b537] after:transition-all after:w-0 hover:text-white hover:after:w-9'
                    : 'relative flex h-12 items-center px-2 text-sm font-medium transition-colors after:absolute after:bottom-1 after:left-1/2 after:h-1 after:-translate-x-1/2 after:rounded-full after:bg-[#e3b537] after:transition-all '.($eventsNavActive ? 'text-[#005b3d] after:w-9' : 'text-[#37495a] after:w-0 hover:text-[#005b3d] hover:after:w-9');
                $institutionsNavClass = $useHomeHeader
                    ? 'relative flex h-12 items-center px-2 text-sm font-medium text-white/90 transition-colors after:absolute after:bottom-1 after:left-1/2 after:h-1 after:-translate-x-1/2 after:rounded-full after:bg-[#e3b537] after:transition-all after:w-0 hover:text-white hover:after:w-9'
                    : 'relative flex h-12 items-center px-2 text-sm font-medium transition-colors after:absolute after:bottom-1 after:left-1/2 after:h-1 after:-translate-x-1/2 after:rounded-full after:bg-[#e3b537] after:transition-all '.($institutionsNavActive ? 'text-[#005b3d] after:w-9' : 'text-[#37495a] after:w-0 hover:text-[#005b3d] hover:after:w-9');
                $personsNavClass = $useHomeHeader
                    ? 'relative flex h-12 items-center px-2 text-sm font-medium text-white/90 transition-colors after:absolute after:bottom-1 after:left-1/2 after:h-1 after:-translate-x-1/2 after:rounded-full after:bg-[#e3b537] after:transition-all after:w-0 hover:text-white hover:after:w-9'
                    : 'relative flex h-12 items-center px-2 text-sm font-medium transition-colors after:absolute after:bottom-1 after:left-1/2 after:h-1 after:-translate-x-1/2 after:rounded-full after:bg-[#e3b537] after:transition-all '.($personsNavActive ? 'text-[#005b3d] after:w-9' : 'text-[#37495a] after:w-0 hover:text-[#005b3d] hover:after:w-9');
                $languageButtonClass = $useHomeHeader
                    ? 'living-majlis-header-button living-majlis-header-button--glass flex items-center gap-2 whitespace-nowrap rounded-full px-3 py-1.5 text-xs font-semibold tracking-wider text-white transition-all'
                    : 'flex items-center gap-2 whitespace-nowrap rounded-full border border-[#dbe1dc] bg-white/50 px-3 py-1.5 text-xs font-semibold tracking-wider text-[#2d4b4c] transition-all group-hover:border-[#006044] group-hover:bg-[#006044] group-hover:text-white group-hover:shadow-[0_6px_16px_-8px_rgba(0,96,68,0.7)]';
                $addButtonClass = 'living-majlis-header-button living-majlis-header-button--gold hidden items-center justify-center gap-2 whitespace-nowrap rounded-full px-4 py-2 text-sm font-semibold sm:inline-flex';
                $guestLoginClass = 'living-majlis-header-button living-majlis-header-button--blue hidden items-center gap-2 whitespace-nowrap rounded-full px-4 py-2 text-sm font-semibold lg:inline-flex';
                $guestRegisterClass = $useHomeHeader
                    ? 'living-majlis-header-button inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-full bg-[#0e8a63] px-5 py-2 text-sm font-semibold text-white shadow-lg shadow-black/20 transition-all hover:bg-[#13a574]'
                    : 'living-majlis-header-button living-majlis-header-button--emerald inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-full px-5 py-2 text-sm font-semibold';
                $mobileMenuClass = $useHomeHeader
                    ? 'mt-2 mx-4 rounded-3xl border border-white/15 bg-[linear-gradient(340deg,#0d3f82_0%,#0a3a63_38%,#075044_72%,#053b2f_100%)] text-white shadow-[inset_0_1px_0_rgba(255,255,255,0.12),0_24px_60px_-24px_rgba(2,12,35,0.75)] backdrop-blur-md lg:hidden'
                    : 'mt-2 mx-4 rounded-3xl border border-[#eadfca] '.$mobileMenuBackgroundClass.' text-[#2d4b4c] shadow-[0_24px_60px_-30px_rgba(63,71,47,0.45)] backdrop-blur-md lg:hidden';
                $mobileMenuToggleClass = $useHomeHeader
                    ? 'border-white/25 bg-white/10 text-white hover:border-white/40 hover:bg-white/20'
                    : 'border-[#dbe1dc] bg-white/70 text-[#2d4b4c] hover:border-[#006044] hover:text-[#006044]';
                $mobileMenuLinkClass = $useHomeHeader
                    ? 'text-white hover:bg-white/10'
                    : 'text-[#2d4b4c] hover:bg-[#f3eee2] hover:text-[#005b3d]';
                $mobileMenuIconClass = $useHomeHeader
                    ? 'border-white/10 bg-white/10 text-white/80 group-hover:border-white/20 group-hover:bg-white/15 group-hover:text-white'
                    : 'border-[#e5dccb] bg-white text-[#55706c] group-hover:text-[#005b3d]';
                $mobileMenuRowClass = $useHomeHeader
                    ? 'text-white/85 hover:bg-white/10 hover:text-white'
                    : 'text-slate-700 hover:bg-slate-50 hover:text-[#005b3d]';
                $mobileMenuDividerClass = $useHomeHeader ? 'border-white/15' : 'border-[#e5dccb]';
                $mobileMenuSectionLabelClass = $useHomeHeader ? 'text-white/50' : 'text-slate-400';
                $mobileMenuLoginClass = 'living-majlis-header-button living-majlis-header-button--blue flex min-h-11 items-center justify-center rounded-xl px-4 text-sm font-semibold';
                $mobileMenuDangerClass = $useHomeHeader
                    ? 'border border-red-300/40 text-red-200 hover:bg-red-500/15'
                    : 'border border-red-200 text-red-600 hover:bg-red-50';
                $mobileMenuStrongTextClass = $useHomeHeader
                    ? 'text-white'
                    : 'text-slate-900';
                $mobileMenuMutedTextClass = $useHomeHeader
                    ? 'text-white/70'
                    : 'text-slate-500';
                $languagePillClass = 'inline-flex min-h-9 items-center rounded-full border px-3 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#e3b537]';
            @endphp

            <header
                class="jp-shell-header {{ $headerClass }}"
                x-data="{ mobileMenuOpen: false }"
                x-on:notification-bell-opened.window="mobileMenuOpen = false">
                <nav class="{{ $navClass }}">
                    @if($showHeaderOrnaments)
                        <span aria-hidden="true" class="pointer-events-none absolute left-0 top-1/2 hidden -translate-y-1/2 opacity-70 lg:block">
                        <svg class="h-10 w-10 text-[#cda54a]" viewBox="0 0 56 56" fill="none">
                            <g stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M1 28h10M45 28h10" stroke-width="0.8" opacity=".5" />
                                <path d="M8 18c5-6 12-9 20-9s15 3 20 9M8 38c5 6 12 9 20 9s15-3 20-9" stroke-width="0.8" opacity=".42" />
                                <path d="m28 10 4 13 13-5-10 10 10 10-13-5-4 13-4-13-13 5 10-10-10-10 13 5 4-13Z" fill="currentColor" fill-opacity=".035" stroke-width="1" opacity=".82" />
                                <path d="M28 16c2 5 5 8 10 12-5 4-8 7-10 12-2-5-5-8-10-12 5-4 8-7 10-12Z" stroke-width="0.8" opacity=".72" />
                                <path d="M28 19v18M19 28h18" stroke-width="0.65" opacity=".4" />
                                <circle cx="28" cy="28" r="1.7" fill="currentColor" fill-opacity=".35" stroke="none" />
                            </g>
                        </svg>
                        </span>
                        <span aria-hidden="true" class="pointer-events-none absolute right-0 top-1/2 hidden -translate-y-1/2 opacity-70 lg:block">
                        <svg class="h-10 w-10 text-[#cda54a]" viewBox="0 0 56 56" fill="none">
                            <g stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M1 28h10M45 28h10" stroke-width="0.8" opacity=".5" />
                                <path d="M8 18c5-6 12-9 20-9s15 3 20 9M8 38c5 6 12 9 20 9s15-3 20-9" stroke-width="0.8" opacity=".42" />
                                <path d="m28 10 4 13 13-5-10 10 10 10-13-5-4 13-4-13-13 5 10-10-10-10 13 5 4-13Z" fill="currentColor" fill-opacity=".035" stroke-width="1" opacity=".82" />
                                <path d="M28 16c2 5 5 8 10 12-5 4-8 7-10 12-2-5-5-8-10-12 5-4 8-7 10-12Z" stroke-width="0.8" opacity=".72" />
                                <path d="M28 19v18M19 28h18" stroke-width="0.65" opacity=".4" />
                                <circle cx="28" cy="28" r="1.7" fill="currentColor" fill-opacity=".35" stroke="none" />
                            </g>
                        </svg>
                        </span>
                    @endif

                    <a href="{{ route('home') }}" wire:navigate class="flex shrink-0 items-center">
                        <picture class="flex shrink-0 items-center">
                            <source srcset="{{ asset($useHomeHeader ? 'images/logo-ilmu360-footer.webp' : 'images/logo-ilmu360.webp') }}" type="image/webp">
                            <img src="{{ asset($useHomeHeader ? 'images/logo-ilmu360-footer.png' : 'images/logo-ilmu360.png') }}" alt="{{ config('app.name') }}" width="{{ $useHomeHeader ? 2167 : 2172 }}" height="{{ $useHomeHeader ? 726 : 724 }}"
                                class="{{ $logoClass }}" decoding="async">
                        </picture>
                    </a>

                    <div class="{{ $desktopMenuClass }}">
                        <a href="{{ route('events.index') }}" wire:navigate
                            class="{{ $eventsNavClass }}">{{ __('Events') }}</a>
                        <a href="{{ route('institutions.index') }}" wire:navigate
                            class="{{ $institutionsNavClass }}">{{ __('Institutions') }}</a>
                        <a href="{{ route('persons.index') }}" wire:navigate
                            class="{{ $personsNavClass }}">{{ __('Speakers') }}</a>
                    </div>

                    <div class="ml-auto flex items-center gap-3">
                        <div class="relative group z-50 hidden sm:block" data-language-switcher-case="title">
                            <button
                                data-language-switcher-trigger="desktop"
                                aria-label="{{ __('Language') }}"
                                class="{{ $languageButtonClass }}">
                                    <svg class="relative z-10 h-4 w-4 {{ $useHomeHeader ? 'text-white' : 'text-[#087f4f] group-hover:text-white' }} transition-colors" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                    <circle cx="12" cy="12" r="9" stroke-width="1.8" />
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 12h18M12 3c2.2 2.4 3.3 5.4 3.3 9S14.2 18.6 12 21c-2.2-2.4-3.3-5.4-3.3-9S9.8 5.4 12 3Z" />
                                </svg>
                                <span class="relative z-10">{{ $currentLocaleLabel }}</span>
                                <svg class="relative z-10 h-3 w-3 {{ $useHomeHeader ? 'text-white/70 group-hover:text-white' : 'text-[#55706c] group-hover:text-white' }} transition-colors" fill="none"
                                    viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M19 9l-7 7-7-7" />
                                </svg>
                            </button>
                            <div
                                class="absolute right-0 top-full mt-2 w-32 origin-top-right scale-95 opacity-0 invisible group-hover:scale-100 group-hover:opacity-100 group-hover:visible transition-all duration-200 rounded-xl border border-slate-100 bg-white p-1.5 shadow-xl shadow-slate-200/50">
                                @foreach ($publicMenuLocales as $locale => $label)
                                    <a href="{{ route('locale.switch', $locale) }}"
                                        data-language-switcher-option="{{ $locale }}"
                                        @if($locale === $currentLocale) aria-current="true" @endif
                                        class="flex items-center justify-between gap-2 rounded-lg px-3 py-2 text-xs font-semibold tracking-wider transition-colors {{ $locale === $currentLocale ? 'bg-[#006044] text-white shadow-[0_4px_10px_-4px_rgba(0,96,68,0.7)]' : 'text-slate-500 hover:bg-amber-100 hover:text-[#7e530f] hover:shadow-sm' }}">
                                        {{ $label }}
                                        @if($locale === $currentLocale)
                                            <svg class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7" />
                                            </svg>
                                        @endif
                                    </a>
                                @endforeach
                            </div>
                        </div>

                        <a href="{{ route('submit-event.create') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                            data-signal-event="submission.event_start_clicked"
                            data-signal-category="submission"
                            data-signal-component="site_header"
                            data-signal-control="add_event"
                            class="{{ $addButtonClass }}">
                            <svg class="relative z-10 h-4 w-4 rounded-full bg-[#087f4f] p-0.5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-width="2.5" d="M12 6v12M6 12h12" />
                            </svg>
                            <span class="relative z-10">{{ __('Majlis') }}</span>
                        </a>

                        <span class="hidden h-8 w-px bg-[#dfd7c7] sm:block" aria-hidden="true"></span>

                        @auth
                            <div class="order-2 lg:order-none">
                                @livewire(\App\Features\Communications\EntryPoints\Livewire\NotificationBell::class, ['variant' => $useHomeHeader ? 'glass' : 'light'])
                            </div>

                            <div class="relative group z-50 order-1 hidden sm:block lg:order-none">
                                <button
                                    type="button"
                                    aria-label="{{ $authenticatedUser->name }}"
                                    aria-haspopup="true"
                                    class="relative flex h-10 w-10 items-center justify-center overflow-hidden rounded-full border border-[#198663] bg-emerald-100 text-sm font-bold uppercase text-emerald-700 transition-all hover:border-[#0f6f52] hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#198663]/60">
                                    @if ($authenticatedUserAvatarUrl)
                                        <img src="{{ $authenticatedUserAvatarUrl }}"
                                            alt=""
                                            width="40" height="40"
                                            referrerpolicy="no-referrer"
                                            class="h-full w-full object-cover">
                                    @else
                                        {{ substr($authenticatedUser->name, 0, 1) }}
                                    @endif
                                </button>
                                <div
                                    class="absolute right-0 top-full mt-2 w-56 origin-top-right scale-95 opacity-0 invisible group-hover:scale-100 group-hover:opacity-100 group-hover:visible transition-all duration-200 rounded-xl border border-slate-100 bg-white p-1.5 shadow-xl shadow-slate-200/50">
                                    <div class="px-3 py-2 border-b border-slate-50 mb-1">
                                        <p class="text-xs text-slate-500">{{ __('Signed in as') }}</p>
                                        <p class="text-sm font-bold text-slate-900 truncate">{{ auth()->user()->email }}</p>
                                    </div>
                                    <div class="border-b border-slate-50 pb-1">
                                        <p class="px-3 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-400">{{ $homeMenuHeading }}</p>
                                        <a href="{{ route('dashboard') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                            class="block rounded-lg px-3 py-2 text-sm text-slate-700 transition-colors hover:bg-slate-50">
                                            {{ $dashboardMenuLabel }}
                                        </a>
                                        <a href="{{ route('dakwah') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                            class="block rounded-lg px-3 py-2 text-sm text-slate-700 transition-colors hover:bg-slate-50">
                                            {{ __('Dakwah') }}
                                        </a>
                                    </div>
                                    <div class="border-b border-slate-50 py-1">
                                        <p class="px-3 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-400">{{ $workspaceMenuHeading }}</p>
                                        <a href="{{ route('contributions.index') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                            class="block rounded-lg px-3 py-2 text-sm text-slate-700 transition-colors hover:bg-slate-50">
                                            {{ $contributionsMenuLabel }}
                                        </a>
                                        @if($hasInstitutionDashboardAccess)
                                            <a href="{{ $urusInstitutionsUrl }}"
                                                class="block rounded-lg px-3 py-2 text-sm text-slate-700 transition-colors hover:bg-slate-50">
                                                {{ $institutionDashboardMenuLabel }}
                                            </a>
                                        @endif
                                        @if($hasOrganizationDashboardAccess)
                                            <a href="{{ $urusOrganizationsUrl }}"
                                                class="block rounded-lg px-3 py-2 text-sm text-slate-700 transition-colors hover:bg-slate-50">
                                                {{ $organizationDashboardMenuLabel }}
                                            </a>
                                        @endif
                                        @if($hasManagedWorkspaceAccess && ! $hasOrganizationDashboardAccess)
                                            <a href="{{ $urusPanelUrl }}"
                                                class="block rounded-lg px-3 py-2 text-sm text-slate-700 transition-colors hover:bg-slate-50">
                                                {{ __('Manage Workspaces') }}
                                            </a>
                                        @endif
                                    </div>
                                    <div class="pt-1">
                                        <p class="px-3 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-400">{{ $accountMenuHeading }}</p>
                                        <a href="{{ route('account-settings') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                            class="block rounded-lg px-3 py-2 text-sm text-slate-700 transition-colors hover:bg-slate-50">
                                            {{ $settingsMenuLabel }}
                                        </a>
                                        <a href="{{ route('app-feedback.index', ['dari' => request()->path()]) }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                            class="block rounded-lg px-3 py-2 text-sm text-slate-700 transition-colors hover:bg-slate-50">
                                            {{ __('app-feedback.title') }}
                                        </a>
                                        <form method="POST" action="{{ route('logout') }}">
                                            @csrf
                                            <button type="submit"
                                                class="w-full text-left rounded-lg px-3 py-2 text-sm text-red-600 transition-colors hover:bg-red-50">
                                                {{ __('Log Out') }}
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        @else
                            <div class="flex items-center gap-2 hidden sm:flex">
                                <a href="{{ \App\Shared\Auth\IntendedRedirect::loginUrl(request()->fullUrl()) }}" wire:navigate
                                    class="{{ $guestLoginClass }}">
                                    <svg class="relative z-10 h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 20v-1.5a4.5 4.5 0 0 0-4.5-4.5h-3A4.5 4.5 0 0 0 4 18.5V20M10 10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm8-4v6m3-3h-6" />
                                    </svg>
                                    <span class="relative z-10">{{ __('Log In') }}</span>
                                </a>
                                <a href="{{ \App\Shared\Auth\IntendedRedirect::registerUrl(request()->fullUrl()) }}" wire:navigate
                                    class="{{ $guestRegisterClass }}">
                                    <span class="relative z-10">{{ __('Sign Up') }}</span>
                                    <svg class="relative z-10 h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 12h14m-6-6 6 6-6 6" />
                                    </svg>
                                </a>
                            </div>
                        @endauth

                        <button type="button"
                            @click="mobileMenuOpen = !mobileMenuOpen; if (mobileMenuOpen) { $dispatch('notification-bell-close') }"
                            :aria-expanded="mobileMenuOpen"
                            aria-controls="mobile-menu"
                            aria-label="{{ __('Menu') }}"
                            class="order-3 flex h-11 w-11 items-center justify-center rounded-full border transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#e3b537] lg:hidden {{ $mobileMenuToggleClass }}">
                            <span class="relative block h-5 w-5" aria-hidden="true">
                                <svg x-show="!mobileMenuOpen" x-transition.opacity.duration.150ms
                                    class="absolute inset-0 h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M4 7h16M4 12h16M4 17h16" />
                                </svg>
                                <svg x-show="mobileMenuOpen" x-cloak x-transition.opacity.duration.150ms
                                    class="absolute inset-0 h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </span>
                        </button>
                    </div>
                </nav>

                <div id="mobile-menu" x-show="mobileMenuOpen" x-collapse x-cloak class="{{ $mobileMenuClass }}">
                    <nav aria-label="{{ __('Mobile navigation') }}" class="p-3">
                        <div class="flex flex-col gap-0.5">
                            <a href="{{ route('events.index') }}" wire:navigate
                                class="group flex min-h-11 items-center gap-3 rounded-xl px-3 text-base font-semibold transition-colors {{ $mobileMenuLinkClass }}">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border transition-colors {{ $mobileMenuIconClass }}" aria-hidden="true">
                                    <x-heroicon-o-calendar-days class="h-5 w-5" />
                                </span>
                                {{ __('Events') }}
                            </a>
                            <a href="{{ route('institutions.index') }}" wire:navigate
                                class="group flex min-h-11 items-center gap-3 rounded-xl px-3 text-base font-semibold transition-colors {{ $mobileMenuLinkClass }}">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border transition-colors {{ $mobileMenuIconClass }}" aria-hidden="true">
                                    <x-heroicon-o-building-office-2 class="h-5 w-5" />
                                </span>
                                {{ __('Institutions') }}
                            </a>
                            <a href="{{ route('persons.index') }}" wire:navigate
                                class="group flex min-h-11 items-center gap-3 rounded-xl px-3 text-base font-semibold transition-colors {{ $mobileMenuLinkClass }}">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border transition-colors {{ $mobileMenuIconClass }}" aria-hidden="true">
                                    <x-heroicon-o-user class="h-5 w-5" />
                                </span>
                                {{ __('Speakers') }}
                            </a>
                        </div>
                        <div class="mt-3 flex flex-col gap-3 border-t pt-3 {{ $mobileMenuDividerClass }}">
                            <a href="{{ route('submit-event.create') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                data-signal-event="submission.event_start_clicked"
                                data-signal-category="submission"
                                data-signal-component="site_header"
                                data-signal-control="add_event"
                                class="living-majlis-header-button living-majlis-header-button--gold flex min-h-12 w-full items-center justify-center rounded-xl px-4 text-sm font-semibold">
                                <svg class="relative z-10 mr-2 h-4 w-4 rounded-full bg-[#087f4f] p-0.5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-width="2.5" d="M12 6v12M6 12h12" />
                                </svg>
                                <span class="relative z-10">{{ __('Majlis') }}</span>
                            </a>
                            @guest
                                <div class="grid grid-cols-2 gap-3">
                                    <a href="{{ \App\Shared\Auth\IntendedRedirect::loginUrl(request()->fullUrl()) }}" wire:navigate
                                        class="{{ $mobileMenuLoginClass }}">
                                        {{ __('Log In') }}
                                    </a>
                                    <a href="{{ \App\Shared\Auth\IntendedRedirect::registerUrl(request()->fullUrl()) }}" wire:navigate
                                        class="living-majlis-header-button living-majlis-header-button--emerald flex min-h-11 items-center justify-center rounded-xl px-4 text-sm font-semibold">
                                        <span class="relative z-10">{{ __('Sign Up') }}</span>
                                    </a>
                                </div>
                            @else
                                <div class="flex items-center gap-3 py-1">
                                    <div
                                        class="flex h-10 w-10 items-center justify-center overflow-hidden rounded-full bg-emerald-100 font-bold uppercase text-emerald-700">
                                        @if ($authenticatedUserAvatarUrl)
                                            <img src="{{ $authenticatedUserAvatarUrl }}"
                                                alt=""
                                                width="40" height="40"
                                                loading="lazy"
                                                referrerpolicy="no-referrer"
                                                class="h-full w-full object-cover">
                                        @else
                                            {{ substr(auth()->user()->name, 0, 1) }}
                                        @endif
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm font-bold truncate {{ $mobileMenuStrongTextClass }}">{{ auth()->user()->name }}</p>
                                        <p class="text-xs truncate {{ $mobileMenuMutedTextClass }}">{{ auth()->user()->email }}</p>
                                    </div>
                                </div>
                                <div class="space-y-1 border-t pt-3 {{ $mobileMenuDividerClass }}">
                                    <p class="px-3 pb-1 text-[11px] font-semibold uppercase tracking-[0.18em] {{ $mobileMenuSectionLabelClass }}">{{ $homeMenuHeading }}</p>
                                    <a href="{{ route('dashboard') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                        class="flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold transition-colors {{ $mobileMenuRowClass }}">
                                        {{ $dashboardMenuLabel }}
                                    </a>
                                    <a href="{{ route('dakwah') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                        class="flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold transition-colors {{ $mobileMenuRowClass }}">
                                        {{ __('Dakwah') }}
                                    </a>
                                </div>
                                <div class="space-y-1 border-t pt-3 {{ $mobileMenuDividerClass }}">
                                    <p class="px-3 pb-1 text-[11px] font-semibold uppercase tracking-[0.18em] {{ $mobileMenuSectionLabelClass }}">{{ $workspaceMenuHeading }}</p>
                                    <a href="{{ route('contributions.index') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                        class="flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold transition-colors {{ $mobileMenuRowClass }}">
                                        {{ $contributionsMenuLabel }}
                                    </a>
                                    @if($hasInstitutionDashboardAccess)
                                        <a href="{{ $urusInstitutionsUrl }}"
                                            class="flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold transition-colors {{ $mobileMenuRowClass }}">
                                            {{ $institutionDashboardMenuLabel }}
                                        </a>
                                    @endif
                                    @if($hasOrganizationDashboardAccess)
                                        <a href="{{ $urusOrganizationsUrl }}"
                                            class="flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold transition-colors {{ $mobileMenuRowClass }}">
                                            {{ $organizationDashboardMenuLabel }}
                                        </a>
                                    @endif
                                    @if($hasManagedWorkspaceAccess && ! $hasOrganizationDashboardAccess)
                                        <a href="{{ $urusPanelUrl }}"
                                            class="flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold transition-colors {{ $mobileMenuRowClass }}">
                                            {{ __('Manage Workspaces') }}
                                        </a>
                                    @endif
                                </div>
                                <div class="space-y-1 border-t pt-3 {{ $mobileMenuDividerClass }}">
                                    <p class="px-3 pb-1 text-[11px] font-semibold uppercase tracking-[0.18em] {{ $mobileMenuSectionLabelClass }}">{{ $accountMenuHeading }}</p>
                                    <a href="{{ route('account-settings') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                        class="flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold transition-colors {{ $mobileMenuRowClass }}">
                                        {{ $settingsMenuLabel }}
                                    </a>
                                    <a href="{{ route('app-feedback.index', ['dari' => request()->path()]) }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                        class="flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold transition-colors {{ $mobileMenuRowClass }}">
                                        {{ __('app-feedback.title') }}
                                    </a>
                                    <form method="POST" action="{{ route('logout') }}">
                                        @csrf
                                        <button type="submit"
                                            class="flex min-h-11 w-full items-center rounded-xl px-3 text-sm font-semibold transition-colors {{ $mobileMenuDangerClass }}">
                                            {{ __('Log Out') }}
                                        </button>
                                    </form>
                                </div>
                            @endguest
                        </div>
                        <div class="mt-3 border-t pt-3 {{ $mobileMenuDividerClass }}" data-language-switcher-case="title">
                            <p class="mb-2 px-3 text-[11px] font-semibold uppercase tracking-[0.18em] {{ $mobileMenuSectionLabelClass }}">
                                {{ __('Language') }}
                            </p>
                            <div class="flex flex-wrap gap-2 px-3">
                                @foreach ($publicMenuLocales as $locale => $label)
                                    @php
                                        $languagePillVariantClass = $useHomeHeader
                                            ? ($locale === $currentLocale ? 'border-sky-300/60 bg-sky-400/20 text-sky-100' : 'border-white/25 text-white/80 hover:bg-white/10')
                                            : ($locale === $currentLocale ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-[#e5dccb] text-slate-600 hover:border-[#006044] hover:text-[#006044]');
                                    @endphp
                                    <a href="{{ route('locale.switch', $locale) }}"
                                        data-language-switcher-option="{{ $locale }}"
                                        class="{{ $languagePillClass }} {{ $languagePillVariantClass }}">
                                        {{ $label }}
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    </nav>
                </div>
            </header>

            <main class="flex-grow">
                {{ $slot ?? '' }}
                @yield('content')
            </main>

            <div data-toast-root class="hidden" aria-hidden="true"></div>

            @if($workspaceAssets ?? true)
                @livewire('notifications')
            @endif

            {{-- Tag invocation: @include renders Blaze-compiled components empty. --}}
            <x-ui.toast-stack />

            <footer class="jp-shell-footer living-majlis-footer relative mt-20 overflow-hidden text-emerald-50">
                <div class="living-majlis-footer-scene pointer-events-none absolute inset-0">
                    <picture>
                        <source media="(max-width: 639px)" srcset="{{ asset('images/footer-courtyard-v14-mobile.webp') }}" type="image/webp">
                        <source media="(max-width: 1023px)" srcset="{{ asset('images/footer-courtyard-v14-tablet.webp') }}" type="image/webp">
                        <source srcset="{{ asset('images/footer-courtyard-v14-desktop.webp') }}" type="image/webp">
                        <source media="(max-width: 639px)" srcset="{{ asset('images/footer-courtyard-v14-mobile.png') }}">
                        <source media="(max-width: 1023px)" srcset="{{ asset('images/footer-courtyard-v14-tablet.png') }}">
                        <img src="{{ asset('images/footer-courtyard-v14-desktop.png') }}" alt="" aria-hidden="true" loading="lazy" decoding="async" class="living-majlis-footer-art">
                    </picture>
                </div>
                <div class="living-majlis-footer-content relative z-10 mx-auto flex flex-col">
                    <div class="living-majlis-footer-grid grid">
                        <div>
                            <a href="{{ route('home') }}" wire:navigate aria-label="{{ config('app.name') }}"
                                class="inline-flex items-start rounded-sm transition-opacity duration-200 hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">
                                <picture>
                                    <source srcset="{{ asset('images/logo-ilmu360-footer.webp') }}" type="image/webp">
                                    <img
                                        src="{{ asset('images/logo-ilmu360-footer.png') }}"
                                        alt="{{ config('app.name') }}"
                                        width="2167"
                                        height="726"
                                        class="living-majlis-footer-logo w-auto drop-shadow-sm"
                                        loading="lazy"
                                        decoding="async"
                                    >
                                </picture>
                                <span class="mt-0.5 text-sm font-semibold text-gold-300" aria-hidden="true">™</span>
                            </a>
                            <div class="living-majlis-footer-socials flex items-center">
                                <a href="https://x.com/ilmu360" target="_blank" rel="noopener noreferrer" aria-label="X"
                                    class="living-majlis-footer-social flex items-center justify-center rounded-full border transition-colors duration-200 hover:border-gold-300 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">
                                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                        <path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817-5.966 6.817H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231 5.451-6.231Zm-1.161 17.52h1.833L7.084 4.126H5.117l11.966 15.644Z" />
                                    </svg>
                                </a>
                                <a href="https://www.facebook.com/ilmu360" target="_blank" rel="noopener noreferrer" aria-label="Facebook"
                                    class="living-majlis-footer-social flex items-center justify-center rounded-full border transition-colors duration-200 hover:border-gold-300 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">
                                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                        <path d="M9.101 23.691v-7.98H6.627v-3.667h2.474v-1.58c0-4.085 1.848-5.978 5.858-5.978.401 0 .955.042 1.468.103a8.68 8.68 0 0 1 1.141.195v3.325a8.623 8.623 0 0 0-.653-.036 26.805 26.805 0 0 0-.733-.009c-.707 0-1.259.096-1.675.309a1.686 1.686 0 0 0-.679.622c-.258.42-.374.995-.374 1.752v1.297h3.919l-.386 2.103-.287 1.564h-3.246v8.245C19.396 23.238 24 18.179 24 12.044c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.628 3.874 10.35 9.101 11.647Z" />
                                    </svg>
                                </a>
                                <a href="https://www.instagram.com/ilmu.360" target="_blank" rel="noopener noreferrer" aria-label="Instagram"
                                    class="living-majlis-footer-social flex items-center justify-center rounded-full border transition-colors duration-200 hover:border-gold-300 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">
                                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                        <path d="M12 0C8.74 0 8.333.015 7.053.072 5.775.132 4.905.333 4.14.63c-.789.306-1.459.717-2.126 1.384S.935 3.35.63 4.14C.333 4.905.131 5.775.072 7.053.012 8.333 0 8.74 0 12s.015 3.667.072 4.947c.06 1.277.261 2.148.558 2.913.306.788.717 1.459 1.384 2.126.667.666 1.336 1.079 2.126 1.384.766.296 1.636.499 2.913.558C8.333 23.988 8.74 24 12 24s3.667-.015 4.947-.072c1.277-.06 2.148-.262 2.913-.558.788-.306 1.459-.718 2.126-1.384.666-.667 1.079-1.335 1.384-2.126.296-.765.499-1.636.558-2.913.06-1.28.072-1.687.072-4.947s-.015-3.667-.072-4.947c-.06-1.277-.262-2.149-.558-2.913-.306-.789-.718-1.459-1.384-2.126C21.319 1.347 20.651.935 19.86.63c-.765-.297-1.636-.499-2.913-.558C15.667.012 15.26 0 12 0Zm0 2.16c3.203 0 3.585.016 4.85.071 1.17.055 1.805.249 2.227.415.562.217.96.477 1.382.896.419.42.679.819.896 1.381.164.422.36 1.057.413 2.227.057 1.266.07 1.646.07 4.85s-.015 3.585-.074 4.85c-.061 1.17-.256 1.805-.421 2.227-.224.562-.479.96-.899 1.382-.419.419-.824.679-1.38.896-.42.164-1.065.36-2.235.413-1.274.057-1.649.07-4.859.07-3.211 0-3.586-.015-4.859-.074-1.171-.061-1.816-.256-2.236-.421-.569-.224-.96-.479-1.379-.899-.421-.419-.69-.824-.9-1.38-.165-.42-.359-1.065-.42-2.235-.045-1.26-.061-1.649-.061-4.844 0-3.196.016-3.586.061-4.861.061-1.17.255-1.814.42-2.234.21-.57.479-.96.9-1.381.419-.419.81-.689 1.379-.898.42-.166 1.051-.361 2.221-.421 1.275-.045 1.65-.06 4.859-.06l.045.03Zm0 3.678c-3.405 0-6.162 2.76-6.162 6.162 0 3.405 2.76 6.162 6.162 6.162 3.405 0 6.162-2.76 6.162-6.162 0-3.405-2.76-6.162-6.162-6.162ZM12 16c-2.21 0-4-1.79-4-4s1.79-4 4-4 4 1.79 4 4-1.79 4-4 4Zm7.846-10.405c0 .795-.646 1.44-1.44 1.44-.795 0-1.44-.646-1.44-1.44 0-.794.646-1.439 1.44-1.439.793-.001 1.44.645 1.44 1.439Z" />
                                    </svg>
                                </a>
                                <a href="https://www.threads.com/@ilmu.360" target="_blank" rel="noopener noreferrer" aria-label="Threads"
                                    class="living-majlis-footer-social flex items-center justify-center rounded-full border transition-colors duration-200 hover:border-gold-300 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">
                                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                        <path d="M18.263 11.097c-.03-3.486-1.92-5.586-5.111-5.586-2.13 0-3.922.963-4.863 2.499l2.062 1.438c.535-.843 1.272-1.543 2.628-1.543 1.528 0 2.318.85 2.544 2.431a15 15 0 0 0-2.236-.173c-4.125 0-6.068 1.867-6.068 4.336s1.943 3.99 4.804 3.99c3.139 0 5.013-2.115 5.781-4.735.798.361 1.348 1.204 1.348 2.47 0 3.387-3.907 5.232-7.22 5.232-4.885 0-8.077-3.207-8.077-8.424 0-6.392 4.223-10.487 9.9-10.487 3.808 0 5.69 1.671 6.97 3.914l2.108-1.475C21.44 2.078 18.331 0 13.663 0 6.227 0 1.168 5.277 1.168 12.934c0 7 4.953 11.066 10.856 11.066 4.878 0 9.809-2.846 9.809-7.716 0-2.545-1.46-4.231-3.569-5.187m-6.33 4.855c-1.077 0-2.026-.512-2.026-1.453 0-1.483 1.822-1.934 3.606-1.934.678 0 1.34.045 1.927.173-.422 1.927-1.671 3.215-3.508 3.214Z" />
                                    </svg>
                                </a>
                                <a href="https://www.tiktok.com/@ilmu.360" target="_blank" rel="noopener noreferrer" aria-label="TikTok"
                                    class="living-majlis-footer-social flex items-center justify-center rounded-full border transition-colors duration-200 hover:border-gold-300 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">
                                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                        <path d="M12.525.02c1.31-.02 2.61-.01 3.91-.02.08 1.53.63 3.09 1.75 4.17 1.12 1.11 2.7 1.62 4.24 1.79v4.03c-1.44-.05-2.89-.35-4.2-.97-.57-.26-1.1-.59-1.62-.93-.01 2.92.01 5.84-.02 8.75-.08 1.4-.54 2.79-1.35 3.94-1.31 1.92-3.58 3.17-5.91 3.21-1.43.08-2.86-.31-4.08-1.03-2.02-1.19-3.44-3.37-3.65-5.71-.02-.5-.03-1-.01-1.49.18-1.9 1.12-3.72 2.58-4.96 1.66-1.44 3.98-2.13 6.15-1.72.02 1.48-.04 2.96-.04 4.44-.99-.32-2.15-.23-3.02.37-.63.41-1.11 1.04-1.36 1.75-.21.51-.15 1.07-.14 1.61.24 1.64 1.82 3.02 3.5 2.87 1.12-.01 2.19-.66 2.77-1.61.19-.33.4-.67.41-1.06.1-1.79.06-3.57.07-5.36.01-4.03-.01-8.05.02-12.07Z" />
                                    </svg>
                                </a>
                            </div>
                        </div>

                        <div class="hidden lg:flex lg:items-stretch lg:justify-center" aria-hidden="true">
                            <span class="relative block w-px self-stretch bg-linear-to-b from-transparent via-gold-300/60 to-transparent">
                                <span class="absolute left-1/2 top-1/2 block h-5 w-5 -translate-x-1/2 -translate-y-1/2 text-gold-300"><svg viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true">
                                    <path d="m20 2 5 7 8-2v8l5 5-5 5v8l-8-2-5 7-5-7-8 2v-8l-5-5 5-5V7l8 2Z" />
                                    <path d="m20 10 3 6 7 4-7 4-3 6-3-6-7-4 7-4Z" />
                                    <circle cx="20" cy="20" r="3" />
                                </svg></span>
                            </span>
                        </div>

                        <nav aria-label="{{ __('Menu') }}">
                            <h3 class="living-majlis-footer-heading font-heading font-semibold text-white">{{ __('Menu') }}</h3>
                            <span class="mt-2.5 block h-[2px] w-10 bg-gold-300/80" aria-hidden="true"></span>
                            <ul class="living-majlis-footer-links text-white/85">
                                <li><a href="{{ route('events.index') }}" wire:navigate
                                        class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('Majlis') }}</a>
                                </li>
                                <li><a href="{{ route('institutions.index') }}" wire:navigate
                                        class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('Institutions') }}</a>
                                </li>
                                <li><a href="{{ route('persons.index') }}" wire:navigate
                                        class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('Speakers') }}</a>
                                </li>
                                <li><a href="{{ route('references.index') }}" wire:navigate
                                        class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('Reference') }}</a>
                                </li>
                            </ul>
                        </nav>

                        <div class="hidden lg:flex lg:items-stretch lg:justify-center" aria-hidden="true">
                            <span class="relative block w-px self-stretch bg-linear-to-b from-transparent via-gold-300/60 to-transparent">
                                <span class="absolute left-1/2 top-1/2 block h-5 w-5 -translate-x-1/2 -translate-y-1/2 text-gold-300"><svg viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true">
                                    <path d="m20 2 5 7 8-2v8l5 5-5 5v8l-8-2-5 7-5-7-8 2v-8l-5-5 5-5V7l8 2Z" />
                                    <path d="m20 10 3 6 7 4-7 4-3 6-3-6-7-4 7-4Z" />
                                    <circle cx="20" cy="20" r="3" />
                                </svg></span>
                            </span>
                        </div>

                        <nav aria-label="{{ __('Community') }}">
                            <h3 class="living-majlis-footer-heading font-heading font-semibold text-white">{{ __('Community') }}</h3>
                            <span class="mt-2.5 block h-[2px] w-10 bg-gold-300/80" aria-hidden="true"></span>
                            <ul class="living-majlis-footer-links text-white/85">
                                <li><a href="{{ route('about') }}" wire:navigate
                                        class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('About Us') }}</a>
                                </li>
                                <li><a href="{{ route('submit-event.create') }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                        class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('Add Event') }}</a>
                                </li>
                                <li>
                                    <a href="{{ route('app-feedback.index', ['dari' => request()->path()]) }}" @if($workspaceAssets ?? true)wire:navigate @endif
                                        class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('app-feedback.title') }}</a>
                                </li>
                                <li>
                                    <a href="{{ route('contact') }}" wire:navigate
                                        class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('Contact Us') }}</a>
                                </li>
                            </ul>
                        </nav>

                    </div>

                    <div class="living-majlis-footer-rule flex items-center gap-3" aria-hidden="true">
                        <span class="h-px flex-1 bg-linear-to-r from-transparent via-gold-300/60 to-gold-300/60"></span>
                        <span class="relative block h-6 w-6 shrink-0">
                            <svg viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true">
                                    <path d="m20 2 5 7 8-2v8l5 5-5 5v8l-8-2-5 7-5-7-8 2v-8l-5-5 5-5V7l8 2Z" />
                                    <path d="m20 10 3 6 7 4-7 4-3 6-3-6-7-4 7-4Z" />
                                    <circle cx="20" cy="20" r="3" />
                                </svg>
                        </span>
                        <span class="h-px flex-1 bg-linear-to-l from-transparent via-gold-300/60 to-gold-300/60"></span>
                    </div>

                    <div
                        class="living-majlis-footer-bottom flex gap-4 text-white/70">
                        <p>&copy; {{ date('Y') }} ilmu360°. {{ __('All rights reserved.') }}</p>
                        <div class="flex items-center gap-3">
                            <a href="{{ route('privacy') }}" wire:navigate
                                class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('Privacy') }}</a>
                            <span aria-hidden="true">|</span>
                            <a href="{{ route('signals.consent.show') }}" class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('Analytics preferences') }}</a>
                            <span aria-hidden="true">|</span>
                            <a href="{{ route('terms') }}" wire:navigate
                                class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('Terms') }}</a>
                            <span aria-hidden="true">|</span>
                            <a href="{{ route('contact') }}" wire:navigate
                                class="transition-colors duration-200 hover:text-gold-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold-300/60">{{ __('Contact Us') }}</a>
                        </div>
                    </div>
                </div>
            </footer>
        </div>
    </div>

        @stack('prelivewire-scripts')
    @livewireScripts
    @fluxScripts
    @if($workspaceAssets ?? true)
        @filamentScripts(['app', 'aiarmada/commerce-support', 'filament/support', 'filament/schemas', 'filament/forms', 'filament/actions', 'filament/notifications'])
    @endif
    @stack('scripts')
</body>

</html>
