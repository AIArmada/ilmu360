<x-filament-panels::page>
    <div class="space-y-6">
        <p class="text-sm text-gray-500">{{ __('Ilmu360 discovery and moderation decision support. Use the native Signals reports for traffic, client platforms, individual events, exports, and data health.') }}</p>

        @if (filled($reportLinks))
            <div class="flex flex-wrap gap-3">
                @foreach ($reportLinks as $label => $url)
                    <x-filament::button tag="a" :href="$url" color="gray">
                        {{ __($label) }}
                    </x-filament::button>
                @endforeach
            </div>
        @endif

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
            <h2 class="text-base font-semibold text-gray-950">{{ __('Discovery & Moderation Scorecard') }}</h2>
            <p class="mt-1 text-sm text-gray-500">{{ __('Discovery uses up to 5,000 recent search and filter observations over the past 30 days. Moderation timing covers submitted, published events; raw search text is excluded.') }}</p>

            <div class="mt-4 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-xl bg-gray-50 p-4">
                    <p class="text-xs font-semibold uppercase tracking-[0.16em] text-gray-500">{{ __('Search-to-result') }}</p>
                    <p class="mt-2 text-2xl font-semibold text-gray-950">{{ number_format((float) data_get($report, 'search_to_result.rate', 0), 1) }}%</p>
                    <p class="mt-1 text-xs text-gray-500">{{ number_format((int) data_get($report, 'search_to_result.with_results', 0)) }} / {{ number_format((int) data_get($report, 'search_to_result.searches', 0)) }} {{ __('observations with results') }}</p>
                </div>
                <div class="rounded-xl bg-gray-50 p-4">
                    <p class="text-xs font-semibold uppercase tracking-[0.16em] text-gray-500">{{ __('Median moderation') }}</p>
                    <p class="mt-2 text-2xl font-semibold text-gray-950">{{ number_format((float) data_get($report, 'moderation_minutes.median', 0), 1) }}m</p>
                </div>
                <div class="rounded-xl bg-gray-50 p-4">
                    <p class="text-xs font-semibold uppercase tracking-[0.16em] text-gray-500">{{ __('P90 moderation') }}</p>
                    <p class="mt-2 text-2xl font-semibold text-gray-950">{{ number_format((float) data_get($report, 'moderation_minutes.p90', 0), 1) }}m</p>
                </div>
                <div class="rounded-xl bg-gray-50 p-4">
                    <p class="text-xs font-semibold uppercase tracking-[0.16em] text-gray-500">{{ __('Imminent pending') }}</p>
                    <p class="mt-2 text-2xl font-semibold text-gray-950">{{ number_format((int) data_get($report, 'imminent_pending', 0)) }}</p>
                </div>
            </div>

            @if (filled($report['zero_result_filters'] ?? []))
                <div class="mt-5">
                    <h3 class="text-sm font-semibold text-gray-950">{{ __('Zero-result filter patterns') }}</h3>
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ($report['zero_result_filters'] as $gap)
                            <span class="rounded-full bg-amber-50 px-3 py-1 text-xs text-amber-800">{{ $gap['key'] }} · {{ $gap['count'] }}</span>
                        @endforeach
                    </div>
                </div>
            @endif
        </section>

    </div>
</x-filament-panels::page>
